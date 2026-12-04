<?php

namespace App\Services\Esocial\Transmission;

use App\Models\DigitalCertificate;
use App\Models\EsocialEvent;
use App\Models\EsocialStatusQuery;
use App\Services\ActivityLogger;
use App\Services\Esocial\EsocialPermissions;
use App\Services\Esocial\OperationContext;
use App\Services\Esocial\Xml\XsdValidator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Consulta ao resultado do processamento do lote pelo PROTOCOLO de envio (PR 6) e aplicação do resultado.
 *
 * Regras:
 *  - mesmo transmissor: o Manual (7.6.7) exige certificado com o MESMO número de inscrição da transmissão.
 *    Usa o certificado gravado no evento; se não estiver mais utilizável, outro certificado ativo da MESMA
 *    conta com o mesmo CNPJ/CPF. Sem isso, nada é consultado;
 *  - HTTP 200 não é aceitação: só o retorno do evento (cdResposta 201/202 COM nrRecibo) aceita;
 *  - o retorno é conferido (XSD do lote e do evento, protocolo, empregador, transmissor, Id) antes de aplicar;
 *  - atualização IDEMPOTENTE sob trava: situações finais (aceito/rejeitado/substituído) nunca são alteradas
 *    por retorno antigo ou duplicado; a situação só avança (recebido -> processando -> final);
 *  - falhas de rede, 301, 5xx, resposta malformada, protocolo inválido ou lote não localizado NÃO alteram a
 *    situação do evento (nada se conclui) — no máximo indicam necessidade de intervenção;
 *  - simulação (dry-run): mesmo fluxo com transporte simulado, registrada como simulação e SEM alterar o
 *    evento; recibos simulados nunca são copiados para o evento.
 */
final class S2220ProcessingQueryService
{
    /** Situações em que uma consulta REAL faz sentido (há lote recebido ou possivelmente recebido). */
    public const QUERYABLE = [EsocialEvent::RECEIVED, EsocialEvent::PROCESSING, EsocialEvent::UNKNOWN];

    private const RANK = [EsocialEvent::RECEIVED => 1, EsocialEvent::UNKNOWN => 1, EsocialEvent::PROCESSING => 2];

    public function __construct(
        private readonly TransmissionGate $gate,
        private readonly ProcessingQueryEnvelope $envelope,
        private readonly XsdValidator $xsd,
        private readonly ActivityLogger $logger,
        private readonly EsocialPermissions $permissions,
        private readonly ProcessingPollSchedule $schedule,
    ) {
    }

    /** Transporte conforme configuração (padrão: simulado). A consulta real continua bloqueada pelo gate. */
    public function configuredTransport(EsocialEvent $event): EsocialTransport
    {
        return config('esocial.transmission.driver') === 'curl' ? app(CurlSoapTransport::class) : new SimulatedQueryTransport($this->xsd, 'processing', $event);
    }

    /** Fluxo REAL (pode alterar o evento). Bloqueado por padrão pelo TransmissionGate; sem botão na interface. */
    public function query(EsocialEvent $event, OperationContext $context, ?EsocialTransport $transport = null): EsocialStatusQuery
    {
        // PR 7: permissão SEMPRE exigida (usuário ou processo interno nomeado). Sem contexto autorizado, nada é registrado.
        if (! $this->permissions->allowsContext($context, $event->company_id, EsocialPermissions::QUERY_OFFICIAL)) {
            throw new TransmissionRefusedException('not_permitted', $context->isSystem()
                ? 'Processo interno sem autorização de consulta oficial ao eSocial.' : 'Usuário sem permissão de consulta oficial ao eSocial.');
        }
        if (! in_array($event->status, self::QUERYABLE, true)) {
            throw new TransmissionRefusedException('not_queryable', 'Não há lote recebido para consultar neste evento.');
        }
        $protocol = $this->protocolOf($event);
        if ($protocol === null) {
            throw new TransmissionRefusedException('no_protocol', 'Sem protocolo de envio: a consulta por protocolo não é possível (ver conciliação).');
        }
        $transport ??= $this->configuredTransport($event);
        $query = $this->newQuery($event, $transport, $context->userId, $protocol, dryRun: false, fictitious: false, process: $context->process);

        try {
            $this->gate->assertAllowed($event->environment, $transport);
        } catch (TransportException $e) {
            return $this->finish($event, $query, true, 'blocked', ['error_code' => $e->detail]); // nada saiu; evento intacto
        }

        $certificate = $this->certificateFor($event);
        if (! $certificate) {
            return $this->finish($event, $query, true, 'credential_unavailable', ['error_code' => 'no_transmitter_certificate']);
        }

        return $this->run($event, $query, $transport, $certificate, $protocol, dryRun: false);
    }

    /**
     * SIMULAÇÃO local (dry-run): nada sai da máquina e o evento não muda. Usa o protocolo real do evento ou,
     * na falta dele, o da última tentativa SIMULADA recebida, ou um protocolo fictício (sinalizado).
     */
    public function simulate(EsocialEvent $event, string $scenario, ?int $userId = null): EsocialStatusQuery
    {
        $transport = new SimulatedQueryTransport($this->xsd, $scenario, $event);
        $protocol = $this->protocolOf($event);
        $fictitious = false;
        if ($protocol === null) {
            $protocol = $event->attempts()->where('simulated', true)->whereNotNull('protocol')->orderByDesc('attempt_number')->value('protocol');
            $fictitious = true;
        }
        $protocol ??= '1.8.'.now()->format('Ym').'.'.str_pad((string) random_int(1, PHP_INT_MAX), 19, '0', STR_PAD_LEFT);
        $query = $this->newQuery($event, $transport, $userId, $protocol, dryRun: true, fictitious: $fictitious);

        return $this->run($event, $query, $transport, $event->certificate, $protocol, dryRun: true);
    }

    /** Protocolo oficial do envio (do evento ou de uma tentativa REAL recebida). */
    public function protocolOf(EsocialEvent $event): ?string
    {
        return $event->last_protocol
            ?? $event->attempts()->where('simulated', false)->where('dry_run', false)->whereNotNull('protocol')
                ->orderByDesc('attempt_number')->value('protocol');
    }

    /** Certificado com o mesmo número de inscrição do transmissor (Manual 7.6.7). */
    public function certificateFor(EsocialEvent $event): ?DigitalCertificate
    {
        $usable = fn (?DigitalCertificate $c) => $c && $c->company_id === $event->company_id && $c->status === DigitalCertificate::ACTIVE
            && $c->hasKeyMaterial() && ! $c->isExpired() && ! $c->isNotYetValid() && $c->holder_document === $event->transmitter_nr_insc;

        $original = $event->certificate()->first();
        if ($usable($original)) {
            return $original;
        }

        return DigitalCertificate::where('company_id', $event->company_id)->where('status', DigitalCertificate::ACTIVE)
            ->where('holder_document', $event->transmitter_nr_insc)->orderByDesc('valid_until')->get()->first($usable);
    }

    // ------------------------------------------------------------------------------------------------

    private function newQuery(EsocialEvent $event, EsocialTransport $transport, ?int $userId, string $protocol, bool $dryRun, bool $fictitious,
        ?string $process = null): EsocialStatusQuery
    {
        return DB::transaction(function () use ($event, $transport, $userId, $protocol, $dryRun, $fictitious, $process) {
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail(); // numeração sem corrida
            $next = (int) EsocialStatusQuery::where('esocial_event_id', $locked->id)->max('query_number') + 1;

            return EsocialStatusQuery::create([
                'company_id' => $locked->company_id, 'esocial_event_id' => $locked->id, 'query_number' => $next,
                'simulated' => ! $transport->isExternal(), 'dry_run' => $dryRun, 'transport' => $transport->name(),
                'environment' => $locked->environment, 'endpoint_host' => parse_url($this->endpoint($locked), PHP_URL_HOST),
                'protocol' => $protocol, 'protocol_fictitious' => $fictitious, 'started_at' => now(), 'requested_by' => $userId, 'system_process' => $process,
            ]);
        });
    }

    private function run(EsocialEvent $event, EsocialStatusQuery $query, EsocialTransport $transport, ?DigitalCertificate $certificate,
        string $protocol, bool $dryRun): EsocialStatusQuery
    {
        try {
            $request = new TransportRequest($this->endpoint($event), (string) config('esocial.communication.query_soap_action'),
                $this->envelope->wrap($this->envelope->request($protocol)), $event->environment, $certificate ?? new DigitalCertificate);
        } catch (Throwable) {
            return $this->finish($event, $query, $dryRun, 'request_rejected', ['error_code' => 'protocol_format']);
        }

        try {
            $response = $transport->send($request);
        } catch (TransportException $e) {
            return $this->finish($event, $query, $dryRun, $e->kind === TransportException::BLOCKED ? 'blocked' : 'unavailable',
                ['error_code' => $e->detail]);
        }

        $base = ['http_status' => $response->httpStatus, 'duration_ms' => $response->durationMs];
        try {
            $result = $this->envelope->parse($response->body);
        } catch (InvalidResponseException $e) {
            $outcome = $response->httpStatus >= 500 ? 'server_error' : 'invalid_response';

            return $this->finish($event, $query, $dryRun, $outcome, $base + ['error_code' => $e->reason]);
        }

        $base += ['lote_response_code' => $result->code, 'lote_response_description' => $result->description,
            'estimated_seconds' => $result->estimatedSeconds, 'occurrences' => $result->occurrences];

        // Conferência: o retorno precisa ser do protocolo, empregador e transmissor deste evento.
        if (($result->protocol !== null && $result->protocol !== $protocol)
            || ($result->employerNrInsc !== null && $result->employerNrInsc !== $event->employer_nr_insc)
            || ($result->transmitterNrInsc !== null && $result->transmitterNrInsc !== $event->transmitter_nr_insc)) {
            return $this->finish($event, $query, $dryRun, 'mismatch', $base + ['error_code' => 'return_does_not_match_event']);
        }

        if ($result->isAwaiting()) {
            return $this->finish($event, $query, $dryRun, 'processing', $base, EsocialEvent::PROCESSING);
        }
        if ($result->isServerError()) {
            return $this->finish($event, $query, $dryRun, 'server_error', $base);
        }
        if ($result->isLoteRejected()) {
            return $this->finish($event, $query, $dryRun, 'lote_rejected', $base, EsocialEvent::REJECTED);
        }
        if ($result->isRequestRejected()) {
            $codes = $result->occurrenceCodes();
            $notFound = in_array('605', $codes, true);

            return $this->finish($event, $query, $dryRun, $notFound ? 'lote_not_found' : 'request_rejected',
                $base + ['error_code' => $notFound ? 'lote_not_found_or_expired' : 'query_rejected'], intervention: $notFound ? 'lote_not_found' : null);
        }
        if (! $result->isProcessed()) {
            return $this->finish($event, $query, $dryRun, 'invalid_response', $base + ['error_code' => 'unexpected_code']);
        }

        $ev = $result->events[$event->event_id] ?? null;
        if ($ev === null) {
            return $this->finish($event, $query, $dryRun, 'event_missing', $base + ['error_code' => 'event_not_in_return'], intervention: 'event_missing');
        }
        $base += ['event_response_code' => $ev['code'], 'event_response_description' => $ev['description'],
            'duplicate_receipt' => $ev['duplicate'], 'processed_at' => $this->date($ev['processedAt'])];
        $base['occurrences'] = array_merge($result->occurrences, $ev['occurrences']); // lote + evento

        $code = (int) $ev['code'];
        if (in_array($code, [201, 202], true)) {
            if ($ev['receipt'] === null || $ev['receipt'] === '') {
                return $this->finish($event, $query, $dryRun, 'invalid_response', $base + ['error_code' => 'accepted_without_receipt'],
                    intervention: 'accepted_without_receipt');
            }

            // PR 8: aceite vindo da REDE só é oficial com integridade VÁLIDA e signatário CONFIÁVEL (cadeia até a âncora
            // configurada + CNPJ oficial esperado). Não há configuração que dispense essas verificações; sem material de
            // confiança, o aceite fica bloqueado (intervenção) — nunca é presumido.
            /** @var ReturnSignatureResult $sig */
            $sig = $ev['signature'];
            $base['return_signature'] = $transport->isExternal() ? $sig->integrity : 'not_checked_simulated';
            $base['return_trust'] = $transport->isExternal() ? $sig->trust : 'not_checked_simulated';
            if ($transport->isExternal() && ! $sig->isOfficial()) {
                $error = $sig->integrity !== 'valid' ? 'return_signature_'.$sig->integrity : 'return_trust_'.$sig->trust;

                return $this->finish($event, $query, $dryRun, 'invalid_response', $base + ['error_code' => $error],
                    intervention: $sig->trust === 'no_trust_material' ? 'return_trust_material_missing' : 'return_signature');
            }

            return $this->finish($event, $query, $dryRun, 'accepted', $base + ['receipt_number' => mb_substr($ev['receipt'], 0, 60)], EsocialEvent::ACCEPTED);
        }
        if ($code >= 400 && $code < 500) {
            return $this->finish($event, $query, $dryRun, 'event_rejected', $base, EsocialEvent::REJECTED);
        }

        return $this->finish($event, $query, $dryRun, 'event_server_error', $base);
    }

    /**
     * Registra a consulta e, no fluxo real, aplica o resultado de forma idempotente e só para frente.
     */
    private function finish(EsocialEvent $event, EsocialStatusQuery $query, bool $dryRun, string $outcome, array $data = [],
        ?string $target = null, ?string $intervention = null): EsocialStatusQuery
    {
        DB::transaction(function () use ($event, $query, $dryRun, $outcome, $data, $target, $intervention) {
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $applied = false;

            if (! $dryRun && ! in_array($outcome, ['blocked', 'credential_unavailable'], true)) {
                $update = ['queries_count' => $locked->queries_count + 1, 'last_queried_at' => now()];
                // Origem verdadeira: "official" somente com transporte de rede real.
                $source = $query->simulated ? 'simulated_flow' : 'official';
                $current = $locked->status;
                $canMove = ! in_array($current, EsocialEvent::TERMINAL, true) && in_array($current, S2220ProcessingQueryService::QUERYABLE, true)
                    && $target !== null && (self::RANK[$target] ?? 3) > (self::RANK[$current] ?? 0);

                if ($canMove) {
                    $applied = true;
                    $update += ['status' => $target, 'status_changed_at' => now(), 'result_recorded_at' => now(),
                        'last_response_code' => $data['lote_response_code'] ?? $locked->last_response_code,
                        'last_event_response_code' => $data['event_response_code'] ?? null,
                        'reconciliation_status' => $locked->reconciliation_status ? EsocialEvent::RECONCILIATION_RESOLVED : null,
                        'reconciliation_reason' => null];
                    if ($target === EsocialEvent::ACCEPTED) {
                        $update += ['receipt_number' => $data['receipt_number'], 'accepted_at' => now(), 'result_source' => $source,
                            'processed_at' => $data['processed_at'] ?? null, 'duplicate_receipt' => (bool) ($data['duplicate_receipt'] ?? false)];
                    }
                    if ($target === EsocialEvent::REJECTED) {
                        $update += ['rejected_at' => now(), 'result_source' => $source, 'processed_at' => $data['processed_at'] ?? null,
                            'dedupe_key' => null]; // libera nova preparação após correção
                    }
                    if ($current === EsocialEvent::UNKNOWN && $locked->received_at === null) {
                        $update['received_at'] = now(); // a consulta comprovou a recepção do lote
                    }
                } elseif ($intervention !== null && ! in_array($current, EsocialEvent::TERMINAL, true)) {
                    $update += ['reconciliation_status' => EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION, 'reconciliation_reason' => $intervention];
                }
                $update['next_query_at'] = $this->schedule->nextQueryAt($outcome, $data['estimated_seconds'] ?? null,
                    $update['status'] ?? $current, $locked->queries_count + 1, isset($update['reconciliation_status']) && $update['reconciliation_status'] === EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION);
                $locked->forceFill($update)->save();
            }

            $query->forceFill(['outcome' => $outcome, 'finished_at' => now(), 'applied' => $applied,
                'event_status_after' => $dryRun ? $locked->status : $locked->fresh()->status] + $data)->save();
        });

        // Auditoria SEM ocorrências (texto pode citar valores do evento), sem XML e sem dados pessoais.
        $this->logger->log($dryRun ? 'esocial_event.query_simulated' : 'esocial_event.query', $event, newValues: array_filter([
            'event' => $event->uuid, 'query' => $query->query_number, 'outcome' => $outcome, 'transport' => $query->transport,
            'lote_response_code' => $data['lote_response_code'] ?? null, 'event_response_code' => $data['event_response_code'] ?? null,
            'applied' => $dryRun ? null : $query->fresh()->applied,
        ], fn ($v) => $v !== null), companyId: $event->company_id, userId: $query->requested_by);

        return $query->fresh();
    }

    private function date(?string $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function endpoint(EsocialEvent $event): string
    {
        return (string) (config('esocial.transmission.query_endpoints')[$event->environment] ?? '');
    }
}
