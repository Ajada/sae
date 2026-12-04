<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\ActivityLog;
use App\Models\EsocialEvent;
use App\Models\EsocialStatusQuery;
use App\Models\EsocialTransmissionAttempt;
use App\Services\Esocial\OperationContext;
use App\Services\Esocial\Transmission\EsocialTransport;
use App\Services\Esocial\Transmission\EventContentIntegrity;
use App\Services\Esocial\Transmission\FingerprintKeyring;
use App\Services\Esocial\Transmission\OperationOrigin;
use App\Services\Esocial\Transmission\ProcessingPollSchedule;
use App\Services\Esocial\Transmission\S2220EventPreparer;
use App\Services\Esocial\Transmission\S2220ProcessingQueryService;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedQueryTransport;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use App\Services\Esocial\Transmission\TransportException;
use App\Services\Esocial\Transmission\TransportRequest;
use App\Services\Esocial\Transmission\TransportResponse;
use App\Services\Esocial\Xml\XsdValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/**
 * PR 7 — operação controlada: contextos explícitos (sem autorização implícita), origem verdadeira, assinatura do
 * retorno, conferência pré-envio, agenda de consultas, rotação de chaves das impressões e substituição segura.
 * Nenhum teste acessa a rede: transportes "externos" aqui são classes de teste em memória.
 */
class S2220OperationControlTest extends TestCase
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

    private function transmission(): S2220TransmissionService { return app(S2220TransmissionService::class); }
    private function queries(): S2220ProcessingQueryService { return app(S2220ProcessingQueryService::class); }
    private function url(string $suffix = ''): string { return $this->eventsUrl($this->a).$suffix; }

    private function received(): EsocialEvent
    {
        config(['esocial.transmission.enabled' => true]);
        $this->transmission()->transmit($this->event, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));

        return $this->event->fresh();
    }

    /** Transporte "externo" EM MEMÓRIA (sem rede) que devolve uma resposta pronta ou lança uma falha. */
    private function fakeExternal(?\Closure $respond): EsocialTransport
    {
        return new class($respond) implements EsocialTransport {
            public int $calls = 0;
            public function __construct(private ?\Closure $respond) {}
            public function name(): string { return 'curl'; }
            public function isExternal(): bool { return true; }
            public function send(TransportRequest $r): TransportResponse
            {
                $this->calls++;
                if (! $this->respond) {
                    throw new TransportException(TransportException::CONNECTION_FAILED, 'sem rede (teste)', 'curl_7');
                }

                return ($this->respond)($r);
            }
        };
    }

    // ------------------------------------------------------------ execução sem usuário / processos internos

    public function test_operations_without_an_authorized_context_are_denied_and_leave_no_trace(): void
    {
        $event = $this->received();
        foreach ([OperationContext::system('scheduler:processing-poll'), OperationContext::system('cli:qualquer'), OperationContext::user($this->a['user']->id)] as $ctx) {
            foreach ([fn () => $this->queries()->query($event->fresh(), $ctx, new SimulatedQueryTransport(app(XsdValidator::class), 'accepted', $event)),
                fn () => $this->transmission()->transmit($event->fresh(), $ctx)] as $call) {
                try {
                    $call();
                    $this->fail('Deveria negar: '.$ctx->actor());
                } catch (TransmissionRefusedException $e) {
                    $this->assertSame('not_permitted', $e->errorCode);
                }
            }
        }
        $this->assertSame(0, EsocialStatusQuery::count());
        $this->assertSame(1, EsocialTransmissionAttempt::count(), 'Só a tentativa do arranjo do teste.');

        // Comandos CLI não contornam a política.
        $event->forceFill(['status' => EsocialEvent::UNKNOWN])->save();
        $this->artisan('sae:esocial-reconcile')->expectsOutputToContain('Negados (processo sem autorização): 1')->assertExitCode(0);
        $event->forceFill(['status' => EsocialEvent::RECEIVED, 'next_query_at' => now()->subMinute()])->save();
        $this->artisan('sae:esocial-poll-processing')->expectsOutputToContain('Negados (processo sem autorização): 1')->assertExitCode(0);
        $this->assertSame(0, EsocialStatusQuery::count());
        $this->assertSame(EsocialEvent::RECEIVED, $event->fresh()->status);
    }

    public function test_turning_on_transmission_flags_does_not_grant_permission_nor_release(): void
    {
        $ca = tempnam(sys_get_temp_dir(), 'ca');
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.restricted_enabled' => true,
            'esocial.transmission.driver' => 'curl', 'esocial.transmission.ca_bundle' => $ca]);

        try {
            $this->transmission()->transmit($this->event->fresh(), OperationContext::user($this->a['user']->id));
            $this->fail('Sem permissão de transmissão.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('not_permitted', $e->errorCode);
        }
        $this->postJson($this->url('/'.$this->event->uuid.'/transmit'), ['confirm' => true])->assertForbidden()
            ->assertJsonPath('code', 'not_permitted')->assertJsonPath('sent', false);

        // Mesmo com o papel autorizado e tudo configurado, a versão segue travada (423) e nada é tentado.
        config(['esocial.permissions.transmit' => ['owner']]);
        $this->postJson($this->url('/'.$this->event->uuid.'/transmit'), ['confirm' => true])->assertStatus(423)
            ->assertJsonPath('code', 'release_locked')->assertJsonPath('sent', false);
        $this->assertSame(0, EsocialTransmissionAttempt::count());
        $this->assertSame(EsocialEvent::PREPARED, $this->event->fresh()->status);
        @unlink($ca);
    }

    public function test_preflight_lists_every_check_in_plain_language_without_network(): void
    {
        $this->postJson($this->url('/'.$this->event->uuid.'/transmit'), [])->assertStatus(422); // confirmação obrigatória
        $r = $this->getJson($this->url('/'.$this->event->uuid.'/transmission-check'))->assertOk()
            ->assertJsonPath('ready', false)->assertJsonPath('summary.event_id', $this->event->event_id)
            ->assertJsonPath('summary.destination', 'Produção restrita (tpAmb 2)');
        $checks = collect($r->json('checks'))->keyBy('code');
        foreach (['tenant', 'aso_active', 'credential', 'readiness', 'storage', 'signature', 'content', 'state', 'environment'] as $ok) {
            $this->assertTrue($checks[$ok]['ok'], $ok);
        }
        foreach (['permission', 'configuration', 'release'] as $blocked) {
            $this->assertFalse($checks[$blocked]['ok'], $blocked);
        }
        foreach (['52998224725', '<evtMonit', 'PRIVATE KEY'] as $needle) {
            $this->assertStringNotContainsString($needle, $r->getContent());
        }

        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $this->assertFalse(collect($this->getJson($this->url('/'.$this->event->uuid.'/transmission-check'))->json('checks'))
            ->firstWhere('code', 'content')['ok'], 'Evento desatualizado aparece na conferência.');
    }

    // ------------------------------------------------------------ origem verdadeira

    public function test_origin_distinguishes_simulation_local_block_no_response_and_esocial_response(): void
    {
        $this->assertSame(OperationOrigin::SIMULATION, OperationOrigin::of(true, 'received', 200, null, dryRun: true));
        $this->assertSame(OperationOrigin::LOCAL_BLOCK, OperationOrigin::of(false, 'blocked', null, 'transmission_disabled'));
        $this->assertSame(OperationOrigin::LOCAL_BLOCK, OperationOrigin::of(true, 'blocked', null, 'transmission_disabled'));
        $this->assertSame(OperationOrigin::NO_RESPONSE, OperationOrigin::of(false, 'connection_failed', null, 'curl_7'));
        $this->assertSame(OperationOrigin::UNRECOGNIZED, OperationOrigin::of(false, 'invalid_response', 200, 'malformed'));
        $this->assertSame(OperationOrigin::ESOCIAL, OperationOrigin::of(false, 'received', 200));

        // Fluxo real: bloqueio do gate => "Bloqueio local" (nunca "Retorno do eSocial").
        $blocked = $this->transmission()->transmit($this->event->fresh(), $this->operator());
        $this->assertSame(['blocked', 'local_block'], [$blocked->outcome, $blocked->toPublicArray()['origin']]);

        // Transporte "externo" em memória: falha de conexão => "Sem resposta"; resposta válida => "Retorno do eSocial".
        config(['esocial.transmission.enabled' => true, 'esocial.transmission.restricted_enabled' => true]);
        $noNet = $this->transmission()->transmit($this->event->fresh(), $this->operator(), $this->fakeExternal(null));
        $this->assertSame(['connection_failed', 'no_response'], [$noNet->outcome, $noNet->toPublicArray()['origin']]);
        $sim = new SimulatedTransport(app(XsdValidator::class), 'received');
        $ok = $this->transmission()->transmit($this->event->fresh(), $this->operator(), $this->fakeExternal(fn ($r) => $sim->send($r)));
        $this->assertSame(['received', 'esocial_response'], [$ok->outcome, $ok->toPublicArray()['origin']]);
        $this->getJson($this->url())->assertJsonPath('events.0.attempts.0.origin', 'local_block')
            ->assertJsonPath('events.0.attempts.1.origin', 'no_response')->assertJsonPath('events.0.attempts.2.origin', 'esocial_response');
    }

    // ------------------------------------------------------------ assinatura do retorno oficial

    private function signRetorno(string $retornoXml, bool $tamper = false): string
    {
        $store = [];
        openssl_pkcs12_read($this->makePkcs12('ESOCIAL RETORNO FICTICIO'), $store, self::FAKE_PASSWORD);
        $doc = new \DOMDocument;
        $doc->loadXML($retornoXml);
        $ds = 'http://www.w3.org/2000/09/xmldsig#';
        $digest = base64_encode(hash('sha256', $doc->documentElement->C14N(), true));
        $si = '<SignedInfo xmlns="'.$ds.'"><CanonicalizationMethod Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/>'
            .'<SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><Reference URI=""><Transforms>'
            .'<Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><Transform Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/>'
            .'</Transforms><DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><DigestValue>'.$digest.'</DigestValue></Reference></SignedInfo>';
        $siDoc = new \DOMDocument;
        $siDoc->loadXML($si);
        openssl_sign($siDoc->documentElement->C14N(), $value, $store['pkey'], OPENSSL_ALGO_SHA256);
        $cert = preg_replace('/-----[^-]+-----|\s+/', '', $store['cert']);
        $sig = '<Signature xmlns="'.$ds.'">'.$si.'<SignatureValue>'.base64_encode($value).'</SignatureValue><KeyInfo><X509Data><X509Certificate>'
            .$cert.'</X509Certificate></X509Data></KeyInfo></Signature>';
        $signed = preg_replace('#</eSocial>$#', $sig.'</eSocial>', trim(preg_replace('/^<\?xml[^>]*>\s*/', '', $doc->saveXML())));

        return $tamper ? str_replace('Sucesso. [SIMULADO]', 'Sucesso alterado', $signed) : $signed;
    }

    private function externalQueryTransport(string $mode): EsocialTransport
    {
        $event = $this->event->fresh();

        return $this->fakeExternal(function ($r) use ($event, $mode) {
            $body = (new SimulatedQueryTransport(app(XsdValidator::class), 'accepted', $event))->send($r)->body;
            if ($mode === 'unsigned') {
                return new TransportResponse(200, $body, 3);
            }
            $ns = preg_quote(config('esocial.communication.event_return_namespace'), '#');
            $body = preg_replace_callback('#<eSocial xmlns="'.$ns.'">.*?</eSocial>#s', fn ($m) => $this->signRetorno($m[0], $mode === 'tampered'), $body);

            return new TransportResponse(200, $body, 3);
        });
    }

    public function test_accepted_return_from_network_requires_a_valid_signature(): void
    {
        $this->received();
        config(['esocial.transmission.restricted_enabled' => true]);

        foreach (['unsigned' => 'return_signature_missing', 'tampered' => 'return_signature_invalid'] as $mode => $error) {
            $q = $this->queries()->query($this->event->fresh(), $this->operator(), $this->externalQueryTransport($mode));
            $this->assertSame(['invalid_response', $error, false], [$q->outcome, $q->error_code, $q->applied], $mode);
            $this->assertSame(EsocialEvent::RECEIVED, $this->event->fresh()->status);
            $this->assertNull($this->event->fresh()->receipt_number);
        }
        $this->assertSame('needs_intervention', $this->event->fresh()->reconciliation_status);

        $this->event->forceFill(['reconciliation_status' => null])->save();
        $q = $this->queries()->query($this->event->fresh(), $this->operator(), $this->externalQueryTransport('signed'));
        // PR 8: assinatura íntegra, mas sem material de confiança configurado => NÃO é oficial (bloqueio operacional).
        $e = $this->event->fresh();
        $this->assertSame(['invalid_response', 'valid', 'no_trust_material', 'return_trust_no_trust_material'],
            [$q->outcome, $q->return_signature, $q->return_trust, $q->error_code]);
        $this->assertFalse($q->toPublicArray()['receipt_official']);
        $this->assertSame([EsocialEvent::RECEIVED, 'return_trust_material_missing'], [$e->status, $e->reconciliation_reason]);
        // Aceite com cadeia e identidade confiáveis: S2220ReturnTrustTest.
    }

    // ------------------------------------------------------------ agenda de consultas

    public function test_polling_schedule_respects_estimate_limits_and_never_polls_final_or_unknown(): void
    {
        $event = $this->received();
        $this->assertNotNull($event->next_query_at, 'Recepção confirmada agenda a primeira consulta.');
        $this->assertTrue($event->next_query_at->gt(now()->addSeconds(100)));
        $this->assertCount(0, app(ProcessingPollSchedule::class)->due(), 'Ainda não venceu.');

        $this->travel(3)->minutes();
        $this->assertCount(1, app(ProcessingPollSchedule::class)->due());
        config(['esocial.permissions.system.query_official' => [ProcessingPollSchedule::PROCESS]]); // autorização futura explícita
        $counts = app(ProcessingPollSchedule::class)->runOnce($this->queries()); // driver simulado => cenário "processing"
        $this->assertSame(1, $counts['queried']);
        $e = $this->event->fresh();
        $this->assertSame([EsocialEvent::PROCESSING, 'scheduler:processing-poll'], [$e->status, $e->queries()->first()->system_process]);
        $this->assertEqualsWithDelta(60, now()->diffInSeconds($e->next_query_at), 2, 'tempoEstimadoConclusao (60s) respeitado.');

        config(['esocial.polling.max_queries_per_event' => 1]);
        $this->travel(2)->minutes();
        $this->assertSame(1, app(ProcessingPollSchedule::class)->runOnce($this->queries())['limit_reached']);
        $this->assertSame(['needs_intervention', 'poll_limit', null],
            [$this->event->fresh()->reconciliation_status, $this->event->fresh()->reconciliation_reason, $this->event->fresh()->next_query_at]);

        $this->event->forceFill(['status' => EsocialEvent::UNKNOWN, 'reconciliation_status' => null, 'next_query_at' => now()->subHour()])->save();
        $this->assertCount(0, app(ProcessingPollSchedule::class)->due(), 'unknown nunca entra na agenda (sem reenvio automático).');
        $this->event->forceFill(['status' => EsocialEvent::ACCEPTED])->save();
        $this->assertCount(0, app(ProcessingPollSchedule::class)->due(), 'Aceito nunca é consultado de novo.');
    }

    // ------------------------------------------------------------ rotação de chaves das impressões

    public function test_app_key_rotation_does_not_mark_events_as_diverged(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertSame(EventContentIntegrity::IN_SYNC, app(EventContentIntegrity::class)->check($this->event->fresh())['status']);
    }

    public function test_fingerprint_key_rotation_and_legacy_format_are_migrated_safely(): void
    {
        $k1 = 'k1:'.base64_encode(random_bytes(32));
        $k2 = 'k2:'.base64_encode(random_bytes(32));
        config(['esocial.fingerprint.keys' => $k1]);
        app(EventContentIntegrity::class)->rehash($this->event->fresh());
        $this->assertSame('k1', $this->event->fresh()->content_fingerprint['v']);

        config(['esocial.fingerprint.keys' => "$k2,$k1"]); // nova chave atual; k1 mantida para verificação
        $this->assertSame(EventContentIntegrity::IN_SYNC, app(EventContentIntegrity::class)->check($this->event->fresh())['status']);
        $this->assertSame('k1', $this->event->fresh()->content_fingerprint['v'], 'Verifica com a versão gravada.');

        config(['esocial.fingerprint.keys' => $k2]);       // k1 retirada: recalcula a partir do XML guardado
        $this->assertSame(EventContentIntegrity::IN_SYNC, app(EventContentIntegrity::class)->check($this->event->fresh())['status']);
        $this->assertSame('k2', $this->event->fresh()->content_fingerprint['v']);

        // Formato legado do PR 6 (sem versão, chave da APP_KEY): migrado pelo comando sem alterar o evento.
        $this->event->fresh()->forceFill(['content_fingerprint' => ['employer' => 'abc']])->saveQuietly();
        $before = $this->event->fresh()->only(['event_id', 'xml_sha256', 'status']);
        $this->artisan('sae:esocial-rehash-fingerprints')->expectsOutputToContain('Migradas: 1')->assertExitCode(0);
        $this->assertSame('k2', $this->event->fresh()->content_fingerprint['v']);
        $this->assertSame($before, $this->event->fresh()->only(['event_id', 'xml_sha256', 'status']));
        $this->assertSame(EventContentIntegrity::IN_SYNC, app(EventContentIntegrity::class)->check($this->event->fresh())['status']);
        $this->assertTrue(ActivityLog::where('action', 'esocial_event.fingerprint_rehashed')->exists());
        $this->assertSame('k2', app(FingerprintKeyring::class)->currentVersion());
    }

    // ------------------------------------------------------------ substituição: rollback e recuperação

    public function test_replace_failure_keeps_previous_event_and_leaves_no_orphan_file(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $files = Storage::disk('esocial_events')->allFiles();
        // Falha DENTRO da transação, depois do INSERT do novo evento (o arquivo novo já está no disco).
        EsocialEvent::created(function () {
            throw new \RuntimeException('falha simulada ao gravar o novo evento');
        });
        try {
            app(S2220EventPreparer::class)->replace($this->event->fresh(), $this->a['user']->id);
            $this->fail('Deveria falhar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('falha simulada ao gravar o novo evento', $e->getMessage());
        }
        EsocialEvent::flushEventListeners();
        EsocialEvent::boot();

        $old = $this->event->fresh();
        $this->assertSame([EsocialEvent::PREPARED, null], [$old->status, $old->superseded_by_event_id]);
        $this->assertNotNull($old->dedupe_key);
        $this->assertSame(1, EsocialEvent::count());
        $this->assertSame($files, Storage::disk('esocial_events')->allFiles(), 'Arquivo novo descartado.');
        $this->assertFalse(ActivityLog::where('action', 'esocial_event.preparation_replaced')->exists());
    }

    public function test_replace_is_not_repeated_and_sweeper_only_removes_unreferenced_files(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $old = $this->event->fresh();
        app(S2220EventPreparer::class)->replace($old, $this->a['user']->id);
        try {
            app(S2220EventPreparer::class)->replace($old->fresh(), $this->a['user']->id); // concorrente que chegou depois
            $this->fail('Segunda substituição deveria ser recusada.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('not_replaceable', $e->errorCode);
        }

        $disk = Storage::disk('esocial_events');
        $disk->put('accounts/'.$this->a['company']->id.'/orfao.xml.enc', 'x');
        $this->travel(2)->hours();
        $this->artisan('sae:esocial-sweep-orphans', ['--dry-run' => true])->expectsOutputToContain('encontrados: 1')->assertExitCode(0);
        $this->artisan('sae:esocial-sweep-orphans')->expectsOutputToContain('removidos: 1')->assertExitCode(0);
        $this->assertFalse($disk->exists('accounts/'.$this->a['company']->id.'/orfao.xml.enc'));
        foreach (EsocialEvent::all() as $e) {
            $this->assertTrue($disk->exists($e->xml_path), 'Arquivos referenciados (inclusive o substituído) preservados.');
        }
    }

    public function test_external_transaction_rollback_discards_the_new_file(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $files = Storage::disk('esocial_events')->allFiles();
        try {
            DB::transaction(function () {
                app(S2220EventPreparer::class)->replace($this->event->fresh(), $this->a['user']->id);
                throw new \LogicException('rollback externo');
            });
        } catch (\LogicException) {
        }
        $this->assertSame(EsocialEvent::PREPARED, $this->event->fresh()->status);
        $this->assertSame(1, EsocialEvent::count());
        $this->travel(2)->hours();
        $this->artisan('sae:esocial-sweep-orphans')->assertExitCode(0); // rede de segurança caso o callback não se aplique
        $this->assertSame($files, Storage::disk('esocial_events')->allFiles());
    }
}
