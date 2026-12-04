<?php

namespace Tests\Feature\Tenancy;

use App\Models\DigitalCertificate;
use App\Models\TransmissionAuthorization;
use App\Services\Credentials\TransmissionCredentialResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\FakeCertificates;
use Tests\TestCase;

/** Isolamento entre contas para certificados e autorizações. Não existe certificado global. */
class CredentialTenantIsolationTest extends TestCase
{
    use BuildsTenantFixtures;
    use FakeCertificates;
    use RefreshDatabase;

    private array $a;
    private array $b;
    private DigitalCertificate $certB;
    private TransmissionAuthorization $authB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCertificateEnvironment();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->b = $this->makeTenant('B', '45723174000110', '11144477735');

        // Conta B cadastra seu certificado e sua autorização.
        Sanctum::actingAs($this->b['user']);
        $uuid = $this->uploadCertificate(['label' => 'Certificado da conta B'],
            $this->makePkcs12('EMPRESA B FICTICIA:45723174000110', keySlot: 'b'))->assertCreated()->json('certificate.uuid');
        $this->certB = DigitalCertificate::where('uuid', $uuid)->firstOrFail();
        $authUuid = $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->b['managed']->uuid,
            'certificate_uuid' => $uuid, 'usage_type' => 'own'])->assertCreated()->json('authorization.uuid');
        $this->authB = TransmissionAuthorization::where('uuid', $authUuid)->firstOrFail();

        Sanctum::actingAs($this->a['user']);
    }

    public function test_listings_only_show_own_account_records(): void
    {
        $this->getJson('/api/v1/certificates')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/transmission-authorizations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/transmission-credentials/overview')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.managed_company.uuid', $this->a['managed']->uuid);
    }

    public function test_certificate_of_other_account_cannot_be_read_replaced_or_revoked(): void
    {
        $uuid = $this->certB->uuid;

        $this->getJson("/api/v1/certificates/$uuid")->assertNotFound();
        $this->postJson("/api/v1/certificates/$uuid/revoke", ['reason' => 'tentativa indevida'])->assertNotFound();
        $this->post("/api/v1/certificates/$uuid/replace", ['label' => 'x',
            'certificate_file' => $this->uploadFile($this->makePkcs12('EMPRESA B FICTICIA:45723174000110')),
            'certificate_password' => self::FAKE_PASSWORD], ['Accept' => 'application/json'])->assertNotFound();

        $this->certB->refresh();
        $this->assertSame('active', $this->certB->status);
        $this->assertTrue($this->certB->hasKeyMaterial());
    }

    public function test_credential_of_other_account_cannot_be_used_in_authorizations(): void
    {
        // Certificado da conta B para empresa da conta A.
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->a['managed']->uuid,
            'certificate_uuid' => $this->certB->uuid, 'usage_type' => 'representation', 'authorization_kind' => 'outro',
            'authorization_reference' => 'TENTATIVA'])->assertNotFound();

        // Empresa da conta B com certificado próprio da conta A.
        $uuidA = $this->uploadCertificate()->assertCreated()->json('certificate.uuid');
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->b['managed']->uuid,
            'certificate_uuid' => $uuidA, 'usage_type' => 'representation', 'authorization_kind' => 'outro',
            'authorization_reference' => 'TENTATIVA'])->assertNotFound();

        $this->assertSame(1, TransmissionAuthorization::count());
        $this->assertFalse(app(TransmissionCredentialResolver::class)->resolve($this->a['managed'])['usable']);
    }

    public function test_authorization_of_other_account_cannot_be_validated_or_revoked(): void
    {
        $uuid = $this->authB->uuid;

        $this->postJson("/api/v1/transmission-authorizations/$uuid/validate", ['validation_method' => 'Tentativa indevida de validação'])->assertNotFound();
        $this->postJson("/api/v1/transmission-authorizations/$uuid/revoke", ['reason' => 'tentativa indevida'])->assertNotFound();

        $this->assertSame('active', $this->authB->fresh()->status);
    }

    public function test_company_header_of_other_account_is_forbidden_and_guests_are_rejected(): void
    {
        $this->withHeader('X-Company-Id', (string) $this->b['company']->id)->getJson('/api/v1/certificates')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/certificates')->assertUnauthorized();
        $this->getJson('/api/v1/transmission-credentials/overview')->assertUnauthorized();
    }
}
