<?php

namespace App\Services\Esocial\Transmission;

use App\Models\DigitalCertificate;

/** Requisição SOAP já montada (envelope com o lote). O transporte obtém o certificado TLS pelo cofre. */
final readonly class TransportRequest
{
    public function __construct(
        public string $endpoint,
        public string $soapAction,
        public string $envelope,
        public int $environment,
        public DigitalCertificate $certificate,
    ) {
    }
}
