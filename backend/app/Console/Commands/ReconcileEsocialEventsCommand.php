<?php

namespace App\Console\Commands;

use App\Services\Esocial\Transmission\EsocialReconciliationService;
use Illuminate\Console\Command;

/** Concilia eventos com resultado desconhecido. Nunca reenvia; consulta real segue bloqueada pelo gate. */
class ReconcileEsocialEventsCommand extends Command
{
    protected $signature = 'sae:esocial-reconcile';

    protected $description = 'Marca eventos eSocial com resultado desconhecido para intervenção (consulta oficial bloqueada nesta versão)';

    public function handle(EsocialReconciliationService $service): int
    {
        $c = $service->run();
        $this->info("Consultados: {$c['queried']} · Bloqueados pelo gate: {$c['blocked']} · Negados (processo sem autorização): {$c['denied']} · Necessitam intervenção: {$c['needs_intervention']}");
        $this->line('Nenhum evento foi reenviado.');

        return self::SUCCESS;
    }
}
