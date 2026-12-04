<?php

namespace App\Console\Commands;

use App\Services\Esocial\Transmission\ProcessingPollSchedule;
use App\Services\Esocial\Transmission\S2220ProcessingQueryService;
use Illuminate\Console\Command;

/**
 * Ciclo de consultas periódicas do processamento (PR 7). NÃO está agendado em routes/console.php.
 * Roda com o contexto de sistema 'scheduler:processing-poll', que nesta versão NÃO tem autorização:
 * nenhuma consulta externa ocorre. Nunca reenvia eventos.
 */
class PollEsocialProcessingCommand extends Command
{
    protected $signature = 'sae:esocial-poll-processing';

    protected $description = 'Consulta o processamento de lotes recebidos (bloqueado nesta versão: processo sem autorização e gate fechado)';

    public function handle(ProcessingPollSchedule $schedule, S2220ProcessingQueryService $queries): int
    {
        $c = $schedule->runOnce($queries);
        $this->info("Vencidos: {$c['due']} · Consultados: {$c['queried']} · Negados (processo sem autorização): {$c['denied']} · Bloqueados pelo gate: {$c['blocked']} · Limite atingido: {$c['limit_reached']}");
        $this->line('Nenhum evento foi reenviado.');

        return self::SUCCESS;
    }
}
