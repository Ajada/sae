<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Jobs\TransmitEsocialEventJob;
use App\Models\ActivityLog;
use App\Models\EsocialEvent;
use App\Models\EsocialTransmissionAttempt;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use App\Services\Esocial\Signature\XmlDsigProfile;
use App\Services\Esocial\Transmission\CurlSoapTransport;
use App\Services\Esocial\Transmission\EsocialTransport;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SignedEventStorage;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use App\Services\Esocial\Transmission\TransportException;
use App\Services\Esocial\Transmission\TransportRequest;
use App\Services\Esocial\Transmission\TransportResponse;
use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/**
 * PR 5 — fluxo de transmissão com transporte SIMULADO. Nenhum teste acessa rede ou endpoints oficiais.
 * Onde o fluxo real precisa rodar, a configuração liga APENAS o transporte simulado.
 */
class S2220TransmissionTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private array $a;
    private EsocialEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
        $this->authorizeOwnCertificate($this->a);
        $this->event = $this->preparedEvent($this->a);
    }

    private function service(): S2220TransmissionService
    {
        return app(S2220TransmissionService::class);
    }

    private function simulated(string $scenario = 'received'): SimulatedTransport
    {
        return new SimulatedTransport(app(XsdValidator::class), $scenario);
    }

    private function enableSimulatedFlow(): void
    {
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.driver' => 'simulated', 'esocial.transmission.restricted_enabled' => false]);
    }

    /** Transporte "externo" espião: falha o teste se for chamado. */
    private function forbiddenExternalTransport(): EsocialTransport
    {
        return new class implements EsocialTransport {
            public int $calls = 0;
            public function name(): string { return 'curl'; }
            public function isExternal(): bool { return true; }
            public function send(TransportRequest $request): TransportResponse { $this->calls++; throw new \LogicException('Rede não pode ser usada.'); }
        };
    }

    // ------------------------------------------------------------ bloqueios

    public function test_transmission_is_blocked_by_default_and_nothing_is_sent(): void
    {
        $transport = $this->simulated();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $transport);

        $this->assertSame('blocked', $attempt->outcome);
        $this->assertSame('transmission_disabled', $attempt->error_code);
        $this->assertSame(0, $transport->calls);
        $this->assertSame(EsocialEvent::PREPARED, $this->event->fresh()->status);
    }

    public function test_external_transport_is_blocked_for_restricted_and_production(): void
    {
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.restricted_enabled' => false]);
        $spy = $this->forbiddenExternalTransport();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $spy);
        $this->assertSame(['blocked', 'restricted_disabled'], [$attempt->outcome, $attempt->error_code]);

        // Produção é bloqueada no código, mesmo com tudo habilitado.
        config(['esocial.transmission.restricted_enabled' => true]);
        DB::table('esocial_events')->where('id', $this->event->id)->update(['environment' => 1]);
        $attempt = $this->service()->transmit($this->event->fresh(), $this->operator(), $spy);
        $this->assertSame(['blocked', 'production_blocked'], [$attempt->outcome, $attempt->error_code]);

        $this->assertSame(0, $spy->calls, 'O transporte externo nunca foi chamado.');
        $this->assertSame(EsocialEvent::PREPARED, $this->event->fresh()->status);
    }

    public function test_curl_transport_refuses_before_any_network_and_never_disables_tls_checks(): void
    {
        $curl = app(CurlSoapTransport::class);
        $request = new TransportRequest('https://exemplo.invalid/servico', 'acao', '<x/>', 2, $this->event->certificate);

        // Gate desabilitado (padrão): recusa antes de qualquer conexão.
        try {
            $curl->send($request);
            $this->fail('Deveria bloquear.');
        } catch (TransportException $e) {
            $this->assertSame([TransportException::BLOCKED, 'transmission_disabled'], [$e->kind, $e->detail]);
        }

        // Mesmo liberado, endpoint que não é oficial é recusado antes da conexão.
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.restricted_enabled' => true]);
        try {
            $curl->send($request);
            $this->fail('Deveria recusar endpoint não oficial.');
        } catch (TransportException $e) {
            $this->assertSame('endpoint_not_allowed', $e->detail);
        }
        config(['esocial.transmission.enabled' => false, 'esocial.transmission.restricted_enabled' => false]);

        // Opções TLS: verificação sempre ligada; certificado em memória (P12); sem cadeia configurada => bloqueio.
        try {
            $curl->options($request, 'p12', 'senha');
            $this->fail('Sem cadeia ICP-Brasil deveria bloquear.');
        } catch (TransportException $e) {
            $this->assertSame('ca_bundle_missing', $e->detail);
        }
        $ca = tempnam(sys_get_temp_dir(), 'ca');
        file_put_contents($ca, 'CA FICTICIA');
        config(['esocial.transmission.ca_bundle' => $ca]);
        $options = $curl->options($request, 'p12-em-memoria', 'senha');
        unlink($ca);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame('P12', $options[CURLOPT_SSLCERTTYPE]);
        $this->assertSame('p12-em-memoria', $options[CURLOPT_SSLCERT_BLOB]);
        $this->assertArrayNotHasKey(CURLOPT_SSLCERT, $options, 'Nenhum arquivo de certificado em disco.');
        $this->assertArrayNotHasKey(CURLOPT_SSLKEY, $options);
        $this->assertSame(CURL_SSLVERSION_TLSv1_2, $options[CURLOPT_SSLVERSION]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
    }

    // ------------------------------------------------------------ retornos simulados

    public function test_received_lote_keeps_exact_signed_xml_and_is_not_official_acceptance(): void
    {
        $this->enableSimulatedFlow();
        $transport = $this->simulated('received');

        $attempt = $this->service()->transmit($this->event, $this->operator(), $transport);

        $event = $this->event->fresh();
        $this->assertSame('received', $attempt->outcome);
        $this->assertSame(EsocialEvent::RECEIVED, $event->status, 'Recebido, NÃO aceito: aceitação depende do recibo oficial.');
        $this->assertNull($event->accepted_at);
        $this->assertStringStartsWith('1.8.', $event->last_protocol);
        $this->assertSame('201', $event->last_response_code);
        $this->assertTrue($attempt->simulated);

        // O lote enviado contém o XML assinado byte a byte e a assinatura continua válida dentro do lote.
        $xml = app(SignedEventStorage::class)->read($event);
        $fragment = trim(preg_replace('/^\s*<\?xml[^>]*\?>\s*/', '', $xml));
        $this->assertStringContainsString('<evento Id="'.$event->event_id.'">'.$fragment.'</evento>', $transport->lastRequest->envelope);
        // Recorta os bytes exatos dentro de <evento> (como o servidor recebe) e verifica a assinatura.
        // Obs.: não usar DOMDocument::importNode para isso — o libxml cria "xmlns:default" e prefixa a
        // <Signature>, alterando a estrutura (artefato da cópia, não do lote).
        preg_match('#<evento Id="'.$event->event_id.'">(.*?)</evento>#s', $transport->lastRequest->envelope, $m);
        $inLote = app(EventSignatureVerifier::class)->verify($m[1], config('esocial.xsd_path').'/evtMonit.xsd',
            $event->event_id, $event->certificate->thumbprint_sha256);
        $this->assertTrue($inLote->valid, 'Falhas: '.implode(', ', $inLote->failedChecks()));
        // O envelope é XML bem formado com uma única assinatura (o lote já foi validado no XSD pelo LoteBuilder).
        $lote = new DOMDocument;
        $lote->loadXML($transport->lastRequest->envelope);
        $this->assertSame(1, $lote->getElementsByTagNameNS(XmlDsigProfile::DSIG_NS, 'Signature')->length);
        $this->assertStringContainsString('<ideTransmissor><tpInsc>1</tpInsc><nrInsc>11222333000181</nrInsc></ideTransmissor>', $transport->lastRequest->envelope);

        // Nunca reenviado depois de recebido.
        $this->expectException(TransmissionRefusedException::class);
        $this->service()->transmit($event, $this->operator(), $transport);
    }

    public function test_server_error_allows_retry_with_same_xml_and_same_id(): void
    {
        $this->enableSimulatedFlow();

        $first = $this->service()->transmit($this->event, $this->operator(), $this->simulated('server_error'));
        $this->assertSame(['server_error', EsocialEvent::SEND_FAILED], [$first->outcome, $this->event->fresh()->status]);

        $second = $this->service()->transmit($this->event->fresh(), $this->operator(), $this->simulated('received'));
        $this->assertSame('received', $second->outcome);
        $this->assertSame([1, 2], [$first->attempt_number, $second->attempt_number]);
        $this->assertSame($first->lote_sha256, $second->lote_sha256, 'Mesmo lote (mesmo XML assinado, mesmo Id).');
        $this->assertSame(1, EsocialEvent::count());
    }

    public function test_network_failure_before_send_can_be_retried_but_timeout_is_unknown_without_resend(): void
    {
        $this->enableSimulatedFlow();

        $failed = $this->service()->transmit($this->event, $this->operator(), $this->simulated('connection_failed'));
        $this->assertSame(['connection_failed', EsocialEvent::SEND_FAILED], [$failed->outcome, $this->event->fresh()->status]);

        $timeout = $this->service()->transmit($this->event->fresh(), $this->operator(), $this->simulated('timeout'));
        $this->assertSame(['timeout_unknown', EsocialEvent::UNKNOWN], [$timeout->outcome, $this->event->fresh()->status]);

        try {
            $this->service()->transmit($this->event->fresh(), $this->operator(), $this->simulated('received'));
            $this->fail('Resultado desconhecido não pode ser reenviado automaticamente.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('requires_reconciliation', $e->errorCode);
        }
    }

    public function test_invalid_response_is_unknown(): void
    {
        $this->enableSimulatedFlow();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $this->simulated('invalid_response'));

        $this->assertSame(['invalid_response', EsocialEvent::UNKNOWN], [$attempt->outcome, $this->event->fresh()->status]);
    }

    public function test_rejected_lote_records_occurrences_and_allows_new_preparation(): void
    {
        $this->enableSimulatedFlow();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $this->simulated('rejected_schema'));

        $this->assertSame(['rejected', '402'], [$attempt->outcome, $attempt->response_code]);
        $this->assertSame('613', (string) $attempt->occurrences[0]['codigo']);
        $this->assertSame(EsocialEvent::REJECTED, $this->event->fresh()->status);
        $this->assertNull($this->event->fresh()->dedupe_key);

        $new = $this->preparedEvent($this->a);
        $this->assertNotSame($this->event->event_id, $new->event_id, 'Após rejeição, novo evento com novo Id.');
    }

    public function test_transmitter_different_from_tls_certificate_is_rejected_by_simulated_rule_607(): void
    {
        $this->enableSimulatedFlow();
        DB::table('esocial_events')->where('id', $this->event->id)->update(['transmitter_nr_insc' => '11444777000161']);

        $attempt = $this->service()->transmit($this->event->fresh(), $this->operator(), $this->simulated('received'));

        $this->assertSame(['rejected', '401'], [$attempt->outcome, $attempt->response_code]);
        $this->assertSame('607', (string) $attempt->occurrences[0]['codigo']);
    }

    // ------------------------------------------------------------ integridade e credencial

    public function test_tampered_stored_xml_is_never_sent(): void
    {
        $this->enableSimulatedFlow();
        $disk = Storage::disk('esocial_events');
        $disk->put($this->event->xml_path, $disk->get($this->event->xml_path).'x');
        $transport = $this->simulated();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $transport);

        $this->assertSame(['integrity_failed', 'xml_unreadable'], [$attempt->outcome, $attempt->error_code]);
        $this->assertSame(0, $transport->calls);
        $this->assertSame(EsocialEvent::SEND_FAILED, $this->event->fresh()->status);
    }

    public function test_revoked_certificate_after_preparation_blocks_sending(): void
    {
        $this->enableSimulatedFlow();
        $this->postJson("/api/v1/certificates/{$this->event->certificate->uuid}/revoke", ['reason' => 'Teste'])->assertOk();
        $transport = $this->simulated();

        $attempt = $this->service()->transmit($this->event, $this->operator(), $transport);

        $this->assertSame('credential_changed', $attempt->outcome);
        $this->assertSame(0, $transport->calls);
    }

    // ------------------------------------------------------------ concorrência e recuperação

    public function test_concurrent_send_is_refused_and_attempt_numbers_are_unique(): void
    {
        $this->enableSimulatedFlow();
        DB::table('esocial_events')->where('id', $this->event->id)->update(['status' => EsocialEvent::SENDING, 'status_changed_at' => now()]);

        try {
            $this->service()->transmit($this->event->fresh(), $this->operator(), $this->simulated());
            $this->fail('Envio simultâneo deveria ser recusado.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('already_sending', $e->errorCode);
        }

        EsocialTransmissionAttempt::create(['company_id' => $this->event->company_id, 'esocial_event_id' => $this->event->id,
            'attempt_number' => 1, 'transport' => 'simulated', 'environment' => 2, 'started_at' => now()]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        EsocialTransmissionAttempt::create(['company_id' => $this->event->company_id, 'esocial_event_id' => $this->event->id,
            'attempt_number' => 1, 'transport' => 'simulated', 'environment' => 2, 'started_at' => now()]);
    }

    public function test_interrupted_sending_becomes_unknown_without_resend(): void
    {
        $this->enableSimulatedFlow();
        DB::table('esocial_events')->where('id', $this->event->id)->update(['status' => EsocialEvent::SENDING, 'status_changed_at' => now()->subHour()]);
        EsocialTransmissionAttempt::create(['company_id' => $this->event->company_id, 'esocial_event_id' => $this->event->id,
            'attempt_number' => 1, 'transport' => 'simulated', 'environment' => 2, 'started_at' => now()->subHour()]);

        $this->artisan('sae:esocial-recover-stuck')->assertExitCode(0);

        $this->assertSame(EsocialEvent::UNKNOWN, $this->event->fresh()->status);
        $this->assertSame('interrupted', EsocialTransmissionAttempt::firstOrFail()->outcome);
    }

    public function test_queue_job_is_unique_has_no_automatic_retry_and_respects_the_gate(): void
    {
        $job = new TransmitEsocialEventJob($this->event->id);
        $this->assertSame('esocial-event-'.$this->event->id, $job->uniqueId());
        $this->assertSame(1, $job->tries);

        // PR 7: sem usuário, o job roda como processo interno 'queue:transmit', NÃO autorizado por padrão.
        $job->handle($this->service());
        $this->assertSame(0, EsocialTransmissionAttempt::count(), 'Sem autorização explícita, nada é tentado.');

        config(['esocial.permissions.system.transmit' => [TransmitEsocialEventJob::PROCESS]]); // autorização futura e explícita
        $job->handle($this->service()); // gate desabilitado por padrão

        $this->assertSame('blocked', EsocialTransmissionAttempt::firstOrFail()->outcome);
        $this->assertSame(TransmitEsocialEventJob::PROCESS, EsocialTransmissionAttempt::firstOrFail()->system_process);
        $this->assertSame('local_block', EsocialTransmissionAttempt::firstOrFail()->toPublicArray()['origin']);
        $this->assertSame(EsocialEvent::PREPARED, $this->event->fresh()->status);
    }

    // ------------------------------------------------------------ simulação pela API (dry-run)

    public function test_simulation_endpoint_never_changes_event_status_and_is_labeled(): void
    {
        foreach (['received', 'timeout', 'rejected_schema'] as $scenario) {
            $this->postJson($this->eventsUrl($this->a).'/'.$this->event->uuid.'/simulate', ['scenario' => $scenario])->assertOk()
                ->assertJsonPath('attempt.simulated', true)->assertJsonPath('attempt.dry_run', true)
                ->assertJsonPath('events.0.status', 'prepared');
        }
        $this->postJson($this->eventsUrl($this->a).'/'.$this->event->uuid.'/simulate', ['scenario' => 'enviar_de_verdade'])->assertStatus(422);

        $this->assertSame(3, EsocialTransmissionAttempt::where('dry_run', true)->count());
        $this->assertSame(0, $this->event->fresh()->attempts_count, 'Simulações não contam como tentativas reais.');
        $logs = ActivityLog::all()->toJson().json_encode(EsocialTransmissionAttempt::all()->map->toPublicArray());
        foreach (['52998224725', '<evtMonit', '<SignatureValue>', 'PRIVATE KEY'] as $needle) {
            $this->assertStringNotContainsString($needle, $logs);
        }
    }
}
