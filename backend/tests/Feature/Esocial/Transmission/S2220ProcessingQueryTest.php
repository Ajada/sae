<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\ActivityLog;
use App\Models\DigitalCertificate;
use App\Models\EsocialEvent;
use App\Models\EsocialStatusQuery;
use App\Services\Esocial\Transmission\EsocialTransport;
use App\Services\Esocial\Transmission\ProcessingQueryEnvelope;
use App\Services\Esocial\Transmission\S2220ProcessingQueryService;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedQueryTransport;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use App\Services\Esocial\Transmission\TransportRequest;
use App\Services\Esocial\Transmission\TransportResponse;
use App\Services\Esocial\Xml\XsdValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/**
 * PR 6 — consulta do processamento do lote, recibos, ocorrências e conciliação. Somente transportes SIMULADOS
 * e certificados fictícios; nenhum teste acessa rede ou endpoints governamentais.
 */
class S2220ProcessingQueryTest extends TestCase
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

    private function queries(): S2220ProcessingQueryService { return app(S2220ProcessingQueryService::class); }

    private function sim(string $scenario, ?EsocialEvent $event = null): SimulatedQueryTransport
    {
        return new SimulatedQueryTransport(app(XsdValidator::class), $scenario, $event ?? $this->event->fresh());
    }

    /** Coloca o evento em RECEIVED pelo fluxo real com transporte de envio simulado (gera protocolo). */
    private function received(): EsocialEvent
    {
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.driver' => 'simulated', 'esocial.transmission.restricted_enabled' => false]);
        app(S2220TransmissionService::class)->transmit($this->event, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));

        return tap($this->event->fresh(), fn ($e) => $this->assertSame(EsocialEvent::RECEIVED, $e->status));
    }

    private function query(string $scenario): EsocialStatusQuery
    {
        return $this->queries()->query($this->event->fresh(), $this->operator(), $this->sim($scenario));
    }

    private function url(string $suffix = ''): string { return $this->eventsUrl($this->a).$suffix; }

    // ------------------------------------------------------------ contrato e XSD

    public function test_query_request_follows_official_xsd_and_wsdl(): void
    {
        $env = app(ProcessingQueryEnvelope::class);
        $message = $env->request('1.8.202612.0000000000000000042');
        $this->assertTrue(app(XsdValidator::class)->validate($message, config('esocial.communication.query_xsd'))->valid);
        $soap = $env->wrap($message);
        $this->assertStringContainsString('<v1:ConsultarLoteEventos><v1:consulta><eSocial xmlns="'.config('esocial.communication.query_namespace').'">', $soap);
        $this->assertSame('1.8.202612.0000000000000000042', $env->protocolFrom($soap));

        $this->expectException(\InvalidArgumentException::class);
        $env->request('1.8.abc<x/>');
    }

    public function test_every_simulated_return_is_valid_against_official_xsds(): void
    {
        $env = app(ProcessingQueryEnvelope::class);
        $request = new TransportRequest('x', 'y', $env->wrap($env->request('1.8.202612.0000000000000000042')), 2, $this->event->certificate);
        foreach (['processing', 'accepted', 'accepted_duplicate', 'event_rejected', 'lote_rejected', 'invalid_protocol', 'lote_not_found'] as $s) {
            $result = $env->parse($this->sim($s)->send($request)->body); // lança se fora dos XSDs de lote e de evento
            $this->assertNotSame('', $result->code, $s);
        }
        foreach (['malformed', 'xsd_mismatch'] as $s) {
            try {
                $env->parse($this->sim($s)->send($request)->body);
                $this->fail("$s deveria ser recusado");
            } catch (\App\Services\Esocial\Transmission\InvalidResponseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------ máquina de estados (fluxo real, transporte simulado)

    public function test_processing_then_accepted_with_official_receipt_is_idempotent_and_never_regresses(): void
    {
        $this->received();

        $q1 = $this->query('processing');
        $this->assertSame(['processing', true], [$q1->outcome, $q1->applied]);
        $this->assertSame(EsocialEvent::PROCESSING, $this->event->fresh()->status);
        $this->assertSame(60, $q1->estimated_seconds);

        $q2 = $this->query('accepted');
        $e = $this->event->fresh();
        // Fluxo real exercitado com transporte SIMULADO: aceito, mas a origem NÃO é oficial (PR 7).
        $this->assertSame([EsocialEvent::ACCEPTED, 'simulated_flow', true], [$e->status, $e->result_source, $q2->applied]);
        $this->assertSame('not_performed', $e->toPublicArray()['official_validation']);
        $this->assertFalse($q2->toPublicArray()['receipt_official']);
        $this->assertSame($q2->receipt_number, $e->receipt_number);
        $this->assertNotNull($e->processed_at);
        $this->assertNotNull($e->accepted_at);

        // Evento aceito não é mais consultado.
        try {
            $this->query('accepted');
            $this->fail('Aceito é final.');
        } catch (TransmissionRefusedException $ex) {
            $this->assertSame('not_queryable', $ex->errorCode);
        }
        $after = $this->event->fresh();
        $this->assertSame([EsocialEvent::ACCEPTED, $e->receipt_number], [$after->status, $after->receipt_number]);
        $this->assertSame(2, $after->queries_count);
        $this->assertSame([1, 2], $after->queries()->pluck('query_number')->all(), 'Numeração única e sequencial.');
        $this->assertFalse((bool) DB::table('asos')->where('id', $this->a['aso']->id)->value('esocial_submitted'), 'Declaração manual intocada.');
    }

    public function test_late_or_concurrent_return_never_overwrites_a_final_result(): void
    {
        $this->received();
        $inner = $this->sim('event_rejected');
        $eventId = $this->event->id;
        // Enquanto esta consulta está "na rede", outra consulta concluiu e registrou o aceite.
        $racing = new class($inner, $eventId) implements EsocialTransport {
            public function __construct(private SimulatedQueryTransport $inner, private int $id) {}
            public function name(): string { return 'simulated'; }
            public function isExternal(): bool { return false; }
            public function send(TransportRequest $r): TransportResponse
            {
                EsocialEvent::whereKey($this->id)->update(['status' => EsocialEvent::ACCEPTED, 'receipt_number' => '1.2.0000000000000000001', 'result_source' => 'official']);

                return $this->inner->send($r);
            }
        };
        $q = $this->queries()->query($this->event->fresh(), $this->operator(), $racing);
        $this->assertSame(['event_rejected', false, EsocialEvent::ACCEPTED], [$q->outcome, $q->applied, $q->event_status_after]);
        $this->assertSame('1.2.0000000000000000001', $this->event->fresh()->receipt_number);
        $this->assertNotNull($this->event->fresh()->dedupe_key, 'Aceito mantém a chave (não libera nova preparação).');
    }

    public function test_event_rejected_keeps_occurrences_encrypted_and_allows_new_preparation(): void
    {
        $this->received();
        $q = $this->query('event_rejected');
        $e = $this->event->fresh();

        $this->assertSame([EsocialEvent::REJECTED, '401', null], [$e->status, $e->last_event_response_code, $e->dedupe_key]);
        $this->assertSame('9999', $q->occurrences[0]['codigo']);
        $raw = (string) DB::table('esocial_status_queries')->where('id', $q->id)->value('occurrences');
        $this->assertStringNotContainsString('Ocorrência fictícia', $raw, 'Ocorrências cifradas em repouso.');
        $this->assertStringNotContainsString('Ocorrência fictícia', ActivityLog::all()->toJson(), 'Ocorrências fora da auditoria.');

        $this->postJson($this->url('/prepare'))->assertCreated(); // novo evento após rejeição oficial
    }

    public function test_lote_rejected_marks_event_rejected(): void
    {
        $this->received();
        $this->assertSame('lote_rejected', $this->query('lote_rejected')->outcome);
        $this->assertSame(EsocialEvent::REJECTED, $this->event->fresh()->status);
    }

    public function test_failures_and_inconclusive_returns_never_change_the_event(): void
    {
        $this->received();
        $expected = ['invalid_protocol' => 'request_rejected', 'server_error' => 'server_error', 'unavailable' => 'unavailable',
            'timeout' => 'unavailable', 'malformed' => 'invalid_response', 'xsd_mismatch' => 'invalid_response'];
        foreach ($expected as $scenario => $outcome) {
            $q = $this->query($scenario);
            $this->assertSame([$outcome, false], [$q->outcome, $q->applied], $scenario);
            $this->assertSame(EsocialEvent::RECEIVED, $this->event->fresh()->status, $scenario);
        }
        $this->assertNull($this->event->fresh()->reconciliation_status);
    }

    public function test_lote_not_found_requires_intervention_without_declaring_rejection(): void
    {
        $this->received();
        $this->assertSame('lote_not_found', $this->query('lote_not_found')->outcome);
        $e = $this->event->fresh();
        $this->assertSame([EsocialEvent::RECEIVED, 'needs_intervention', 'lote_not_found'], [$e->status, $e->reconciliation_status, $e->reconciliation_reason]);
        $this->assertNull($e->receipt_number);
    }

    public function test_return_from_another_employer_or_protocol_is_discarded(): void
    {
        $this->received();
        $other = $this->event->fresh()->replicate();
        $other->employer_nr_insc = '45723174';
        $other->event_id = $this->event->event_id;
        $q = $this->queries()->query($this->event->fresh(), $this->operator(), $this->sim('accepted', $other));
        $this->assertSame(['mismatch', false], [$q->outcome, $q->applied]);
        $this->assertSame(EsocialEvent::RECEIVED, $this->event->fresh()->status);

        // Lote processado, mas sem o Id deste evento.
        $other = $this->event->fresh()->replicate();
        $other->event_id = 'ID1112223330000002026120400000000000001';
        $q = $this->queries()->query($this->event->fresh(), $this->operator(), $this->sim('accepted', $other));
        $this->assertSame('event_missing', $q->outcome);
        $this->assertSame(['received', 'needs_intervention'], [$this->event->fresh()->status, $this->event->fresh()->reconciliation_status]);
    }

    // ------------------------------------------------------------ bloqueios, credencial e permissões

    public function test_real_query_is_blocked_by_default_and_production_is_blocked(): void
    {
        $this->received();
        config(['esocial.transmission.enabled' => false]);
        $spy = new class implements EsocialTransport {
            public int $calls = 0;
            public function name(): string { return 'curl'; }
            public function isExternal(): bool { return true; }
            public function send(TransportRequest $r): TransportResponse { $this->calls++; throw new \LogicException('rede'); }
        };
        $this->assertSame('blocked', $this->queries()->query($this->event->fresh(), $this->operator(), $spy)->outcome);
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.restricted_enabled' => false]);
        $this->assertSame('restricted_disabled', $this->queries()->query($this->event->fresh(), $this->operator(), $spy)->error_code);
        $this->event->forceFill(['environment' => 1])->save();
        config(['esocial.transmission.restricted_enabled' => true]);
        $this->assertSame('production_blocked', $this->queries()->query($this->event->fresh(), $this->operator(), $spy)->error_code);
        $this->assertSame(0, $spy->calls, 'Nenhuma chamada externa.');
        $this->assertSame(EsocialEvent::RECEIVED, $this->event->fresh()->status);
    }

    public function test_query_uses_a_certificate_of_the_same_transmitter(): void
    {
        $this->received();
        $original = $this->event->certificate;
        $this->assertSame($original->id, $this->queries()->certificateFor($this->event->fresh())->id);

        $original->forceFill(['status' => DigitalCertificate::REVOKED, 'revoked_at' => now()])->save();
        $this->assertNull($this->queries()->certificateFor($this->event->fresh()));
        $q = $this->query('accepted');
        $this->assertSame('credential_unavailable', $q->outcome);
        $this->assertSame(EsocialEvent::RECEIVED, $this->event->fresh()->status);

        // Outro certificado ativo da mesma conta e MESMO CNPJ: aceito para consultar (Manual 7.6.7).
        $other = $this->uploadCertificate([], $this->makePkcs12('EMPRESA FICTICIA LTDA:11222333000181', keySlot: 'b'))->assertCreated()->json('certificate.uuid');
        $this->assertSame($other, $this->queries()->certificateFor($this->event->fresh())?->uuid);
    }

    public function test_official_query_and_transmission_are_not_permitted_to_any_user(): void
    {
        $this->received();
        foreach ([fn () => $this->queries()->query($this->event->fresh(), \App\Services\Esocial\OperationContext::user($this->a['user']->id), $this->sim('accepted')),
            fn () => app(S2220TransmissionService::class)->transmit($this->event->fresh(), \App\Services\Esocial\OperationContext::user($this->a['user']->id))] as $call) {
            try {
                $call();
                $this->fail('Deveria recusar.');
            } catch (TransmissionRefusedException $e) {
                $this->assertSame('not_permitted', $e->errorCode);
            }
        }
        $this->getJson($this->url())->assertOk()->assertJsonPath('permissions.transmit', false)
            ->assertJsonPath('permissions.query_official', false)->assertJsonPath('transmission.real_query_available', false);
    }

    // ------------------------------------------------------------ conciliação

    public function test_unknown_without_protocol_requires_intervention_and_is_never_resent(): void
    {
        config(['esocial.transmission.enabled' => true]);
        app(S2220TransmissionService::class)->transmit($this->event, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'timeout'));
        $this->assertSame(EsocialEvent::UNKNOWN, $this->event->fresh()->status);

        try {
            $this->queries()->query($this->event->fresh(), $this->operator(), $this->sim('accepted'));
            $this->fail('Sem protocolo não há consulta.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('no_protocol', $e->errorCode);
        }

        $this->artisan('sae:esocial-reconcile')->expectsOutputToContain('Necessitam intervenção: 1')
            ->expectsOutput('Nenhum evento foi reenviado.')->assertExitCode(0);
        $e = $this->event->fresh();
        $this->assertSame([EsocialEvent::UNKNOWN, 'needs_intervention', 'no_protocol', null],
            [$e->status, $e->reconciliation_status, $e->reconciliation_reason, $e->receipt_number]);
        $this->assertSame(1, $e->attempts()->count(), 'Nada foi reenviado.');

        $this->expectException(TransmissionRefusedException::class);
        app(S2220TransmissionService::class)->transmit($e, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));
    }

    public function test_unknown_with_protocol_is_reconciled_by_query(): void
    {
        $this->received();
        $this->event->forceFill(['status' => EsocialEvent::UNKNOWN])->save(); // ex.: resposta perdida após a recepção
        $this->getJson($this->url())->assertJsonPath('events.0.reconciliation.protocol_known', true)
            ->assertJsonPath('events.0.reconciliation.automatic_resend', false);

        $q = $this->query('accepted');
        $e = $this->event->fresh();
        $this->assertSame([EsocialEvent::ACCEPTED, true], [$e->status, $q->applied]);
    }

    // ------------------------------------------------------------ simulação pela API

    public function test_simulated_query_via_api_never_changes_event_nor_presents_receipt_as_official(): void
    {
        $response = $this->postJson($this->url('/'.$this->event->uuid.'/simulate-query'), ['scenario' => 'accepted'])->assertOk()
            ->assertJsonPath('query.source', 'simulation')->assertJsonPath('query.receipt_official', false)
            ->assertJsonPath('query.protocol_fictitious', true)
            ->assertJsonPath('events.0.status', 'prepared')->assertJsonPath('events.0.receipt_number', null)
            ->assertJsonPath('events.0.official_validation', 'not_performed');
        $this->assertStringStartsWith('SIMULADO', $response->json('query.receipt_number'));
        foreach (['52998224725', '<evtMonit', '<eSocial', 'PRIVATE KEY'] as $needle) {
            $this->assertStringNotContainsString($needle, $response->getContent());
        }
        $this->postJson($this->url('/'.$this->event->uuid.'/simulate-query'), ['scenario' => 'inexistente'])->assertStatus(422);
        $this->assertSame(0, $this->event->fresh()->queries_count, 'Simulação não conta como consulta real.');
    }

    public function test_other_tenant_cannot_query_or_replace(): void
    {
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($b['user']);
        $this->postJson($this->url('/'.$this->event->uuid.'/simulate-query'), ['scenario' => 'accepted'])->assertNotFound();
        $this->postJson($this->url('/'.$this->event->uuid.'/replace'), ['confirm' => true])->assertNotFound();
        $this->postJson($this->eventsUrl($b).'/'.$this->event->uuid.'/simulate-query', ['scenario' => 'accepted'])->assertNotFound();
        $this->assertSame(0, EsocialStatusQuery::count());
    }

    public function test_cors_does_not_reflect_arbitrary_origins(): void
    {
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $evil = $this->call('OPTIONS', '/api/v1/user', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
        $this->assertNotSame('https://evil.example', $evil->headers->get('Access-Control-Allow-Origin'));
        $dev = $this->call('OPTIONS', '/api/v1/user', [], [], [], ['HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
        $this->assertSame('http://localhost:5173', $dev->headers->get('Access-Control-Allow-Origin'));
    }
}
