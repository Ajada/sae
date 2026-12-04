<?php

namespace App\Services\Credentials;

use App\Services\Credentials\Exceptions\CredentialException;
use App\Services\Esocial\Support\Documents;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Lê e valida um arquivo PKCS#12 (A1) inteiramente em memória.
 * Nenhum PEM é gravado em disco; a chave privada não sai deste método.
 *
 * Titularidade: certificados ICP-Brasil trazem "NOME:DOCUMENTO" no CN (e-CNPJ: 14 dígitos;
 * e-CPF: 11 dígitos). A cadeia ICP-Brasil NÃO é verificada aqui (sem repositório de ACs):
 * `icp_brasil_hint` é apenas um indício pelo nome do emissor.
 */
final class Pkcs12Inspector
{
    public function inspect(string $bytes, string $password): CertificateInfo
    {
        if ($bytes === '' || strlen($bytes) > 1024 * 1024) {
            throw new CredentialException('invalid_file', 'Arquivo de certificado vazio ou grande demais.');
        }

        while (openssl_error_string() !== false) {
            // limpa a fila de erros do OpenSSL antes da leitura
        }

        $store = [];
        if (! @openssl_pkcs12_read($bytes, $store, $password)) {
            $errors = [];
            while (($e = openssl_error_string()) !== false) {
                $errors[] = strtolower($e);
            }
            $joined = implode(' ', $errors);
            if (str_contains($joined, 'mac verify failure') || str_contains($joined, 'mac verify error')) {
                throw new CredentialException('wrong_password', 'Senha do certificado incorreta.');
            }
            if (str_contains($joined, 'unsupported') || str_contains($joined, 'legacy')) {
                throw new CredentialException('unsupported_algorithm', 'Certificado usa algoritmo legado não suportado pelo servidor. Reexporte o A1 com criptografia AES ou solicite suporte.');
            }
            throw new CredentialException('invalid_file', 'Arquivo inválido: não é um certificado PKCS#12 (.pfx/.p12) legível.');
        }

        $certPem = $store['cert'] ?? null;
        $keyPem = $store['pkey'] ?? null;
        unset($store);
        if (! $certPem) {
            throw new CredentialException('invalid_file', 'O arquivo não contém certificado.');
        }
        if (! $keyPem) {
            throw new CredentialException('missing_private_key', 'O arquivo não contém a chave privada (é necessário um certificado A1 completo).');
        }
        $matches = openssl_x509_check_private_key($certPem, $keyPem);
        $keyPem = null; // descarta a chave privada o quanto antes
        if (! $matches) {
            throw new CredentialException('key_mismatch', 'A chave privada não corresponde ao certificado.');
        }

        $parsed = openssl_x509_parse($certPem);
        if (! is_array($parsed)) {
            throw new CredentialException('invalid_file', 'Não foi possível ler os dados do certificado.');
        }

        $cn = $this->first($parsed['subject']['CN'] ?? null) ?? '';
        if (! preg_match('/^(.+):(\d{14}|\d{11})$/u', trim($cn), $m)) {
            throw new CredentialException('holder_unidentified', 'Não foi possível identificar o CNPJ/CPF do titular no certificado (padrão ICP-Brasil "NOME:DOCUMENTO").');
        }
        $document = $m[2];
        $type = strlen($document) === 14 ? 'cnpj' : 'cpf';
        $valid = $type === 'cnpj' ? Documents::isValidCnpj($document) : Documents::isValidCpf($document);
        if (! $valid) {
            throw new CredentialException('invalid_holder_document', 'Documento do titular no certificado é inválido.');
        }

        $issuerOrg = $this->first($parsed['issuer']['O'] ?? null);
        $issuerCn = $this->first($parsed['issuer']['CN'] ?? null);
        $utc = new DateTimeZone('UTC');

        return new CertificateInfo(
            holderType: $type,
            holderDocument: $document,
            holderName: mb_substr(trim($m[1]), 0, 255),
            subjectCn: mb_substr($cn, 0, 255),
            issuerCn: $issuerCn ? mb_substr($issuerCn, 0, 255) : null,
            issuerOrganization: $issuerOrg ? mb_substr($issuerOrg, 0, 255) : null,
            icpBrasilHint: str_contains(mb_strtoupper((string) $issuerOrg), 'ICP-BRASIL'),
            serialNumber: mb_substr((string) ($parsed['serialNumberHex'] ?? $parsed['serialNumber'] ?? ''), 0, 100),
            thumbprintSha256: (string) openssl_x509_fingerprint($certPem, 'sha256'),
            validFrom: (new DateTimeImmutable('@'.$parsed['validFrom_time_t']))->setTimezone($utc),
            validUntil: (new DateTimeImmutable('@'.$parsed['validTo_time_t']))->setTimezone($utc),
        );
    }

    private function first(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = end($value);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
