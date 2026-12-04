<?php

namespace App\Services\Esocial\Transmission;

use RuntimeException;

/** Resposta fora do contrato. Como o lote pode ter sido recebido, o resultado é tratado como DESCONHECIDO. */
final class InvalidResponseException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
