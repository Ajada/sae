<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\ActivityLog;
use App\Models\EsocialEvent;
use App\Services\Esocial\Transmission\EventContentIntegrity;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use App\Services\Esocial\Xml\XsdValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 6 — divergência entre o evento preparado e os dados atuais; substituição auditada; envio bloqueado. */
class S2220PreparedContentIntegrityTest extends TestCase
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

    private function integrity(): EventContentIntegrity { return app(EventContentIntegrity::class); }

    private function url(string $suffix = ''): string { return $this->eventsUrl($this->a).$suffix; }

    public function test_fingerprint_is_stored_without_readable_data_and_in_sync_after_preparation(): void
    {
        $fp = $this->event->content_fingerprint;
        $this->assertSame(array_keys(EventContentIntegrity::SECTION_LABELS), array_keys($fp['sections']));
        $this->assertSame(app(\App\Services\Esocial\Transmission\FingerprintKeyring::class)->currentVersion(), $fp['v']);
        $raw = (string) DB::table('esocial_events')->where('id', $this->event->id)->value('content_fingerprint');
        foreach (['52998224725', '000123', 'Medico Ficticio'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw);
        }
        $this->assertSame(EventContentIntegrity::IN_SYNC, $this->integrity()->check($this->event)['status']);
        $this->getJson($this->url())->assertJsonPath('events.0.integrity.status', 'in_sync');
    }

    public function test_changes_in_physician_procedures_or_link_are_detected_by_section(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $check = $this->integrity()->check($this->event->fresh());
        $this->assertSame([EventContentIntegrity::DIVERGED, ['physician']], [$check['status'], $check['sections']]);

        DB::table('employment_links')->where('id', $this->a['aso']->employment_link_id)->update(['registration' => 'MAT-NOVA-9']);
        $this->assertContains('employment', $this->integrity()->check($this->event->fresh())['sections']);

        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => null]);
        $this->assertSame(EventContentIntegrity::CURRENT_INCOMPLETE, $this->integrity()->check($this->event->fresh())['status']);
    }

    public function test_stale_event_is_never_sent_nor_simulated_as_sendable(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        config(['esocial.transmission.enabled' => true]);
        $transport = new SimulatedTransport(app(XsdValidator::class), 'received');
        try {
            app(S2220TransmissionService::class)->transmit($this->event->fresh(), $this->operator(), $transport);
            $this->fail('XML desatualizado não pode ser enviado.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('stale_content', $e->errorCode);
        }
        $this->assertSame([0, EsocialEvent::PREPARED], [$transport->calls, $this->event->fresh()->status]);

        $this->postJson($this->url('/'.$this->event->uuid.'/simulate'), ['scenario' => 'received'])->assertOk()
            ->assertJsonPath('attempt.outcome', 'stale_content')->assertJsonPath('events.0.status', 'prepared');
    }

    public function test_explicit_replacement_preserves_history_and_prepares_new_event(): void
    {
        $old = $this->event;
        $this->postJson($this->url('/'.$old->uuid.'/replace'), ['confirm' => true])->assertStatus(409)->assertJsonPath('code', 'no_divergence');
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        $this->postJson($this->url('/'.$old->uuid.'/replace'), [])->assertStatus(422); // confirmação obrigatória

        $this->postJson($this->url('/'.$old->uuid.'/replace'), ['confirm' => true])->assertCreated()
            ->assertJsonPath('events.0.status', 'prepared')->assertJsonPath('events.0.integrity.status', 'in_sync')
            ->assertJsonPath('events.1.status', 'superseded')->assertJsonPath('events.1.event_id', $old->event_id);

        $kept = $old->fresh();
        $new = EsocialEvent::where('status', EsocialEvent::PREPARED)->firstOrFail();
        $this->assertSame([EsocialEvent::SUPERSEDED, $new->id, $old->xml_sha256], [$kept->status, $kept->superseded_by_event_id, $kept->xml_sha256]);
        $this->assertNotSame($old->event_id, $new->event_id);
        $this->assertTrue(Storage::disk('esocial_events')->exists($kept->xml_path), 'XML anterior preservado (cifrado).');
        $log = ActivityLog::where('action', 'esocial_event.preparation_replaced')->firstOrFail();
        $this->assertStringContainsString('physician', json_encode($log->new_values));
        $this->assertStringNotContainsString('000999', ActivityLog::all()->toJson());

        $this->postJson($this->url('/'.$kept->uuid.'/simulate'), ['scenario' => 'received'])->assertStatus(409);
    }

    public function test_received_or_unknown_events_are_never_replaced(): void
    {
        config(['esocial.transmission.enabled' => true]);
        app(S2220TransmissionService::class)->transmit($this->event, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);

        $this->postJson($this->url('/'.$this->event->uuid.'/replace'), ['confirm' => true])->assertStatus(409)->assertJsonPath('code', 'not_replaceable');
        $this->getJson($this->url())->assertJsonPath('events.0.integrity.status', 'diverged'); // exibido; retificação futura
        $this->assertSame(1, EsocialEvent::count());
    }

    public function test_replacement_requires_prepare_permission(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => '000999']);
        config(['esocial.permissions.prepare' => ['admin']]);
        DB::table('company_user')->where('user_id', $this->a['user']->id)->update(['role' => 'member', 'is_owner' => false]);
        $this->postJson($this->url('/'.$this->event->uuid.'/replace'), ['confirm' => true])->assertForbidden();
        $this->postJson($this->url('/prepare'))->assertForbidden();
        $this->getJson($this->url())->assertOk()->assertJsonPath('permissions.prepare', false);
    }
}
