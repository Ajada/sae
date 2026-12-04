<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Models\EsocialTransmissionAttempt;
use App\Services\ActivityLogger;
use App\Services\Credentials\TransmissionCredentialResolver;
use App\Services\Esocial\EsocialPermissions;
use App\Services\Esocial\OperationContext;
use App\Models\Aso;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use App\Services\Esocial\Xml\XsdValidator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Envio de um evento preparado (sempre o MESMO XML assinado e o mesmo Id) e registro das tentativas.
 *
 * Idempotência e concorrência:
 *  - a tentativa é REIVINDICADA numa transação com trava no evento: só PREPARED/SEND_FAILED podem enviar;
 *    a situação vira SENDING antes de qualquer rede — um segundo pedido simultâneo é recusado;
 *  - RECEIVED/PROCESSING/ACCEPTED/REJECTED nunca são reenviados; UNKNOWN exige conciliação (sem reenvio automático).
 *
 * Antes do envio: XML lido do disco cifrado e conferido (hash), assinatura e XSD ESTRITOS reverificados,
 * credencial ainda autorizada e idêntica à usada na assinatura, lote validado no XSD oficial. Qualquer falha
 * => nada é enviado.
 *
 * Classificação do resultado (sucesso HTTP NÃO é aceitação oficial):
 *  - 201/202/203 com protocolo => RECEIVED (aguarda processamento; aceitação só com recibo no futuro);
 *  - 401..407 => REJECTED (libera nova preparação após correção);  301 => SEND_FAILED (pode tentar de novo);
 *  - falha antes do envio => SEND_FAILED;  timeout após envio / resposta ilegível => UNKNOWN.
 */
final class S2220TransmissionService
{
    public function __construct(
        private readonly TransmissionGate $gate,
        private readonly SignedEventStorage $storage,
        private readonly EventSignatureVerifier $verifier,
        private readonly TransmissionCredentialResolver $resolver,
        private readonly LoteBuilder $lote,
        private readonly SoapEnvelope $soap,
        private readonly XsdValidator $xsd,
        private readonly ActivityLogger $logger,
        private readonly EventContentIntegrity $integrity,
        private readonly EsocialPermissions $permissions,
    ) {
    }

    /** Transporte conforme configuração (padrão: simulado). O envio real continua bloqueado pelo gate. */
    public function configuredTransport(): EsocialTransport
    {
        return config('esocial.transmission.driver') === 'curl'
            ? app(CurlSoapTransport::class)
            : new SimulatedTransport($this->xsd, 'received');
    }

    /** Fluxo REAL (altera a situação do evento). Bloqueado por padrão pelo TransmissionGate. */
    public function transmit(EsocialEvent $event, OperationContext $context, ?EsocialTransport $transport = null): EsocialTransmissionAttempt
    {
        // PR 7: permissão SEMPRE exigida, para usuário ou processo interno nomeado (negar por padrão).
        if (! $this->permissions->allowsContext($context, $event->company_id, EsocialPermissions::TRANSMIT)) {
            throw new TransmissionRefusedException('not_permitted', $context->isSystem()
                ? 'Processo interno sem autorização de transmissão ao eSocial.' : 'Usuário sem permissão de transmissão ao eSocial.');
        }
        if ($this->asoCancelled($event)) {
            throw new TransmissionRefusedException('aso_cancelled', 'O ASO deste evento foi cancelado: o evento não pode ser transmitido.');
        }
        // PR 6: nunca enviar XML desatualizado em relação aos dados atuais do ASO.
        if (in_array($event->status, EsocialEvent::SENDABLE, true) && ! $this->integrity->isSendable($event)) {
            throw new TransmissionRefusedException('stale_content', 'Os dados do ASO mudaram depois da preparação (ou estão incompletos): substitua a preparação antes de enviar.');
        }
        $transport ??= $this->configuredTransport();
        $attempt = $this->claim($event, $transport, $context);
        if ($attempt->outcome === 'blocked') {
            return $attempt;
        }

        return $this->run($event->fresh(), $attempt, $transport, dryRun: false);
    }

    /**
     * SIMULAÇÃO local (dry-run): percorre todo o fluxo com transporte simulado e registra a tentativa como
     * simulada, SEM alterar a situação do evento. Nada sai da máquina.
     */
    public function simulate(EsocialEvent $event, string $scenario, ?int $userId = null): EsocialTransmissionAttempt
    {
        $transport = new SimulatedTransport($this->xsd, $scenario);
        $attempt = DB::transaction(function () use ($event, $transport, $userId) {
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

            return $this->newAttempt($locked, $transport, $userId, null, dryRun: true);
        });
        if (! $this->integrity->isSendable($event)) {
            return $this->finish($event, $attempt, true, 'stale_content', $event->status, ['error_code' => 'content_diverged']);
        }

        return $this->run($event->fresh(), $attempt, $transport, dryRun: true);
    }

    /** Tentativas presas em SENDING (processo interrompido) viram UNKNOWN; nunca são reenviadas automaticamente. */
    public function recoverStuck(?int $minutes = null): int
    {
        $limit = now()->subMinutes($minutes ?? (int) config('esocial.transmission.stuck_after_minutes', 15));
        $count = 0;
        EsocialEvent::where('status', EsocialEvent::SENDING)->where('status_changed_at', '<', $limit)->each(function (EsocialEvent $e) use (&$count) {
            DB::transaction(function () use ($e, &$count) {
                $locked = EsocialEvent::whereKey($e->id)->lockForUpdate()->first();
                if ($locked?->status !== EsocialEvent::SENDING) {
                    return;
                }
                EsocialTransmissionAttempt::where('esocial_event_id', $locked->id)->whereNull('outcome')
                    ->update(['outcome' => 'interrupted', 'finished_at' => now(), 'error_code' => 'stuck_sending']);
                $locked->forceFill(['status' => EsocialEvent::UNKNOWN, 'status_changed_at' => now()])->save();
                $count++;
            });
        });

        return $count;
    }

    // ------------------------------------------------------------------------------------------------

    private function claim(EsocialEvent $event, EsocialTransport $transport, OperationContext $context): EsocialTransmissionAttempt
    {
        return DB::transaction(function () use ($event, $transport, $context) {
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            // Releitura sob trava: um cancelamento concorrente do ASO vence (ele trava o ASO e depois os eventos).
            if ($this->asoCancelled($locked)) {
                throw new TransmissionRefusedException('aso_cancelled', 'O ASO deste evento foi cancelado: o evento não pode ser transmitido.');
            }
            if (! in_array($locked->status, EsocialEvent::SENDABLE, true)) {
                [$code, $message] = match ($locked->status) {
                    EsocialEvent::SENDING => ['already_sending', 'Já existe um envio em andamento para este evento.'],
                    EsocialEvent::UNKNOWN => ['requires_reconciliation', 'Resultado do envio anterior desconhecido: conciliar antes de reenviar.'],
                    default => ['not_sendable', 'Evento já recebido/processado/rejeitado: não é reenviado.'],
                };
                throw new TransmissionRefusedException($code, $message);
            }

            $attempt = $this->newAttempt($locked, $transport, $context->userId, $context->process, dryRun: false);
            try {
                $this->gate->assertAllowed($locked->environment, $transport);
            } catch (TransportException $e) {
                $attempt->forceFill(['outcome' => 'blocked', 'error_code' => $e->detail, 'finished_at' => now()])->save();

                return $attempt; // nada enviado; situação do evento não muda
            }
            $locked->forceFill(['status' => EsocialEvent::SENDING, 'status_changed_at' => now(),
                'attempts_count' => $locked->attempts_count + 1])->save();

            return $attempt;
        });
    }

    private function newAttempt(EsocialEvent $event, EsocialTransport $transport, ?int $userId, ?string $process, bool $dryRun): EsocialTransmissionAttempt
    {
        $next = (int) EsocialTransmissionAttempt::where('esocial_event_id', $event->id)->max('attempt_number') + 1;

        return EsocialTransmissionAttempt::create([
            'company_id' => $event->company_id, 'esocial_event_id' => $event->id, 'attempt_number' => $next,
            'simulated' => ! $transport->isExternal(), 'dry_run' => $dryRun, 'transport' => $transport->name(),
            'environment' => $event->environment, 'endpoint_host' => parse_url($this->endpoint($event), PHP_URL_HOST),
            'started_at' => now(), 'requested_by' => $userId, 'system_process' => $process,
        ]);
    }

    private function run(EsocialEvent $event, EsocialTransmissionAttempt $attempt, EsocialTransport $transport, bool $dryRun): EsocialTransmissionAttempt
    {
        // 1) Pré-condições locais (nada é enviado se falharem).
        try {
            $xml = $this->storage->read($event);
            $verification = $this->verifier->verify($xml, (string) config('esocial.xsd_path').DIRECTORY_SEPARATOR.S2220XmlGenerator::XSD_FILE,
                $event->event_id, $event->certificate?->thumbprint_sha256);
            if (! $verification->valid) {
                return $this->finish($event, $attempt, $dryRun, 'integrity_failed', EsocialEvent::SEND_FAILED, ['error_code' => 'signature_invalid']);
            }
        } catch (Throwable) {
            return $this->finish($event, $attempt, $dryRun, 'integrity_failed', EsocialEvent::SEND_FAILED, ['error_code' => 'xml_unreadable']);
        }

        $resolution = $this->resolver->resolve($event->managedCompany);
        if (! $resolution['usable'] || $resolution['certificate']->id !== $event->digital_certificate_id
            || $resolution['authorization']->id !== $event->transmission_authorization_id) {
            return $this->finish($event, $attempt, $dryRun, 'credential_changed', EsocialEvent::SEND_FAILED,
                ['error_code' => $resolution['reasons'][0]['code'] ?? 'credential_changed']);
        }

        try {
            $lote = $this->lote->build([$xml], $event->employer_tp_insc, $event->employer_nr_insc,
                $event->transmitter_tp_insc, $event->transmitter_nr_insc, LoteBuilder::GROUP_NON_PERIODIC);
        } catch (Throwable) {
            return $this->finish($event, $attempt, $dryRun, 'integrity_failed', EsocialEvent::SEND_FAILED, ['error_code' => 'lote_invalid']);
        }
        $attempt->forceFill(['lote_sha256' => hash('sha256', $lote)])->save();

        // 2) Transporte (simulado nesta entrega).
        $request = new TransportRequest($this->endpoint($event), (string) config('esocial.communication.soap_action'),
            $this->soap->wrapLote($lote), $event->environment, $resolution['certificate']);
        try {
            $response = $transport->send($request);
        } catch (TransportException $e) {
            return match ($e->kind) {
                TransportException::CONNECTION_FAILED => $this->finish($event, $attempt, $dryRun, 'connection_failed', EsocialEvent::SEND_FAILED, ['error_code' => $e->detail]),
                TransportException::BLOCKED => $this->finish($event, $attempt, $dryRun, 'blocked', EsocialEvent::PREPARED, ['error_code' => $e->detail]),
                default => $this->finish($event, $attempt, $dryRun, 'timeout_unknown', EsocialEvent::UNKNOWN, ['error_code' => $e->detail]),
            };
        }

        // 3) Interpretação do retorno oficial.
        $base = ['http_status' => $response->httpStatus, 'duration_ms' => $response->durationMs];
        try {
            $retorno = $this->soap->parseEnvioResponse($response->body);
        } catch (InvalidResponseException $e) {
            // HTTP 4xx sem retorno legível: o serviço recusou a requisição antes de recebê-la.
            if ($response->httpStatus >= 400 && $response->httpStatus < 500) {
                return $this->finish($event, $attempt, $dryRun, 'connection_failed', EsocialEvent::SEND_FAILED, $base + ['error_code' => 'http_'.$response->httpStatus]);
            }

            return $this->finish($event, $attempt, $dryRun, 'invalid_response', EsocialEvent::UNKNOWN, $base + ['error_code' => $e->reason]);
        }

        $base += ['response_code' => $retorno->code, 'response_description' => $retorno->description,
            'protocol' => $retorno->protocol, 'occurrences' => $retorno->occurrences];

        return match (true) {
            $retorno->isReceived() && $retorno->protocol !== null => $this->finish($event, $attempt, $dryRun, 'received', EsocialEvent::RECEIVED, $base),
            $retorno->isRejected() => $this->finish($event, $attempt, $dryRun, 'rejected', EsocialEvent::REJECTED, $base),
            $retorno->isServerError() => $this->finish($event, $attempt, $dryRun, 'server_error', EsocialEvent::SEND_FAILED, $base),
            default => $this->finish($event, $attempt, $dryRun, 'invalid_response', EsocialEvent::UNKNOWN, $base + ['error_code' => 'unexpected_code']),
        };
    }

    /** Registra o resultado; no fluxo real atualiza o evento sob trava. Dry-run nunca altera o evento. */
    private function finish(EsocialEvent $event, EsocialTransmissionAttempt $attempt, bool $dryRun, string $outcome, string $status, array $data = []): EsocialTransmissionAttempt
    {
        DB::transaction(function () use ($event, $attempt, $dryRun, $outcome, $status, $data) {
            $attempt->forceFill(['outcome' => $outcome, 'finished_at' => now()] + $data)->save();
            if ($dryRun) {
                return;
            }
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== EsocialEvent::SENDING) {
                return; // outra rotina (ex.: recuperação) já decidiu; não sobrescreve
            }
            $update = ['status' => $status, 'status_changed_at' => now()];
            if ($status === EsocialEvent::RECEIVED) {
                $update += ['last_protocol' => $data['protocol'] ?? null, 'received_at' => now(),
                    // PR 7: primeira consulta agendada (consultas externas seguem bloqueadas pelo gate/permissões).
                    'next_query_at' => now()->addSeconds((int) config('esocial.polling.initial_delay_seconds', 120))];
            }
            if (isset($data['response_code'])) {
                $update['last_response_code'] = $data['response_code'];
            }
            if ($status === EsocialEvent::REJECTED) {
                $update += ['rejected_at' => now(), 'dedupe_key' => null, // permite preparar novo evento após correção
                    'result_source' => $attempt->simulated ? 'simulated_flow' : 'official'];
            }
            $locked->forceFill($update)->save();
        });

        $this->logger->log($dryRun ? 'esocial_event.simulated' : 'esocial_event.attempt', $event, newValues: array_filter([
            'event' => $event->uuid, 'attempt' => $attempt->attempt_number, 'outcome' => $outcome, 'transport' => $attempt->transport,
            'response_code' => $data['response_code'] ?? null, 'error_code' => $data['error_code'] ?? null,
        ], fn ($v) => $v !== null), companyId: $event->company_id, userId: $attempt->requested_by);

        return $attempt->fresh();
    }

    private function asoCancelled(EsocialEvent $event): bool
    {
        return $event->aso_id !== null && Aso::withTrashed()->whereKey($event->aso_id)->whereNotNull('cancelled_at')->exists();
    }

    private function endpoint(EsocialEvent $event): string
    {
        return (string) (config('esocial.transmission.endpoints')[$event->environment] ?? '');
    }
}
