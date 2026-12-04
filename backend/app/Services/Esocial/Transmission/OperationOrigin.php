<?php

namespace App\Services\Esocial\Transmission;

/**
 * Origem VERDADEIRA de uma tentativa de envio ou consulta (PR 7). "Retorno do eSocial" só quando uma
 * resposta dentro do contrato oficial foi efetivamente recebida pela rede.
 */
final class OperationOrigin
{
    public const SIMULATION = 'simulation';              // transporte simulado: nada saiu da máquina
    public const LOCAL_BLOCK = 'local_block';            // recusado no S.A.E antes da rede (política, integridade, credencial)
    public const NO_RESPONSE = 'no_response';            // tentou a rede e não houve resposta (conexão, timeout, interrupção)
    public const UNRECOGNIZED = 'unrecognized_response'; // houve resposta HTTP, mas fora do contrato oficial
    public const ESOCIAL = 'esocial_response';           // resposta válida recebida do eSocial

    public const LABELS = [
        self::SIMULATION => 'Simulação',
        self::LOCAL_BLOCK => 'Bloqueio local (nada enviado)',
        self::NO_RESPONSE => 'Sem resposta (falha de conexão)',
        self::UNRECOGNIZED => 'Resposta fora do contrato',
        self::ESOCIAL => 'Retorno do eSocial',
    ];

    /** Resultados decididos localmente, antes de qualquer rede. */
    private const LOCAL = ['blocked', 'integrity_failed', 'credential_changed', 'stale_content', 'credential_unavailable', 'aso_cancelled'];

    /** Falhas de leitura: houve resposta, mas não era um retorno oficial interpretável. */
    private const PARSE_FAILURES = ['malformed', 'soap_fault', 'unexpected_structure', 'retorno_xsd', 'event_return',
        'event_return_xsd', 'event_return_id', 'return_does_not_match_event'];

    /**
     * Ordem: simulação pela interface (dry-run) => "Simulação"; recusa local => "Bloqueio local" (mesmo que o
     * transporte configurado fosse simulado); transporte simulado => "Simulação"; depois, rede real.
     */
    public static function of(bool $simulated, ?string $outcome, ?int $httpStatus, ?string $errorCode = null, bool $dryRun = false): ?string
    {
        if ($outcome === null) {
            return null; // em andamento
        }
        if ($dryRun) {
            return self::SIMULATION;
        }
        if (in_array($outcome, self::LOCAL, true) || $errorCode === 'protocol_format') {
            return self::LOCAL_BLOCK;
        }
        if ($simulated) {
            return self::SIMULATION;
        }
        if ($httpStatus === null) {
            return self::NO_RESPONSE;
        }
        if ($outcome === 'mismatch' || in_array((string) $errorCode, self::PARSE_FAILURES, true) || str_starts_with((string) $errorCode, 'http_')) {
            return self::UNRECOGNIZED;
        }

        return self::ESOCIAL;
    }
}
