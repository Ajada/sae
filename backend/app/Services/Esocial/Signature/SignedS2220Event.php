<?php

namespace App\Services\Esocial\Signature;

/**
 * Evento S-2220 assinado e verificado localmente. Uso INTERNO (base para a transmissão futura):
 * o XML contém dados pessoais e clínicos e não deve ser exposto em respostas públicas.
 */
final readonly class SignedS2220Event
{
    public function __construct(
        public string $eventId,
        public string $xml,
        public string $certificateUuid,
        public string $authorizationUuid,
        public string $usageType,
        public string $localCheck,
        public SignatureVerificationResult $verification,
    ) {
    }
}
