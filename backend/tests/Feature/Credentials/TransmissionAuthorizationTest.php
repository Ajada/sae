<?php

namespace Tests\Feature\Credentials;

use App\Models\DigitalCertificate;
use App\Models\ManagedCompany;
use App\Models\TransmissionAuthorization;
use App\Services\Credentials\Exceptions\CredentialException;
use App\Services\Credentials\TransmissionCredentialResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\FakeCertificates;
use Tests\TestCase;

/** Autorizações (uso próprio x representação) e seleção da credencial para transmissão futura. */
class TransmissionAuthorizationTest extends TestCase
{
    use BuildsTenantFixtures;
    use FakeCertificates;
    use RefreshDatabase;

    private const CONSULTORIA = 'CONSULTORIA FICTICIA SST:11444777000161';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCertificateEnvironment();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        Sanctum::actingAs($this->a['user']);
    }

    private function certificate(string $cn = 'EMPRESA FICTICIA LTDA:11222333000181', string $slot = 'a'): DigitalCertificate
    {
        $uuid = $this->uploadCertificate(['label' => $cn], $this->makePkcs12($cn, keySlot: $slot))->assertCreated()->json('certificate.uuid');

        return DigitalCertificate::where('uuid', $uuid)->firstOrFail();
    }

    private function authorize(DigitalCertificate $cert, array $extra = [], ?ManagedCompany $company = null)
    {
        return $this->postJson('/api/v1/transmission-authorizations', array_merge([
            'managed_company_uuid' => ($company ?? $this->a['managed'])->uuid,
            'certificate_uuid' => $cert->uuid,
            'usage_type' => 'own',
        ], $extra));
    }

    private function resolve(?ManagedCompany $company = null): array
    {
        return app(TransmissionCredentialResolver::class)->resolve(($company ?? $this->a['managed'])->fresh());
    }

    private function reasonCodes(array $result): array
    {
        return array_column($result['reasons'], 'code');
    }

    // ------------------------------------------------------------ uso próprio

    public function test_own_usage_with_employer_certificate_is_validated_by_titularity_and_usable(): void
    {
        $cert = $this->certificate();

        $this->authorize($cert)->assertCreated()
            ->assertJsonPath('authorization.usage_type', 'own')
            ->assertJsonPath('authorization.verification_status', 'validated');

        $result = $this->resolve();
        $this->assertTrue($result['usable']);
        $this->assertSame($cert->id, $result['certificate']->id);
    }

    public function test_own_usage_with_third_party_certificate_is_refused(): void
    {
        $cert = $this->certificate(self::CONSULTORIA);

        $this->authorize($cert)->assertStatus(422)->assertJsonPath('code', 'incompatible_holder');
        $this->assertSame(0, TransmissionAuthorization::count());
    }

    // ------------------------------------------------------------ representação

    public function test_declared_representation_is_not_usable_until_validated(): void
    {
        $cert = $this->certificate(self::CONSULTORIA);

        $uuid = $this->authorize($cert, ['usage_type' => 'representation', 'authorization_kind' => 'procuracao_ecac',
            'authorization_reference' => 'PROC-FICTICIA-0001', 'declared' => true, 'valid_until' => now()->addYear()->format('Y-m-d')])
            ->assertCreated()->assertJsonPath('authorization.verification_status', 'declared')->json('authorization.uuid');

        $this->assertFalse($this->resolve()['usable']);
        $this->assertContains('authorization_not_validated', $this->reasonCodes($this->resolve()));

        $this->postJson("/api/v1/transmission-authorizations/$uuid/validate", ['validation_method' => 'curto'])
            ->assertStatus(422)->assertJsonValidationErrors('validation_method');
        $this->postJson("/api/v1/transmission-authorizations/$uuid/validate",
            ['validation_method' => 'Procuração conferida no e-CAC em 04/12/2026 (teste fictício)'])
            ->assertOk()->assertJsonPath('authorization.verification_status', 'validated');

        $this->assertTrue($this->resolve()['usable']);
    }

    public function test_not_verified_representation_is_distinguished_from_declared(): void
    {
        $cert = $this->certificate(self::CONSULTORIA);

        $this->authorize($cert, ['usage_type' => 'representation', 'authorization_kind' => 'outro', 'authorization_reference' => 'REF-FICT'])
            ->assertCreated()->assertJsonPath('authorization.verification_status', 'not_verified');

        $reason = collect($this->resolve()['reasons'])->firstWhere('code', 'authorization_not_validated');
        $this->assertStringContainsString('não verificada', $reason['message']);
    }

    public function test_representation_requires_kind_and_reference_and_rejects_own_certificate(): void
    {
        $third = $this->certificate(self::CONSULTORIA);
        $this->authorize($third, ['usage_type' => 'representation'])
            ->assertStatus(422)->assertJsonValidationErrors(['authorization_kind', 'authorization_reference']);

        $own = $this->certificate(slot: 'b');
        $this->authorize($own, ['usage_type' => 'representation', 'authorization_kind' => 'outro', 'authorization_reference' => 'X-123'])
            ->assertStatus(422)->assertJsonPath('code', 'incompatible_holder');
    }

    // ------------------------------------------------------------ uso sem autorização correspondente

    public function test_certificate_without_matching_authorization_cannot_be_used(): void
    {
        $cert = $this->certificate();
        $this->assertSame(['no_authorization'], $this->reasonCodes($this->resolve()));

        // Autorização da empresa A não serve para outra empresa da mesma conta.
        $this->authorize($cert)->assertCreated();
        $other = ManagedCompany::create(['company_id' => $this->a['company']->id, 'corporate_name' => 'Outra Ficticia',
            'cnpj' => '11444777000161', 'risk_grade' => 1]);
        $this->assertFalse($this->resolve($other)['usable']);
        $this->assertSame(['no_authorization'], $this->reasonCodes($this->resolve($other)));

        $this->expectException(CredentialException::class);
        app(TransmissionCredentialResolver::class)->requireFor($other);
    }

    public function test_expired_or_revoked_credentials_make_authorization_unusable(): void
    {
        $cert = $this->certificate();
        $uuid = $this->authorize($cert)->assertCreated()->json('authorization.uuid');

        DB::table('digital_certificates')->where('id', $cert->id)->update(['valid_until' => now()->subDay()]);
        $this->assertContains('certificate_expired', $this->reasonCodes($this->resolve()));
        DB::table('digital_certificates')->where('id', $cert->id)->update(['valid_until' => now()->addYear()]);

        DB::table('transmission_authorizations')->where('uuid', $uuid)->update(['valid_until' => now()->subDay()->format('Y-m-d')]);
        $this->assertContains('authorization_expired', $this->reasonCodes($this->resolve()));
        DB::table('transmission_authorizations')->where('uuid', $uuid)->update(['valid_until' => null]);
        $this->assertTrue($this->resolve()['usable']);

        $this->postJson("/api/v1/transmission-authorizations/$uuid/revoke", ['reason' => 'Contrato encerrado (teste)'])->assertOk();
        $this->assertSame(['authorization_revoked'], $this->reasonCodes($this->resolve()));
    }

    public function test_revoked_certificate_blocks_its_authorization(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert)->assertCreated();

        $this->postJson("/api/v1/certificates/{$cert->uuid}/revoke", ['reason' => 'Comprometido (teste)'])->assertOk();

        $this->assertContains('certificate_revoked', $this->reasonCodes($this->resolve()));
        $this->authorize($cert)->assertStatus(422)->assertJsonPath('code', 'certificate_unavailable');
    }

    public function test_employer_document_change_invalidates_authorization(): void
    {
        $this->authorize($this->certificate())->assertCreated();

        DB::table('managed_companies')->where('id', $this->a['managed']->id)->update(['cnpj' => '11444777000161']);

        $this->assertContains('employer_changed', $this->reasonCodes($this->resolve()));
    }

    public function test_overview_reports_each_company_without_secrets(): void
    {
        $this->authorize($this->certificate())->assertCreated();

        $response = $this->getJson('/api/v1/transmission-credentials/overview')->assertOk()
            ->assertJsonPath('data.0.managed_company.uuid', $this->a['managed']->uuid)
            ->assertJsonPath('data.0.usable', true)
            ->assertJsonPath('data.0.local_prerequisites_met', true)
            ->assertJsonPath('data.0.official_validation', 'not_performed')
            ->assertJsonPath('data.0.local_check', 'titularity_checked_locally')
            ->assertJsonPath('data.0.usage_type', 'own');
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, $response->getContent());
        $this->assertStringNotContainsString('wrapped_key', $response->getContent());
    }

    public function test_local_check_labels_distinguish_titularity_declaration_and_manager_check(): void
    {
        $this->authorize($this->certificate())->assertCreated()
            ->assertJsonPath('authorization.local_check', 'titularity_checked_locally')
            ->assertJsonPath('authorization.official_validation', 'not_performed');

        $third = $this->certificate(self::CONSULTORIA);
        $other = ManagedCompany::create(['company_id' => $this->a['company']->id, 'corporate_name' => 'Cliente Ficticio 2',
            'cnpj' => '45723174000110', 'risk_grade' => 1]);
        $rep = ['usage_type' => 'representation', 'authorization_kind' => 'procuracao_ecac', 'authorization_reference' => 'PROC-FICT-9'];

        $uuid = $this->authorize($third, $rep + ['declared' => true], $other)->assertCreated()
            ->assertJsonPath('authorization.local_check', 'proxy_declared')->json('authorization.uuid');
        $this->postJson("/api/v1/transmission-authorizations/$uuid/validate", ['validation_method' => 'Conferida no e-CAC (teste fictício)'])
            ->assertOk()->assertJsonPath('authorization.local_check', 'proxy_checked_by_manager')
            ->assertJsonPath('authorization.official_validation', 'not_performed');
    }

    public function test_duplicate_active_authorization_is_refused(): void
    {
        $cert = $this->certificate();
        $this->authorize($cert)->assertCreated();
        $this->authorize($cert)->assertStatus(422)->assertJsonPath('code', 'duplicate');
    }
}
