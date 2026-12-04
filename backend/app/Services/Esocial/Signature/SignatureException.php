<?php

namespace App\Services\Esocial\Signature;

use RuntimeException;

/** Falha ao assinar/verificar. A mensagem nunca contém material criptográfico nem o XML. */
class SignatureException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
