<?php

namespace App\Services\Esocial\Signature;

use RuntimeException;

/**
 * Impedimento para assinar um S-2220. `context` contém apenas dados seguros (códigos, contagens, uuids),
 * nunca XML, CPF, senha ou material criptográfico.
 */
class S2220SigningException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
