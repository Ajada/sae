<?php

namespace App\Services\Esocial\Transmission;

/** Resposta HTTP bruta do transporte. */
final readonly class TransportResponse
{
    public function __construct(public int $httpStatus, public string $body, public int $durationMs)
    {
    }
}
