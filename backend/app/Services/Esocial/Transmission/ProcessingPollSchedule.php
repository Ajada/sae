<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\ActivityLogger;
use App\Services\Esocial\OperationContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Agenda das consultas periódicas do processamento (PR 7). Só eventos com recepção CONFIRMADA (received /
 * processing) e protocolo; nunca aceitos/rejeitados; nunca unknown (conciliação é outro fluxo, sem reenvio).
 *
 * Frequência (config esocial.polling):
 *  - após recepção: initial_delay_seconds;
 *  - 101 "aguardando": tempoEstimadoConclusao do eSocial, limitado a [min_interval, max_interval];
 *  - falhas (rede, 301, resposta inválida): backoff exponencial a partir de min_interval até max_interval;
 *  - max_queries_per_event atingido ou intervenção necessária: agenda encerrada (sem novas consultas).
 */
final class ProcessingPollSchedule
{
    public const PROCESS = 'scheduler:processing-poll';
    private const POLLABLE = [EsocialEvent::RECEIVED, EsocialEvent::PROCESSING];
    private const RETRYABLE = ['server_error', 'event_server_error', 'unavailable', 'invalid_response', 'request_rejected', 'mismatch'];

    public function __construct(private readonly ActivityLogger $logger)
    {
    }

    public function nextQueryAt(string $outcome, ?int $estimatedSeconds, string $statusAfter, int $queriesCount, bool $needsIntervention): ?CarbonInterface
    {
        $min = max(30, (int) config('esocial.polling.min_interval_seconds', 60));
        $max = max($min, (int) config('esocial.polling.max_interval_seconds', 3600));
        if ($needsIntervention || ! in_array($statusAfter, self::POLLABLE, true) || $queriesCount >= (int) config('esocial.polling.max_queries_per_event', 20)) {
            return null;
        }
        if ($outcome === 'processing') {
            return now()->addSeconds(min($max, max($min, (int) ($estimatedSeconds ?? $min))));
        }
        if (in_array($outcome, self::RETRYABLE, true)) {
            return now()->addSeconds(min($max, $min * (2 ** min(10, $queriesCount))));
        }

        return now()->addSeconds($min);
    }

    /** Eventos vencidos para consulta, em ordem de agenda. */
    public function due(?int $limit = null): Collection
    {
        return EsocialEvent::whereIn('status', self::POLLABLE)->whereNotNull('last_protocol')
            ->whereNotNull('next_query_at')->where('next_query_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('reconciliation_status')->orWhere('reconciliation_status', '!=', EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION))
            ->orderBy('next_query_at')->limit($limit ?? (int) config('esocial.polling.batch_size', 50))->get();
    }

    /**
     * Executa um ciclo com o contexto de sistema PROCESS. Nesta versão o processo não está autorizado
     * (esocial.permissions.system.query_official vazio) e o gate bloqueia a rede: nada é consultado.
     */
    public function runOnce(S2220ProcessingQueryService $queries): array
    {
        $counts = ['due' => 0, 'queried' => 0, 'denied' => 0, 'blocked' => 0, 'limit_reached' => 0];
        $context = OperationContext::system(self::PROCESS);
        foreach ($this->due() as $event) {
            $counts['due']++;
            if ($event->queries_count >= (int) config('esocial.polling.max_queries_per_event', 20)) {
                $this->stop($event, 'poll_limit');
                $counts['limit_reached']++;
                continue;
            }
            try {
                $query = $queries->query($event, $context);
                $query->outcome === 'blocked' ? $counts['blocked']++ : $counts['queried']++;
            } catch (TransmissionRefusedException $e) {
                if ($e->errorCode === 'not_permitted') {
                    $counts['denied'] = $counts['due'];
                    break; // permissão é do processo: nenhum outro evento seria autorizado
                }
            }
        }

        return $counts;
    }

    private function stop(EsocialEvent $event, string $reason): void
    {
        DB::transaction(function () use ($event, $reason) {
            $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, self::POLLABLE, true)) {
                return;
            }
            $locked->forceFill(['next_query_at' => null, 'reconciliation_status' => EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION,
                'reconciliation_reason' => $reason])->save();
            $this->logger->log('esocial_event.polling_stopped', $locked, newValues: ['event' => $locked->uuid, 'reason' => $reason,
                'actor' => 'system:'.self::PROCESS], companyId: $locked->company_id);
        });
    }
}
