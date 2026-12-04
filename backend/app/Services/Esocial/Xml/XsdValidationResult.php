<?php

namespace App\Services\Esocial\Xml;

final readonly class XsdValidationResult
{
    /**
     * @param list<array{line: int, message: string}> $errors
     * @param bool $signaturePending true quando o único desvio do XSD é a ausência de
     *                               ds:Signature, aceita somente no modo pré-assinatura.
     */
    public function __construct(
        public bool $valid,
        public array $errors,
        public string $schemaFile,
        public bool $signaturePending = false,
    ) {
    }
}
