<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Certificados A1 FICTÍCIOS, autoassinados e gerados em tempo de execução.
 * Nenhum certificado real é usado. Usa um openssl.cnf mínimo temporário para funcionar
 * em qualquer instalação do PHP (inclusive Windows sem OPENSSL_CONF).
 */
trait FakeCertificates
{
    protected const FAKE_PASSWORD = 'senha-ficticia-123';

    private static ?string $opensslConfig = null;
    private static array $keyCache = [];

    /** Configura chave mestra de TESTE (aleatória, por execução) e disco falso. */
    protected function setUpCertificateEnvironment(): void
    {
        config([
            'certificates.kek' => 'base64:'.base64_encode(random_bytes(32)),
            'certificates.kek_id' => 'v1',
            'certificates.previous_keks' => '',
        ]);
        Storage::fake('certificates');
    }

    private static function opensslOptions(): array
    {
        if (self::$opensslConfig === null) {
            self::$opensslConfig = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sae-test-openssl-'.getmypid().'.cnf';
            file_put_contents(self::$opensslConfig, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
        }

        return ['config' => self::$opensslConfig, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
    }

    private static function key(string $slot)
    {
        return self::$keyCache[$slot] ??= openssl_pkey_new(self::opensslOptions()) ?: throw new RuntimeException('openssl_pkey_new falhou: '.openssl_error_string());
    }

    /**
     * Gera bytes PKCS#12.
     * @param string $commonName ICP-Brasil: "NOME:CNPJ/CPF"
     * @param int $days validade em dias a partir de agora (negativo = vencido)
     */
    protected function makePkcs12(string $commonName = 'EMPRESA FICTICIA LTDA:11222333000181', int $days = 365,
        string $password = self::FAKE_PASSWORD, string $keySlot = 'a', string $issuerOrg = 'AC Ficticia de Testes'): string
    {
        $options = self::opensslOptions();
        $key = self::key($keySlot);
        $csr = openssl_csr_new(['commonName' => $commonName, 'organizationName' => $issuerOrg], $key, $options);
        $cert = openssl_csr_sign($csr, null, $key, $days, $options, random_int(1, PHP_INT_MAX));
        if (! openssl_pkcs12_export($cert, $out, $key, $password)) {
            throw new RuntimeException('openssl_pkcs12_export falhou');
        }

        return $out;
    }

    protected function uploadFile(string $bytes, string $name = 'certificado-ficticio.pfx'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    protected function uploadCertificate(array $overrides = [], ?string $bytes = null)
    {
        return $this->post('/api/v1/certificates', array_merge([
            'label' => 'Certificado de teste',
            'certificate_file' => $this->uploadFile($bytes ?? $this->makePkcs12()),
            'certificate_password' => self::FAKE_PASSWORD,
        ], $overrides), ['Accept' => 'application/json']);
    }
}
