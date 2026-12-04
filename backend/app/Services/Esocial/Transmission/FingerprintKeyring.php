<?php

namespace App\Services\Esocial\Transmission;

use RuntimeException;

/**
 * Chaves VERSIONADAS das impressões de integridade (PR 7). Não usa a APP_KEY: rotacioná-la não afeta nada.
 *
 * - esocial.fingerprint.keys = "k2:<base64>,k1:<base64>": a primeira é a atual; as demais continuam
 *   verificando impressões antigas;
 * - sem configuração: chave derivada (HMAC-SHA256) da KEK atual dos certificados, versão "kek-<kek_id>";
 * - versão ausente do chaveiro (chave retirada, ou formato legado do PR 6 que usava a APP_KEY): a impressão
 *   preparada é RECALCULADA a partir do XML assinado guardado (cifrado e conferido por hash) com a chave atual.
 *   O conteúdo de referência continua sendo o XML assinado, então a rotação nunca gera divergência falsa.
 */
final class FingerprintKeyring
{
    /** @return array<string,string> versão => chave binária (a primeira é a atual) */
    public function keys(): array
    {
        $configured = [];
        foreach (array_filter(array_map('trim', explode(',', (string) config('esocial.fingerprint.keys', '')))) as $entry) {
            [$version, $b64] = array_pad(explode(':', $entry, 2), 2, '');
            $key = base64_decode($b64, true);
            if (! preg_match('/^[a-z0-9-]{1,20}$/', $version) || $key === false || strlen($key) < 32) {
                throw new RuntimeException('esocial.fingerprint.keys inválido (use versão:base64 com 32+ bytes).');
            }
            $configured[$version] = $key;
        }
        if ($configured !== []) {
            return $configured;
        }
        $kek = (string) config('certificates.kek');
        if ($kek === '') {
            throw new RuntimeException('Sem chave para impressões de integridade (configure ESOCIAL_FINGERPRINT_KEYS ou a KEK).');
        }

        return ['kek-'.config('certificates.kek_id', 'v1') => hash_hmac('sha256', 'sae:esocial:content-fingerprint:v2', $kek, true)];
    }

    public function currentVersion(): string
    {
        return (string) array_key_first($this->keys());
    }

    public function key(string $version): ?string
    {
        return $this->keys()[$version] ?? null;
    }
}
