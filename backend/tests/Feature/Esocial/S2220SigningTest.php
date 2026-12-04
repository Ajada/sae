<?php

namespace Tests\Feature\Esocial;

use App\Models\ActivityLog;
use App\Models\DigitalCertificate;
use App\Models\TransmissionAuthorization;
use App\Services\Esocial\Signature\S2220SigningService;
use App\Services\Esocial\Signature\XmlDsigProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\TestCase;

/** PR 4 — assinatura do S-2220 com credencial autorizada (certificados e dados FICTÍCIOS). Sem transmissão. */
class S2220SigningTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use RefreshDatabase;

    private const CONSULTORIA = 'CONSULTORIA FICTICIA SST:11444777000161';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCertificateEnvironment();
        $this->seedEsocialTables();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->completeS2220($this->a);
        Sanctum::actingAs($this->a['user']);
    }

    private function certificate(string $cn = 'EMPRESA FICTICIA LTDA:11222333000181', string $slot = 'a'): DigitalCertificate
    {
        $uuid = $this->uploadCertificate(['label' => $cn], $this->makePkcs12($cn, keySlot: $slot))->assertCreated()->json('certificate.uuid');

        return DigitalCertificate::where('uuid', $uuid)->firstOrFail();
    }

    private function authorize(DigitalCertificate $cert, array $extra = []): string
    {
        return $this->postJson('/api/v1/transmission-authorizations', array_merge(['managed_company_uuid' => $this->a['managed']->uuid,
            'certificate_uuid' => $cert->uuid, 'usage_type' => 'own'], $extra))->assertCreated()->json('authorization.uuid');
    }

    private function check(?array $owner = null)
    {
        return $this->postJson($this->asoUrlFor($owner ?? $this->a).'/signature-check');
    }

    private function assertNoSensitiveContent(string $json): void
    {
        foreach (['<eSocial xmlns', '<evtMonit', '<X509Certificate>', '<SignatureValue>', 'PRIVATE KEY', self::FAKE_PASSWORD, '52998224725', 'Medico Ficticio'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "Resposta/log não pode conter: $needle");
        }
    }

    // ------------------------------------------------------------ sucesso

    public function test_own_certificate_signs_and_verifies_locally_without_exposing_xml(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert);
        $before = DB::table('asos')->where('id', $this->a['aso']->id)->first();

        $response = $this->check()->assertOk()
            ->assertJsonPath('status', 'signature_verified_locally')
            ->assertJsonPath('official_validation', 'not_performed')
            ->assertJsonPath('transmitted', false)
            ->assertJsonPath('authorization.local_check', 'titularity_checked_locally')
            ->assertJsonPath('certificate.uuid', $cert->uuid)
            ->assertJsonPath('certificate.thumbprint_sha256', $cert->thumbprint_sha256)
            ->assertJsonPath('trust.icp_brasil_chain', 'not_verified')
            ->assertJsonPath('trust.government_acceptance', 'not_verified');

        foreach ($response->json('checks') as $code => $check) {
            $this->assertTrue($check['ok'], "Verificação $code");
        }
        $this->assertNoSensitiveContent($response->getContent());
        $this->assertEquals($before, DB::table('asos')->where('id', $this->a['aso']->id)->first(), 'Situação do ASO inalterada.');
        $log = ActivityLog::where('action', 's2220.signature_checked')->firstOrFail();
        $this->assertNoSensitiveContent(json_encode($log->new_values));
    }

    public function test_internal_signing_returns_signed_xml_for_future_transmission(): void
    {
        $this->authorize($this->certificate());

        $signed = app(S2220SigningService::class)->sign($this->a['aso']->fresh());

        $this->assertTrue($signed->verification->valid);
        $this->assertStringContainsString('Id="'.$signed->eventId.'"', $signed->xml);
        $this->assertStringContainsString('<Signature xmlns="'.XmlDsigProfile::DSIG_NS.'">', $signed->xml);
        $this->assertStringNotContainsString('PRIVATE KEY', $signed->xml);
    }

    public function test_representation_needs_manager_check_and_is_never_presented_as_official(): void
    {
        $cert = $this->certificate(self::CONSULTORIA);
        $auth = $this->authorize($cert, ['usage_type' => 'representation', 'authorization_kind' => 'procuracao_ecac',
            'authorization_reference' => 'PROC-FICT-1', 'declared' => true]);

        $this->check()->assertJsonPath('status', 'xml_valid')->assertJsonPath('code', 'credential_unavailable')
            ->assertJsonPath('details.reasons.0', 'authorization_not_validated');

        $this->postJson("/api/v1/transmission-authorizations/$auth/validate", ['validation_method' => 'Conferida no e-CAC (teste fictício)'])->assertOk();
        $this->check()->assertJsonPath('status', 'signature_verified_locally')
            ->assertJsonPath('authorization.local_check', 'proxy_checked_by_manager')
            ->assertJsonPath('official_validation', 'not_performed');
    }

    // ------------------------------------------------------------ impedimentos de credencial

    public function test_without_authorization_xml_is_valid_but_nothing_is_signed(): void
    {
        $this->certificate();

        $this->check()->assertJsonPath('status', 'xml_valid')->assertJsonPath('details.reasons', ['no_authorization']);
    }

    public function test_revoked_or_expired_certificate_cannot_sign(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert);

        DB::table('digital_certificates')->where('id', $cert->id)->update(['valid_until' => now()->subDay()]);
        $this->check()->assertJsonPath('status', 'xml_valid')->assertJsonFragment(['certificate_expired']);
        DB::table('digital_certificates')->where('id', $cert->id)->update(['valid_until' => now()->addYear()]);

        $this->postJson("/api/v1/certificates/{$cert->uuid}/revoke", ['reason' => 'Teste revogação'])->assertOk();
        $this->check()->assertJsonPath('status', 'xml_valid')->assertJsonFragment(['certificate_revoked']);
    }

    public function test_incompatible_certificate_holder_cannot_sign(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert);
        // Titular do certificado passa a divergir do transmissor autorizado (incompatível).
        DB::table('digital_certificates')->where('id', $cert->id)->update(['holder_document' => '11444777000161']);

        $codes = $this->check()->assertJsonPath('status', 'xml_valid')->json('details.reasons');
        $this->assertContains('transmitter_mismatch', $codes);
        $this->assertContains('incompatible_holder', $codes);
    }

    public function test_certificate_read_failure_is_reported_without_secrets(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert);
        Storage::disk('certificates')->delete($cert->storage_path);

        $response = $this->check()->assertOk()->assertJsonPath('status', 'signature_failed')->assertJsonPath('code', 'certificate_unreadable');
        $this->assertNoSensitiveContent($response->getContent());
    }

    public function test_stored_material_that_differs_from_registered_certificate_is_refused(): void
    {
        $cert = $this->certificate();
        $other = $this->certificate('EMPRESA FICTICIA LTDA:11222333000181', 'b');
        $this->authorize($cert);
        // Material do certificado A trocado pelo do B (mesmo titular, outro certificado).
        $material = (array) DB::table('digital_certificates')->where('id', $other->id)
            ->first(['storage_path', 'wrapped_key', 'key_id', 'encrypted_password', 'ciphertext_sha256']);
        DB::table('digital_certificates')->where('id', $cert->id)->update($material);

        $this->check()->assertJsonPath('status', 'signature_failed')->assertJsonPath('code', 'certificate_mismatch');
    }

    // ------------------------------------------------------------ dados e tenants

    public function test_incomplete_or_blocked_aso_is_not_signed(): void
    {
        $this->authorize($this->certificate());

        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_name' => null]);
        $this->check()->assertJsonPath('status', 'data_incomplete');

        DB::table('asos')->where('id', $this->a['aso']->id)->update(['examining_physician_name' => 'Medico Ficticio', 'esocial_submitted' => true]);
        $this->check()->assertJsonPath('status', 'blocked');
        $this->assertTrue((bool) DB::table('asos')->where('id', $this->a['aso']->id)->value('esocial_submitted'), 'Situação não é alterada.');
    }

    public function test_certificates_of_another_tenant_are_never_used(): void
    {
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        $this->completeS2220($b);
        Sanctum::actingAs($b['user']);
        $certB = $this->certificate('EMPRESA B FICTICIA:45723174000110', 'b');
        Sanctum::actingAs($this->a['user']);

        // Rota com ASO de outra conta.
        $this->check($b)->assertNotFound();

        // Autorização inconsistente gravada direto no banco: empresa da conta A com certificado da conta B.
        TransmissionAuthorization::create(['company_id' => $this->a['company']->id, 'managed_company_id' => $this->a['managed']->id,
            'digital_certificate_id' => $certB->id, 'usage_type' => 'representation', 'employer_document' => '11222333000181',
            'transmitter_document' => '45723174000110', 'authorization_kind' => 'outro', 'authorization_reference' => 'X',
            'verification_status' => 'validated', 'status' => 'active']);

        $this->check()->assertJsonPath('status', 'xml_valid')->assertJsonFragment(['certificate_unavailable']);
    }

    public function test_endpoint_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->check()->assertUnauthorized();
    }
}
