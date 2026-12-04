<?php

namespace App\Services\Esocial\Transmission;

use RuntimeException;

/**
 * Falha de transporte, com a classificação que decide o que pode ser feito depois:
 *  - connection_failed: nada chegou ao servidor (DNS, recusa, handshake TLS) => pode tentar de novo;
 *  - timeout_unknown: pode ter chegado => resultado desconhecido, SEM reenvio automático;
 *  - blocked: a política impediu o envio (nada saiu).
 */
final class TransportException extends RuntimeException
{
    public const CONNECTION_FAILED = 'connection_failed';
    public const TIMEOUT_UNKNOWN = 'timeout_unknown';
    public const BLOCKED = 'blocked';

    public function __construct(public readonly string $kind, string $message, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
