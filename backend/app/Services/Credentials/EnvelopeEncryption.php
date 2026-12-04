<?php

namespace App\Services\Credentials;

use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;

/**
 * Criptografia em envelope para material de certificados.
 *
 *  DEK (por certificado, aleatória, 256 bits)  --AES-256-GCM-->  arquivo PKCS#12 e senha
 *  KEK (config certificates.kek, fora do banco) --AES-256-GCM-->  DEK ("wrapped_key")
 *
 * - A KEK é separada da APP_KEY: comprometer o banco ou a APP_KEY não basta para abrir certificados.
 * - GCM autentica o conteúdo: qualquer adulteração do arquivo ou da senha cifrada é detectada.
 * - key_id permite rotação: KEKs anteriores (certificates.previous_keks) continuam abrindo DEKs antigas.
 */
final class EnvelopeEncryption
{
    private const CIPHER = 'aes-256-gcm';

    /** @return array{dek: string, wrapped_key: string, key_id: string} */
    public function newDataKey(): array
    {
        $dek = Encrypter::generateKey(self::CIPHER);

        return ['dek' => $dek, 'wrapped_key' => $this->kek()->encryptString(base64_encode($dek)), 'key_id' => $this->currentKeyId()];
    }

    public function unwrap(string $wrappedKey, string $keyId): string
    {
        try {
            $dek = base64_decode($this->kekFor($keyId)->decryptString($wrappedKey), true);
        } catch (DecryptException) {
            throw new CredentialException('integrity_failure', 'Não foi possível abrir a chave do certificado (chave mestra divergente ou dado adulterado).', 500);
        }
        if ($dek === false || strlen($dek) !== 32) {
            throw new CredentialException('integrity_failure', 'Chave do certificado inválida.', 500);
        }

        return $dek;
    }

    public function encrypt(string $dek, string $plain): string
    {
        return (new Encrypter($dek, self::CIPHER))->encryptString($plain);
    }

    public function decrypt(string $dek, string $payload): string
    {
        try {
            return (new Encrypter($dek, self::CIPHER))->decryptString($payload);
        } catch (DecryptException) {
            throw new CredentialException('integrity_failure', 'Conteúdo cifrado do certificado adulterado ou corrompido.', 500);
        }
    }

    /** Garante que a configuração existe antes de aceitar qualquer upload. */
    public function assertConfigured(): void
    {
        $this->kek();
    }

    private function currentKeyId(): string
    {
        $id = (string) config('certificates.kek_id', 'v1');
        if (! preg_match('/^[A-Za-z0-9_-]{1,20}$/', $id)) {
            throw new CredentialException('configuration', 'CERTIFICATES_KEK_ID inválido.', 500);
        }

        return $id;
    }

    private function kek(): Encrypter
    {
        return new Encrypter($this->parseKey((string) config('certificates.kek')), self::CIPHER);
    }

    private function kekFor(string $keyId): Encrypter
    {
        if ($keyId === $this->currentKeyId()) {
            return $this->kek();
        }
        foreach (array_filter(explode(';', (string) config('certificates.previous_keks', ''))) as $entry) {
            [$id, $key] = array_pad(explode('=', trim($entry), 2), 2, '');
            if ($id === $keyId) {
                return new Encrypter($this->parseKey($key), self::CIPHER);
            }
        }
        throw new CredentialException('configuration', 'Chave mestra do certificado não disponível (key_id desconhecido).', 500);
    }

    private function parseKey(string $value): string
    {
        $raw = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : false;
        if ($raw === false || strlen($raw) !== 32) {
            throw new CredentialException('configuration', 'Chave mestra de certificados (CERTIFICATES_KEK) ausente ou inválida. Gere com: php artisan sae:certificates-key', 500);
        }
        $appKey = (string) config('app.key');
        $appRaw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        if (hash_equals((string) $appRaw, $raw)) {
            throw new CredentialException('configuration', 'CERTIFICATES_KEK não pode ser igual à APP_KEY.', 500);
        }

        return $raw;
    }
}
