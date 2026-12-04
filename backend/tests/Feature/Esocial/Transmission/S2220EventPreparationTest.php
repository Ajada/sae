<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\ActivityLog;
use App\Models\EsocialEvent;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use App\Services\Esocial\Transmission\SignedEventStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 5 — preparação e persistência segura do evento (dados e certificados FICTÍCIOS). */
class S2220EventPreparationTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
    }

    private function assertNoSensitive(string $text): void
    {
        foreach (['52998224725', '<evtMonit', '<eSocial xmlns', 'Medico Ficticio', '<SignatureValue>', 'PRIVATE KEY', self::FAKE_PASSWORD] as $needle) {
            $this->assertStringNotContainsString($needle, $text, "Não pode conter: $needle");
        }
    }

    public function test_prepared_event_is_signed_encrypted_at_rest_and_never_returned(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $before = DB::table('asos')->where('id', $this->a['aso']->id)->first();

        $response = $this->postJson($this->eventsUrl($this->a).'/prepare')->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('events.0.status', 'prepared')
            ->assertJsonPath('events.0.environment', 2)
            ->assertJsonPath('events.0.official_validation', 'not_performed')
            ->assertJsonPath('transmission.real_transmission_available', false)
            ->assertJsonPath('transmission.production_blocked', true);
        $this->assertNoSensitive($response->getContent());

        $event = EsocialEvent::firstOrFail();
        $stored = Storage::disk('esocial_events')->get($event->xml_path);
        $this->assertNoSensitive($stored); // cifrado: nem CPF nem XML legível em disco

        $xml = app(SignedEventStorage::class)->read($event);
        $this->assertSame($event->xml_sha256, hash('sha256', $xml));
        $this->assertStringContainsString('Id="'.$event->event_id.'"', $xml);
        $check = app(EventSignatureVerifier::class)->verify($xml, config('esocial.xsd_path').'/evtMonit.xsd', $event->event_id,
            $event->certificate->thumbprint_sha256);
        $this->assertTrue($check->valid, 'XML assinado preservado e íntegro.');

        $this->assertEquals($before, DB::table('asos')->where('id', $this->a['aso']->id)->first(), 'esocial_submitted e demais campos inalterados.');
        $this->assertNoSensitive(ActivityLog::all()->toJson());
        $this->assertSame(['11222333', '11222333000181'], [$event->employer_nr_insc, $event->transmitter_nr_insc]);
    }

    public function test_preparation_is_idempotent_and_event_id_is_unique(): void
    {
        $this->authorizeOwnCertificate($this->a);

        $first = $this->preparedEvent($this->a);
        $this->postJson($this->eventsUrl($this->a).'/prepare')->assertOk()->assertJsonPath('created', false);
        $second = $this->preparedEvent($this->a);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->event_id, $second->event_id, 'Mesmo Id: nada é reassinado.');
        $this->assertSame(1, EsocialEvent::count());
        $this->assertCount(1, Storage::disk('esocial_events')->allFiles());

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        EsocialEvent::create(array_merge($first->getAttributes(), ['id' => null, 'uuid' => null, 'dedupe_key' => 'outro']));
    }

    public function test_tampered_or_missing_stored_xml_is_detected(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $event = $this->preparedEvent($this->a);
        $disk = Storage::disk('esocial_events');
        $disk->put($event->xml_path, $disk->get($event->xml_path).'x');

        $this->expectException(\RuntimeException::class);
        app(SignedEventStorage::class)->read($event);
    }

    public function test_missing_authorization_or_revoked_certificate_prevents_preparation(): void
    {
        $this->postJson($this->eventsUrl($this->a).'/prepare')->assertStatus(422)
            ->assertJsonPath('code', 'credential_unavailable')->assertJsonPath('details.reasons', ['no_authorization']);

        $uuid = $this->authorizeOwnCertificate($this->a);
        $this->postJson("/api/v1/certificates/$uuid/revoke", ['reason' => 'Teste'])->assertOk();
        $this->postJson($this->eventsUrl($this->a).'/prepare')->assertStatus(422)->assertJsonFragment(['certificate_revoked']);

        $this->assertSame(0, EsocialEvent::count());
        $this->assertSame([], Storage::disk('esocial_events')->allFiles());
    }

    public function test_incomplete_data_prevents_preparation(): void
    {
        $this->authorizeOwnCertificate($this->a);
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_crm' => null]);

        $this->postJson($this->eventsUrl($this->a).'/prepare')->assertStatus(422)->assertJsonPath('code', 'data_incomplete');
        $this->assertSame(0, EsocialEvent::count());
    }

    public function test_local_signature_check_command_requires_confirmation_and_prints_no_sensitive_data(): void
    {
        $this->authorizeOwnCertificate($this->a);

        $this->artisan('sae:s2220-signature-check', ['aso' => $this->a['aso']->uuid])->assertExitCode(2);
        $this->artisan('sae:s2220-signature-check', ['aso' => $this->a['aso']->uuid, '--confirm' => true])
            ->expectsOutput('Status: signature_verified_locally')
            ->expectsOutput('Validação oficial: não realizada. Cadeia ICP-Brasil: não verificada. Nada foi transmitido.')
            ->doesntExpectOutputToContain('52998224725')
            ->doesntExpectOutputToContain('<evtMonit')
            ->assertExitCode(0);
        $this->assertSame(0, EsocialEvent::count(), 'A conferência não prepara nem grava evento.');
    }

    public function test_tenant_isolation_for_events(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $event = $this->preparedEvent($this->a);
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($b['user']);

        $this->getJson($this->eventsUrl($this->a))->assertNotFound();
        $this->postJson($this->eventsUrl($this->a).'/prepare')->assertNotFound();
        $this->postJson($this->eventsUrl($this->a).'/'.$event->uuid.'/simulate', ['scenario' => 'received'])->assertNotFound();
        // Evento da conta A pela rota de um ASO da conta B.
        $this->postJson($this->eventsUrl($b).'/'.$event->uuid.'/simulate', ['scenario' => 'received'])->assertNotFound();

        $this->assertSame(0, $event->attempts()->count());
    }
}
