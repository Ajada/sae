<?php

namespace App\Services\Credentials;

use App\Models\DigitalCertificate;
use App\Models\TransmissionAuthorization;
use App\Services\ActivityLogger;
use App\Services\Credentials\Exceptions\CredentialException;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Custódia dos certificados A1 de cada conta assinante.
 *
 * Material: arquivo PKCS#12 CIFRADO (envelope) no disco privado `certificates` + senha cifrada no banco.
 * Nenhum PEM/chave privada é escrito em disco; o uso futuro (assinatura) ocorre via withPkcs12(), em memória.
 *
 * Consistência banco x disco (PR 3.1) — "o banco decide, o disco segue":
 *  1. Arquivos novos são gravados ANTES da transação; se ela falhar, o arquivo novo é descartado (compensação).
 *  2. Revogação/substituição anulam a chave de dados (wrapped_key) e a senha DENTRO da transação: o bloqueio é
 *     imediato e atômico — sem a DEK o arquivo cifrado é inútil (descarte criptográfico).
 *  3. O arquivo antigo só é apagado DEPOIS do commit. Falha nessa etapa não afeta a consistência: fica pendente
 *     (status != active e storage_path preenchido) e é refeita com segurança por `sae:certificates-purge`.
 *  4. Um rollback nunca deixa certificado ativo sem material: nada do certificado ativo é tocado antes do commit.
 *
 * Auditoria e logs registram apenas metadados (nunca senha, conteúdo, caminhos de chave ou DEK).
 */
final class DigitalCertificateVault
{
    public function __construct(
        private readonly EnvelopeEncryption $envelope,
        private readonly Pkcs12Inspector $inspector,
        private readonly ActivityLogger $logger,
    ) {
    }

    public function store(int $companyId, string $label, string $bytes, string $password, ?int $userId): DigitalCertificate
    {
        $this->envelope->assertConfigured();
        $info = $this->validated($bytes, $password);

        $duplicate = DigitalCertificate::where('company_id', $companyId)->where('status', DigitalCertificate::ACTIVE)
            ->where('thumbprint_sha256', $info->thumbprintSha256)->exists();
        if ($duplicate) {
            throw new CredentialException('duplicate', 'Este certificado já está cadastrado e ativo nesta conta.');
        }

        $material = $this->writeEncrypted($companyId, $bytes, $password);
        try {
            $certificate = DB::transaction(fn () => DigitalCertificate::create(
                $this->attributes($companyId, $label, $info, $material, $userId)));
        } catch (Throwable $e) {
            $this->discardFile($material['storage_path'], 'store_failed');
            throw $e;
        }

        $this->logger->log('certificate.created', $certificate, newValues: $this->auditView($certificate), companyId: $companyId, userId: $userId);

        return $certificate;
    }

    /**
     * Substitui por um novo arquivo do MESMO titular (renovação). As autorizações ativas passam para o novo
     * certificado; o anterior fica "replaced" com a chave anulada na mesma transação.
     */
    public function replace(DigitalCertificate $old, string $label, string $bytes, string $password, ?int $userId): DigitalCertificate
    {
        $this->envelope->assertConfigured();
        if ($old->status !== DigitalCertificate::ACTIVE) {
            throw new CredentialException('not_active', 'Somente certificados ativos podem ser substituídos.');
        }
        $info = $this->validated($bytes, $password);
        if ($info->holderDocument !== $old->holder_document) {
            throw new CredentialException('holder_mismatch', 'O novo certificado tem outro titular. Cadastre-o como novo certificado.');
        }
        if ($info->thumbprintSha256 === $old->thumbprint_sha256) {
            throw new CredentialException('duplicate', 'O arquivo enviado é o mesmo certificado já cadastrado.');
        }

        $material = $this->writeEncrypted($old->company_id, $bytes, $password);
        try {
            [$new, $moved] = DB::transaction(function () use ($old, $label, $info, $material, $userId) {
                $locked = DigitalCertificate::whereKey($old->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== DigitalCertificate::ACTIVE) {
                    throw new CredentialException('not_active', 'O certificado foi alterado por outra operação.');
                }
                $new = DigitalCertificate::create($this->attributes($locked->company_id, $label, $info, $material, $userId));
                $moved = TransmissionAuthorization::where('digital_certificate_id', $locked->id)->where('status', 'active')
                    ->update(['digital_certificate_id' => $new->id, 'updated_at' => now()]);
                $locked->forceFill(['status' => DigitalCertificate::REPLACED, 'replaced_by_id' => $new->id, 'replaced_at' => now()]
                    + $this->nullKeyMaterial())->save();

                return [$new, $moved];
            });
        } catch (Throwable $e) {
            // Nada do certificado antigo foi alterado; só o arquivo novo precisa ser descartado.
            $this->discardFile($material['storage_path'], 'replace_failed');
            throw $e;
        }

        $this->logger->log('certificate.replaced', $old, newValues: ['replaced_by' => $new->uuid, 'authorizations_moved' => $moved] + $this->auditView($new),
            companyId: $old->company_id, userId: $userId);
        $this->purgeFile($old->fresh());

        return $new;
    }

    /** Revoga: bloqueio imediato (status + chave anulada na mesma transação). O arquivo é apagado após o commit. */
    public function revoke(DigitalCertificate $certificate, string $reason, ?int $userId): DigitalCertificate
    {
        $reason = mb_substr($reason, 0, 255);
        DB::transaction(function () use ($certificate, $reason, $userId) {
            $locked = DigitalCertificate::whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === DigitalCertificate::REVOKED) {
                throw new CredentialException('already_revoked', 'Certificado já revogado.');
            }
            $locked->forceFill(['status' => DigitalCertificate::REVOKED, 'revoked_at' => now(), 'revoked_by' => $userId,
                'revocation_reason' => $reason] + $this->nullKeyMaterial())->save();
        });
        $this->logger->log('certificate.revoked', $certificate, newValues: ['uuid' => $certificate->uuid, 'reason' => $reason],
            companyId: $certificate->company_id, userId: $userId);

        $fresh = $certificate->fresh();
        $this->purgeFile($fresh);

        return $fresh->fresh();
    }

    /**
     * Abre o certificado SOMENTE em memória e entrega bytes + senha ao callback (uso futuro: assinatura).
     * Relê o registro no banco (evita usar um objeto desatualizado após revogação) e verifica a integridade.
     */
    public function withPkcs12(DigitalCertificate $certificate, Closure $callback): mixed
    {
        $current = DigitalCertificate::whereKey($certificate->id)->first();
        if (! $current || $current->status !== DigitalCertificate::ACTIVE || ! $current->hasKeyMaterial()) {
            throw new CredentialException('certificate_unavailable', 'Certificado indisponível (revogado, substituído ou sem material).');
        }
        $disk = $this->disk();
        if (! $disk->exists($current->storage_path)) {
            throw new CredentialException('integrity_failure', 'Arquivo cifrado do certificado não encontrado.', 500);
        }
        $payload = $disk->get($current->storage_path);
        if (! hash_equals((string) $current->ciphertext_sha256, hash('sha256', (string) $payload))) {
            throw new CredentialException('integrity_failure', 'Arquivo cifrado do certificado foi alterado.', 500);
        }

        $dek = $this->envelope->unwrap($current->wrapped_key, (string) $current->key_id);
        $bytes = base64_decode($this->envelope->decrypt($dek, $payload), true);
        $password = $this->envelope->decrypt($dek, $current->encrypted_password);
        $dek = null;
        if ($bytes === false) {
            throw new CredentialException('integrity_failure', 'Conteúdo do certificado inválido.', 500);
        }

        try {
            return $callback($bytes, $password);
        } finally {
            $bytes = null;
            $password = null;
        }
    }

    /** Confere que o material guardado abre e corresponde ao thumbprint registrado (sem expor nada). */
    public function verifyIntegrity(DigitalCertificate $certificate): bool
    {
        return $this->withPkcs12($certificate, fn (string $bytes, string $password) =>
            $this->inspector->inspect($bytes, $password)->thumbprintSha256 === $certificate->thumbprint_sha256);
    }

    /**
     * Remove arquivos pendentes (certificados substituídos/revogados) e, opcionalmente, arquivos órfãos sem registro.
     * Idempotente: pode ser executado quantas vezes for necessário.
     *
     * @return array{purged: int, pending: int, orphans: int}
     */
    public function purgePending(bool $orphans = false): array
    {
        $purged = 0;
        $pending = 0;
        DigitalCertificate::where('status', '!=', DigitalCertificate::ACTIVE)->whereNotNull('storage_path')
            ->orderBy('id')->each(function (DigitalCertificate $c) use (&$purged, &$pending) {
                $this->purgeFile($c) ? $purged++ : $pending++;
            });

        $orphanCount = 0;
        if ($orphans) {
            $known = DigitalCertificate::whereNotNull('storage_path')->pluck('storage_path')->flip();
            foreach ($this->disk()->allFiles('accounts') as $file) {
                if (str_ends_with($file, '.p12.enc') && ! $known->has($file) && $this->discardFile($file, 'orphan')) {
                    $orphanCount++;
                }
            }
        }

        return ['purged' => $purged, 'pending' => $pending, 'orphans' => $orphanCount];
    }

    /**
     * Apaga o arquivo de um certificado já inativo e limpa o caminho. Retorna false se ficou pendente.
     * Relê o registro e recusa caminhos que pertençam a um certificado ATIVO (nunca apaga material em uso).
     * Considera tanto exceções quanto retorno false do disco; arquivo já inexistente conta como concluído.
     */
    private function purgeFile(DigitalCertificate $certificate): bool
    {
        $current = DigitalCertificate::whereKey($certificate->id)->first();
        if (! $current || $current->status === DigitalCertificate::ACTIVE || $current->storage_path === null) {
            return true;
        }
        if ($this->pathInUseByActive($current->storage_path)) {
            Log::warning('certificate.purge_refused_active_path', ['certificate' => $current->uuid]);

            return false;
        }
        if (! $this->deleteFromDisk($current->storage_path)) {
            Log::warning('certificate.purge_pending', ['certificate' => $current->uuid]);

            return false;
        }
        $current->forceFill(['storage_path' => null])->save();

        return true;
    }

    /** Descarta arquivo de compensação (falha de transação) ou órfão. Nunca lança; nunca apaga arquivo de certificado ativo. */
    private function discardFile(string $path, string $context): bool
    {
        if ($this->pathInUseByActive($path)) {
            return false;
        }
        if ($this->deleteFromDisk($path)) {
            return true;
        }
        Log::warning('certificate.orphan_file', ['context' => $context, 'file' => basename($path)]);

        return false;
    }

    /** true somente se, ao final, o arquivo não existe (exclusão feita ou já ausente). Exceções viram false. */
    private function deleteFromDisk(string $path): bool
    {
        $disk = $this->disk();
        try {
            $result = $disk->delete($path);
        } catch (Throwable $e) {
            Log::warning('certificate.storage_delete_error', ['file' => basename($path), 'error' => class_basename($e)]);
            $result = false;
        }
        if ($result === true) {
            return true;
        }
        try {
            return ! $disk->exists($path); // retorno false com arquivo ausente = já removido (idempotente)
        } catch (Throwable) {
            return false;
        }
    }

    private function pathInUseByActive(string $path): bool
    {
        return DigitalCertificate::where('storage_path', $path)->where('status', DigitalCertificate::ACTIVE)->exists();
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('certificates.disk'));
    }

    private function validated(string $bytes, string $password): CertificateInfo
    {
        $info = $this->inspector->inspect($bytes, $password);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($info->validUntil <= $now) {
            throw new CredentialException('expired', 'Certificado vencido em '.$info->validUntil->format('d/m/Y').'. Não é possível cadastrá-lo.');
        }
        if ($info->validFrom > $now) {
            throw new CredentialException('not_yet_valid', 'Certificado ainda não está válido (início em '.$info->validFrom->format('d/m/Y').').');
        }

        return $info;
    }

    /** Cifra e grava o material (fora de transação). Se a gravação falhar, nada é registrado no banco. */
    private function writeEncrypted(int $companyId, string $bytes, string $password): array
    {
        $key = $this->envelope->newDataKey();
        $payload = $this->envelope->encrypt($key['dek'], base64_encode($bytes));
        $uuid = (string) Str::uuid();
        $path = 'accounts/'.$companyId.'/'.$uuid.'.p12.enc';

        // Falha = exceção OU retorno false OU conteúdo gravado diferente: em qualquer caso nada é registrado no banco.
        $disk = $this->disk();
        try {
            $written = $disk->put($path, $payload, ['visibility' => 'private']);
            $confirmed = $written === true && hash_equals(hash('sha256', $payload), hash('sha256', (string) $disk->get($path)));
        } catch (Throwable $e) {
            Log::warning('certificate.storage_write_failed', ['error' => class_basename($e)]);
            $confirmed = false;
        }
        if (! $confirmed) {
            $this->deleteFromDisk($path); // remove gravação parcial, se houver
            Log::warning('certificate.storage_write_unconfirmed', ['file' => basename($path)]);
            throw new CredentialException('storage_failure', 'Não foi possível armazenar o certificado com segurança. Nada foi cadastrado.', 500);
        }

        return ['uuid' => $uuid, 'storage_path' => $path, 'wrapped_key' => $key['wrapped_key'], 'key_id' => $key['key_id'],
            'encrypted_password' => $this->envelope->encrypt($key['dek'], $password), 'ciphertext_sha256' => hash('sha256', $payload)];
    }

    private function attributes(int $companyId, string $label, CertificateInfo $info, array $material, ?int $userId): array
    {
        return [
            'uuid' => $material['uuid'], 'company_id' => $companyId, 'label' => mb_substr($label, 0, 120), 'certificate_type' => 'A1',
            'holder_type' => $info->holderType, 'holder_document' => $info->holderDocument, 'holder_name' => $info->holderName,
            'subject_cn' => $info->subjectCn, 'issuer_cn' => $info->issuerCn, 'issuer_organization' => $info->issuerOrganization,
            'icp_brasil_hint' => $info->icpBrasilHint, 'serial_number' => $info->serialNumber, 'thumbprint_sha256' => $info->thumbprintSha256,
            'valid_from' => $info->validFrom, 'valid_until' => $info->validUntil,
            'storage_path' => $material['storage_path'], 'wrapped_key' => $material['wrapped_key'], 'key_id' => $material['key_id'],
            'encrypted_password' => $material['encrypted_password'], 'ciphertext_sha256' => $material['ciphertext_sha256'],
            'status' => DigitalCertificate::ACTIVE, 'created_by' => $userId,
        ];
    }

    /** Descarte criptográfico no banco: sem DEK e senha, o arquivo cifrado não pode mais ser aberto. */
    private function nullKeyMaterial(): array
    {
        return ['wrapped_key' => null, 'encrypted_password' => null, 'ciphertext_sha256' => null];
    }

    private function auditView(DigitalCertificate $c): array
    {
        return ['uuid' => $c->uuid, 'label' => $c->label, 'holder_type' => $c->holder_type, 'holder_document' => $c->holder_document,
            'thumbprint_sha256' => $c->thumbprint_sha256, 'valid_until' => $c->valid_until?->toIso8601String()];
    }
}
