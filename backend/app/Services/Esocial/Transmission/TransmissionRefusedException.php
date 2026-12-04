<?php

namespace App\Services\Esocial\Transmission;

use RuntimeException;

/** O envio não pode ser iniciado (situação do evento, concorrência). Nada foi enviado. */
final class TransmissionRefusedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
