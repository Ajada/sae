<?php

namespace Tests\Feature\Credentials;

use App\Models\ActivityLog;
use App\Models\DigitalCertificate;
use App\Models\TransmissionAuthorization;
use App\Services\Credentials\DigitalCertificateVault;
use App\Services\Credentials\Exceptions\CredentialException;
use App\Services\Credentials\TransmissionCredentialResolver;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\FakeCertificates;
use Tests\TestCase;

/**
 * PR 3.1 — consistência entre banco e armazenamento em falhas (certificados fictícios).
 * Garante: rollback nunca deixa certificado ativo sem material; revogação bloqueia na hora;
 * limpeza de arquivos é repetível; logs não expõem segredos; histórico é preservado.
 */
class CertificateFailureRecoveryTest extends TestCase
{
    use BuildsTenantFixtures;
    use FakeCertificates;
    use RefreshDatabase;

    private array $a;
    private array $logged = [];
    private FilesystemAdapter $realDisk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCertificateEnvironment();
        $this->realDisk = Storage::disk('certificates');
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        Sanctum::actingAs($this->a['user']);
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->level.' '.$e->message.' '.json_encode($e->context));
    }

    /** Substitui o disco por um que falha nas operações indicadas ('put', 'delete'). */
    private function failDisk(array $operations): void
    {
        $real = $this->realDisk;
        Storage::set('certificates', new class($real->getDriver(), $real->getAdapter(), $real->getConfig(), $operations) extends FilesystemAdapter {
            public function __construct($driver, $adapter, $config, private array $operations)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function put($path, $contents, $options = [])
            {
                if (in_array('put', $this->operations, true)) {
                    throw new RuntimeException('falha simulada de gravação');
                }
                if (in_array('put-false', $this->operations, true)) {
                    return false; // adaptador que sinaliza falha sem exceção
                }
                if (in_array('put-partial', $this->operations, true)) {
                    parent::put($path, substr((string) $contents, 0, 10), $options);

                    return true; // grava conteúdo incompleto e ainda informa sucesso
                }

                return parent::put($path, $contents, $options);
            }

            public function delete($paths)
            {
                if (in_array('delete', $this->operations, true)) {
                    throw new RuntimeException('falha simulada de exclusão');
                }
                if (in_array('delete-false', $this->operations, true)) {
                    return false; // não apaga e sinaliza falha sem exceção
                }

                return parent::delete($paths);
            }
        });
    }

    private function restoreDisk(): void
    {
        Storage::set('certificates', $this->realDisk);
    }

    /** Simula falha do banco no momento em que um certificado é salvo com o status indicado. */
    private function failDatabaseWhenSaving(string $status): void
    {
        Event::listen('eloquent.saving: '.DigitalCertificate::class, function (DigitalCertificate $c) use ($status) {
            if ($c->status === $status && $c->isDirty('status') || ($status === 'creating' && ! $c->exists)) {
                throw new RuntimeException('falha simulada do banco');
            }
        });
    }

    private function storedCertificate(): DigitalCertificate
    {
        $this->uploadCertificate()->assertCreated();

        return DigitalCertificate::firstOrFail();
    }

    private function replacePayload(): array
    {
        return ['label' => 'Renovado', 'certificate_file' => $this->uploadFile($this->makePkcs12(keySlot: 'b')),
            'certificate_password' => self::FAKE_PASSWORD];
    }

    private function assertNoSecretsLogged(): void
    {
        $all = implode("\n", $this->logged);
        $this->assertStringNotContainsString(self::FAKE_PASSWORD, $all);
        $this->assertStringNotContainsString('PRIVATE KEY', $all);
        $this->assertStringNotContainsString('base64:', $all);
    }

    // ------------------------------------------------------------ cadastro

    public function test_database_failure_on_store_leaves_no_orphan_file(): void
    {
        $this->failDatabaseWhenSaving('creating');

        $this->withoutExceptionHandling();
        try {
            $this->uploadCertificate();
            $this->fail('Deveria propagar a falha do banco.');
        } catch (RuntimeException $e) {
            $this->assertSame('falha simulada do banco', $e->getMessage());
        }

        $this->assertSame(0, DigitalCertificate::count());
        $this->assertSame([], $this->realDisk->allFiles());
    }

    public function test_storage_failure_on_store_creates_no_record(): void
    {
        $this->failDisk(['put']);

        $this->uploadCertificate()->assertStatus(500)->assertJsonPath('code', 'storage_failure');

        $this->assertSame(0, DigitalCertificate::count());
        $this->assertNoSecretsLogged();
    }

    // ------------------------------------------------------------ substituição

    public function test_database_failure_on_replace_keeps_old_certificate_active_and_usable(): void
    {
        $old = $this->storedCertificate();
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->a['managed']->uuid,
            'certificate_uuid' => $old->uuid, 'usage_type' => 'own'])->assertCreated();
        $this->failDatabaseWhenSaving(DigitalCertificate::REPLACED);

        $this->post("/api/v1/certificates/{$old->uuid}/replace", $this->replacePayload(), ['Accept' => 'application/json'])->assertStatus(500);

        $old->refresh();
        $this->assertSame('active', $old->status);
        $this->assertTrue($old->hasKeyMaterial());
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity($old));
        $this->assertSame(1, DigitalCertificate::count(), 'O novo registro foi desfeito pelo rollback.');
        $this->assertSame([$old->storage_path], $this->realDisk->allFiles('accounts/'.$this->a['company']->id), 'O arquivo novo foi descartado.');
        $this->assertSame($old->id, TransmissionAuthorization::firstOrFail()->digital_certificate_id);
        $this->assertTrue(app(TransmissionCredentialResolver::class)->resolve($this->a['managed'])['usable']);
    }

    public function test_storage_failure_after_replace_commit_is_pending_and_purge_completes_it(): void
    {
        $old = $this->storedCertificate();
        $oldPath = $old->storage_path;
        $this->failDisk(['delete']);

        $this->post("/api/v1/certificates/{$old->uuid}/replace", $this->replacePayload(), ['Accept' => 'application/json'])->assertOk();

        $old->refresh();
        $this->assertSame('replaced', $old->status);
        $this->assertFalse($old->hasKeyMaterial(), 'A chave foi anulada na transação, mesmo com o arquivo pendente.');
        $this->assertTrue($this->realDisk->exists($oldPath));

        $this->restoreDisk();
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->assertFalse($this->realDisk->exists($oldPath));
        $this->assertNull($old->fresh()->storage_path);
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity(DigitalCertificate::where('status', 'active')->firstOrFail()));
    }

    // ------------------------------------------------------------ revogação

    public function test_database_failure_on_revoke_keeps_certificate_intact(): void
    {
        $certificate = $this->storedCertificate();
        $this->failDatabaseWhenSaving(DigitalCertificate::REVOKED);

        $this->postJson("/api/v1/certificates/{$certificate->uuid}/revoke", ['reason' => 'Teste de falha'])->assertStatus(500);

        $certificate->refresh();
        $this->assertSame('active', $certificate->status);
        $this->assertTrue($this->realDisk->exists($certificate->storage_path), 'Nenhum arquivo é apagado antes do commit.');
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity($certificate));
    }

    public function test_revocation_blocks_immediately_even_if_file_deletion_fails_and_purge_is_repeatable(): void
    {
        $certificate = $this->storedCertificate();
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $this->a['managed']->uuid,
            'certificate_uuid' => $certificate->uuid, 'usage_type' => 'own'])->assertCreated();
        $path = $certificate->storage_path;
        $this->failDisk(['delete']);

        $this->postJson("/api/v1/certificates/{$certificate->uuid}/revoke", ['reason' => 'Comprometido (teste)'])
            ->assertOk()->assertJsonPath('certificate.status', 'revoked')->assertJsonPath('certificate.has_key_material', false);

        // Bloqueio imediato: status e chave já mudaram, mesmo com o arquivo ainda no disco.
        $this->assertTrue($this->realDisk->exists($path));
        $this->assertFalse(app(TransmissionCredentialResolver::class)->resolve($this->a['managed'])['usable']);
        try {
            app(DigitalCertificateVault::class)->withPkcs12($certificate, fn () => null); // objeto desatualizado
            $this->fail('Certificado revogado não pode ser aberto.');
        } catch (CredentialException $e) {
            $this->assertSame('certificate_unavailable', $e->errorCode);
        }
        $this->assertStringContainsString('certificate.purge_pending', implode("\n", $this->logged));
        $this->assertNoSecretsLogged();

        // Limpeza: falha de novo (pendente), depois conclui; repetir é seguro.
        $this->artisan('sae:certificates-purge')->assertExitCode(1);
        $this->restoreDisk();
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->assertFalse($this->realDisk->exists($path));

        // Histórico preservado.
        $row = DigitalCertificate::firstOrFail();
        $this->assertSame('revoked', $row->status);
        $this->assertSame('11222333000181', $row->holder_document);
        $this->assertSame('Comprometido (teste)', $row->revocation_reason);
        $this->assertSame(['certificate.created', 'transmission_authorization.created', 'certificate.revoked'],
            ActivityLog::orderBy('id')->pluck('action')->all());
    }

    // ------------------------------------------------------------ PR 4: retornos false (sem exceção)

    public function test_put_returning_false_or_partial_write_creates_no_active_certificate(): void
    {
        foreach (['put-false', 'put-partial'] as $mode) {
            $this->failDisk([$mode]);
            $this->uploadCertificate()->assertStatus(500)->assertJsonPath('code', 'storage_failure');
            $this->restoreDisk();

            $this->assertSame(0, DigitalCertificate::count(), "Modo $mode não pode registrar certificado.");
            $this->assertSame([], $this->realDisk->allFiles(), "Modo $mode não pode deixar arquivo.");
        }
        $this->assertNoSecretsLogged();
    }

    public function test_delete_returning_false_keeps_purge_pending_and_recovery_is_idempotent(): void
    {
        $certificate = $this->storedCertificate();
        $path = $certificate->storage_path;
        $this->failDisk(['delete-false']);

        $this->postJson("/api/v1/certificates/{$certificate->uuid}/revoke", ['reason' => 'Teste retorno false'])->assertOk();

        $certificate->refresh();
        $this->assertSame('revoked', $certificate->status);
        $this->assertFalse($certificate->hasKeyMaterial(), 'Bloqueio imediato mesmo com o arquivo pendente.');
        $this->assertSame($path, $certificate->storage_path, 'Caminho mantido = limpeza pendente.');
        $this->assertTrue($this->realDisk->exists($path));
        $this->artisan('sae:certificates-purge')->assertExitCode(1);

        $this->restoreDisk();
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->assertFalse($this->realDisk->exists($path));
        $this->assertNull($certificate->fresh()->storage_path);
        $this->assertNoSecretsLogged();
    }

    public function test_replace_with_delete_returning_false_keeps_new_certificate_usable(): void
    {
        $old = $this->storedCertificate();
        $this->failDisk(['delete-false']);

        $this->post("/api/v1/certificates/{$old->uuid}/replace", $this->replacePayload(), ['Accept' => 'application/json'])->assertOk();

        $this->assertNotNull($old->fresh()->storage_path, 'Arquivo antigo pendente de limpeza.');
        $this->restoreDisk();
        $new = DigitalCertificate::where('status', 'active')->firstOrFail();
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity($new));
        $this->artisan('sae:certificates-purge')->assertExitCode(0);
        $this->assertTrue($this->realDisk->exists($new->storage_path), 'A limpeza nunca remove o arquivo do certificado ativo.');
    }

    public function test_purge_never_deletes_a_path_owned_by_an_active_certificate(): void
    {
        $active = $this->storedCertificate();
        // Registro inconsistente simulado: certificado inativo apontando para o arquivo do ativo.
        DigitalCertificate::create(array_merge($active->only(['company_id', 'label', 'holder_type', 'holder_document', 'holder_name',
            'subject_cn', 'serial_number', 'valid_from', 'valid_until']), ['thumbprint_sha256' => str_repeat('a', 64),
            'status' => DigitalCertificate::REVOKED, 'storage_path' => $active->storage_path]));

        $this->artisan('sae:certificates-purge')->assertExitCode(1);

        $this->assertTrue($this->realDisk->exists($active->storage_path));
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity($active->fresh()));
    }

    public function test_purge_removes_orphans_but_never_active_files(): void
    {
        $active = $this->storedCertificate();
        $this->realDisk->put('accounts/'.$this->a['company']->id.'/orfao.p12.enc', 'conteudo-cifrado-ficticio');

        $this->artisan('sae:certificates-purge', ['--orphans' => true])->assertExitCode(0);

        $this->assertFalse($this->realDisk->exists('accounts/'.$this->a['company']->id.'/orfao.p12.enc'));
        $this->assertTrue($this->realDisk->exists($active->storage_path));
        $this->assertTrue(app(DigitalCertificateVault::class)->verifyIntegrity($active->fresh()));
    }
}
