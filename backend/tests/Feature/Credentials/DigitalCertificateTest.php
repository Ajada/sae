<?php

namespace Tests\Feature\Credentials;

use App\Models\ActivityLog;
use App\Models\DigitalCertificate;
use App\Models\TransmissionAuthorization;
use App\Models\User;
use App\Services\Credentials\DigitalCertificateVault;
use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\FakeCertificates;
use Tests\TestCase;

/** Cadastro, custódia, substituição e revogação de certificados (somente certificados fictícios). */
class DigitalCertificateTest extends TestCase
{
    use BuildsTenantFixtures;
    use FakeCertificates;
    use RefreshDatabase;

    private array $a;
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCertificateEnvironment();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        Sanctum::actingAs($this->a['user']);
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message.' '.json_encode($e->context));
    }

    private function assertNoSecretLeak(string $haystack, ?string $bytes = null): void
    {
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, $haystack);
        $this->assertStringNotContainsString('PRIVATE KEY', $haystack);
        foreach (['storage_path', 'wrapped_key', 'encrypted_password', 'ciphertext_sha256'] as $field) {
            $this->assertStringNotContainsString($field, $haystack);
        }
        if ($bytes !== null) {
            $this->assertStringNotContainsString(base64_encode($bytes), $haystack);
        }
    }

    // ------------------------------------------------------------ cadastro e custódia

    public function test_valid_certificate_is_stored_encrypted_and_only_metadata_is_returned(): void
    {
        $bytes = $this->makePkcs12();
        $response = $this->uploadCertificate([], $bytes)->assertCreated()
            ->assertJsonPath('certificate.holder_type', 'cnpj')
            ->assertJsonPath('certificate.holder_document', '11222333000181')
            ->assertJsonPath('certificate.holder_name', 'EMPRESA FICTICIA LTDA')
            ->assertJsonPath('certificate.effective_status', 'valid')
            ->assertJsonPath('certificate.chain_verified', false);
        $this->assertNoSecretLeak($response->getContent(), $bytes);

        $row = DB::table('digital_certificates')->first();
        $stored = Storage::disk('certificates')->get($row->storage_path);
        $this->assertStringNotContainsString($bytes, $stored, 'O arquivo não pode ficar em claro no disco.');
        $this->assertStringNotContainsString(base64_encode($bytes), $stored);
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, (string) $row->encrypted_password);
        $this->assertSame(hash('sha256', $stored), $row->ciphertext_sha256);
        $this->assertStringStartsWith('accounts/'.$this->a['company']->id.'/', $row->storage_path);
    }

    public function test_vault_opens_material_in_memory_and_verifies_integrity(): void
    {
        $bytes = $this->makePkcs12();
        $this->uploadCertificate([], $bytes)->assertCreated();
        $certificate = DigitalCertificate::firstOrFail();
        $vault = app(DigitalCertificateVault::class);

        $vault->withPkcs12($certificate, function (string $b, string $p) use ($bytes) {
            $this->assertSame($bytes, $b);
            $this->assertSame(self::FAKE_PASSWORD, $p);
        });
        $this->assertTrue($vault->verifyIntegrity($certificate));
    }

    public function test_tampered_ciphertext_is_detected(): void
    {
        $this->uploadCertificate()->assertCreated();
        $certificate = DigitalCertificate::firstOrFail();
        $disk = Storage::disk('certificates');
        $disk->put($certificate->storage_path, $disk->get($certificate->storage_path).'x');

        $this->expectException(CredentialException::class);
        app(DigitalCertificateVault::class)->withPkcs12($certificate, fn () => null);
    }

    public function test_rotated_master_key_still_opens_older_certificates(): void
    {
        $this->uploadCertificate()->assertCreated();
        $oldKek = config('certificates.kek');
        config(['certificates.kek' => 'base64:'.base64_encode(random_bytes(32)), 'certificates.kek_id' => 'v2',
            'certificates.previous_keks' => 'v1='.$oldKek]);

        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity(DigitalCertificate::firstOrFail()));
    }

    // ------------------------------------------------------------ rejeições

    public function test_expired_certificate_is_rejected_and_nothing_is_stored(): void
    {
        $this->uploadCertificate([], $this->makePkcs12(days: -1))->assertStatus(422)->assertJsonPath('code', 'expired');

        $this->assertSame(0, DigitalCertificate::count());
        $this->assertSame([], Storage::disk('certificates')->allFiles());
    }

    public function test_invalid_pkcs12_file_is_rejected(): void
    {
        $this->uploadCertificate([], random_bytes(2048))->assertStatus(422)->assertJsonPath('code', 'invalid_file');
        $this->uploadCertificate(['certificate_file' => $this->uploadFile('nao sou certificado', 'documento.txt')])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_extension');

        $this->assertSame(0, DigitalCertificate::count());
    }

    public function test_wrong_password_is_rejected_without_leaking_it(): void
    {
        $wrong = 'senha-errada-ficticia-987';
        $response = $this->uploadCertificate(['certificate_password' => $wrong])->assertStatus(422)->assertJsonPath('code', 'wrong_password');

        $this->assertStringNotContainsString($wrong, $response->getContent());
        $this->assertStringNotContainsString($wrong, implode("\n", $this->logged));
        $this->assertStringNotContainsString($wrong, ActivityLog::all()->toJson());
        $this->assertSame(0, DigitalCertificate::count());
    }

    public function test_certificate_without_icp_holder_pattern_is_rejected(): void
    {
        $this->uploadCertificate([], $this->makePkcs12('CERTIFICADO SEM DOCUMENTO'))
            ->assertStatus(422)->assertJsonPath('code', 'holder_unidentified');
        $this->uploadCertificate([], $this->makePkcs12('EMPRESA FICTICIA:11222333000180'))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_holder_document');
    }

    public function test_same_active_certificate_cannot_be_registered_twice(): void
    {
        $bytes = $this->makePkcs12();
        $this->uploadCertificate([], $bytes)->assertCreated();
        $this->uploadCertificate([], $bytes)->assertStatus(422)->assertJsonPath('code', 'duplicate');
    }

    public function test_missing_or_reused_master_key_blocks_upload(): void
    {
        config(['certificates.kek' => null]);
        $this->uploadCertificate()->assertStatus(500)->assertJsonPath('code', 'configuration');

        config(['certificates.kek' => config('app.key')]);
        $this->uploadCertificate()->assertStatus(500)->assertJsonPath('code', 'configuration');

        $this->assertSame(0, DigitalCertificate::count());
    }

    // ------------------------------------------------------------ permissões

    public function test_member_without_manager_role_can_list_but_not_manage(): void
    {
        $this->uploadCertificate()->assertCreated();
        $member = User::factory()->create(['current_company_id' => $this->a['company']->id]);
        $member->companies()->attach($this->a['company']->id, ['role' => 'member', 'is_owner' => false]);
        Sanctum::actingAs($member);
        $uuid = DigitalCertificate::firstOrFail()->uuid;

        $this->getJson('/api/v1/certificates')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('can_manage', false);
        $this->uploadCertificate([], $this->makePkcs12(keySlot: 'b'))->assertForbidden();
        $this->postJson("/api/v1/certificates/$uuid/revoke", ['reason' => 'tentativa indevida'])->assertForbidden();
        $this->assertSame('active', DigitalCertificate::firstOrFail()->status);
    }

    // ------------------------------------------------------------ substituição e revogação

    public function test_replacement_keeps_history_moves_authorizations_and_shreds_old_material(): void
    {
        $this->uploadCertificate()->assertCreated();
        $old = DigitalCertificate::firstOrFail();
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->a['managed']->uuid,
            'certificate_uuid' => $old->uuid, 'usage_type' => 'own'])->assertCreated();
        $oldPath = $old->storage_path;

        $this->post("/api/v1/certificates/{$old->uuid}/replace", ['label' => 'Renovado',
            'certificate_file' => $this->uploadFile($this->makePkcs12(keySlot: 'b')), 'certificate_password' => self::FAKE_PASSWORD],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('replaced.status', 'replaced');

        $old->refresh();
        $new = DigitalCertificate::where('status', 'active')->firstOrFail();
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->assertFalse($old->hasKeyMaterial());
        $this->assertFalse(Storage::disk('certificates')->exists($oldPath));
        $this->assertSame($new->id, TransmissionAuthorization::firstOrFail()->digital_certificate_id);
    }

    public function test_replacement_with_other_holder_is_refused(): void
    {
        $this->uploadCertificate()->assertCreated();
        $uuid = DigitalCertificate::firstOrFail()->uuid;

        $this->post("/api/v1/certificates/$uuid/replace", ['label' => 'Outro titular',
            'certificate_file' => $this->uploadFile($this->makePkcs12('OUTRA EMPRESA FICTICIA:11444777000161', keySlot: 'b')),
            'certificate_password' => self::FAKE_PASSWORD], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'holder_mismatch');
        $this->assertSame(1, DigitalCertificate::count());
    }

    public function test_revocation_shreds_material_and_blocks_use(): void
    {
        $this->uploadCertificate()->assertCreated();
        $certificate = DigitalCertificate::firstOrFail();
        $path = $certificate->storage_path;

        $this->postJson("/api/v1/certificates/{$certificate->uuid}/revoke", ['reason' => 'Certificado comprometido (teste)'])
            ->assertOk()->assertJsonPath('certificate.status', 'revoked')->assertJsonPath('certificate.has_key_material', false);

        $certificate->refresh();
        $this->assertNull($certificate->wrapped_key);
        $this->assertNull($certificate->encrypted_password);
        $this->assertFalse(Storage::disk('certificates')->exists($path));
        $this->expectException(CredentialException::class);
        app(DigitalCertificateVault::class)->withPkcs12($certificate, fn () => null);
    }

    // ------------------------------------------------------------ segredos

    public function test_no_secrets_in_listing_audit_or_logs(): void
    {
        $bytes = $this->makePkcs12();
        $this->uploadCertificate([], $bytes)->assertCreated();
        $uuid = DigitalCertificate::firstOrFail()->uuid;
        $this->postJson("/api/v1/certificates/$uuid/revoke", ['reason' => 'Encerramento de teste']);

        $this->assertNoSecretLeak($this->getJson('/api/v1/certificates')->getContent(), $bytes);
        $this->assertNoSecretLeak($this->getJson("/api/v1/certificates/$uuid")->getContent(), $bytes);
        $this->assertNoSecretLeak(ActivityLog::all()->toJson(), $bytes);
        $this->assertNoSecretLeak(implode("\n", $this->logged), $bytes);
        $this->assertSame(['certificate.created', 'certificate.revoked'], ActivityLog::orderBy('id')->pluck('action')->all());
    }
}
