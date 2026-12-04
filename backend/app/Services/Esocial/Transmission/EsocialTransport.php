<?php

namespace App\Services\Esocial\Transmission;

/** Contrato do transporte (isolado da persistência e testável). */
interface EsocialTransport
{
    /** 'simulated' (nada sai da máquina) ou 'curl' (rede real). */
    public function name(): string;

    public function isExternal(): bool;

    /** @throws TransportException */
    public function send(TransportRequest $request): TransportResponse;
}
