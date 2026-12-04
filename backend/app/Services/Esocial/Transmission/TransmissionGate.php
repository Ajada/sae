<?php

namespace App\Services\Esocial\Transmission;

/**
 * Bloqueio de transmissão (PR 5). Ordem das regras:
 *  1. Produção (tpAmb 1): BLOQUEADA NO CÓDIGO, sem chave de configuração. Liberar exige mudança de código revisada.
 *  2. esocial.transmission.enabled=false (padrão): nenhuma tentativa pelo fluxo real.
 *  3. Transporte externo (curl): exige esocial.transmission.restricted_enabled=true (padrão false) e tpAmb 2.
 *  4. Transporte simulado: nunca sai da máquina; permitido quando enabled=true (testes/demonstração).
 */
final class TransmissionGate
{
    public const PRODUCTION = 1;
    public const RESTRICTED = 2;

    /** @throws TransportException kind=blocked */
    public function assertAllowed(int $environment, EsocialTransport $transport): void
    {
        if ($environment === self::PRODUCTION) {
            throw new TransportException(TransportException::BLOCKED, 'Transmissão para PRODUÇÃO está bloqueada nesta versão do S.A.E.', 'production_blocked');
        }
        if ($environment !== self::RESTRICTED) {
            throw new TransportException(TransportException::BLOCKED, 'Ambiente de transmissão não suportado.', 'environment_unsupported');
        }
        if (! config('esocial.transmission.enabled', false)) {
            throw new TransportException(TransportException::BLOCKED, 'Transmissão desabilitada na configuração (esocial.transmission.enabled).', 'transmission_disabled');
        }
        if ($transport->isExternal() && ! config('esocial.transmission.restricted_enabled', false)) {
            throw new TransportException(TransportException::BLOCKED, 'Comunicação com a produção restrita não autorizada (esocial.transmission.restricted_enabled).', 'restricted_disabled');
        }
    }
}
