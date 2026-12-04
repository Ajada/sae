<?php

namespace App\Services\Credentials;

use DateTimeImmutable;

/** Metadados públicos extraídos de um PKCS#12 válido (sem chave privada). */
final readonly class CertificateInfo
{
    public function __construct(
        public string $holderType,          // cnpj | cpf
        public string $holderDocument,
        public string $holderName,
        public string $subjectCn,
        public ?string $issuerCn,
        public ?string $issuerOrganization,
        public bool $icpBrasilHint,
        public string $serialNumber,
        public string $thumbprintSha256,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validUntil,
    ) {
    }
}
