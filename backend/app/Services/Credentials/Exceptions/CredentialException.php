<?php

namespace App\Services\Credentials\Exceptions;

use RuntimeException;

/**
 * Erro de negócio relacionado a credenciais, com código estável para o frontend.
 * A mensagem NUNCA contém senha, conteúdo do certificado ou chaves.
 */
class CredentialException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function toArray(): array
    {
        return ['message' => $this->getMessage(), 'code' => $this->errorCode];
    }
}
