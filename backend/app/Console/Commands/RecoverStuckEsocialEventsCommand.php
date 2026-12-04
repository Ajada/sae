<?php

namespace App\Console\Commands;

use App\Services\Esocial\Transmission\S2220TransmissionService;
use Illuminate\Console\Command;

/** Eventos presos em "sending" (processo interrompido) passam a "unknown": nunca são reenviados automaticamente. */
class RecoverStuckEsocialEventsCommand extends Command
{
    protected $signature = 'sae:esocial-recover-stuck {--minutes= : Minutos em "sending" para considerar interrompido}';

    protected $description = 'Marca como resultado desconhecido os envios interrompidos (sem reenvio automático)';

    public function handle(S2220TransmissionService $service): int
    {
        $count = $service->recoverStuck($this->option('minutes') !== null ? (int) $this->option('minutes') : null);
        $this->info("Eventos marcados como resultado desconhecido: {$count}.");

        return self::SUCCESS;
    }
}
