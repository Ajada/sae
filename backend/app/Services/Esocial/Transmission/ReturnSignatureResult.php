<?php

namespace App\Services\Esocial\Transmission;

/**
 * Resultado da conferência de um RetornoEvento assinado (PR 8). Duas dimensões SEPARADAS:
 *  - integrity: o XML não foi alterado depois de assinado (valid | missing | invalid | unsupported_algorithm | unsupported_transforms | unsafe_structure);
 *  - trust: quem assinou é o signatário oficial esperado, com cadeia até uma âncora configurada
 *    (trusted | no_trust_material | untrusted_chain | signer_not_end_entity | signer_key_usage | signer_expired |
 *     signer_identity_mismatch | not_evaluated).
 * Só "valid" + "trusted" permite tratar um aceite como oficial.
 */
final readonly class ReturnSignatureResult
{
    public function __construct(
        public string $integrity,
        public string $trust = 'not_evaluated',
        public ?string $signerSubject = null,
        public ?string $signerDocument = null,
    ) {
    }

    public function isOfficial(): bool
    {
        return $this->integrity === 'valid' && $this->trust === 'trusted';
    }
}
