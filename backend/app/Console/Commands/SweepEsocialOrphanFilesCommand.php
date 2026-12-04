<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\Esocial\Transmission\SignedEventStorage;
use Illuminate\Console\Command;

/** Remove arquivos cifrados de evento que nenhum registro referencia (PR 7). Nunca toca em arquivos referenciados. */
class SweepEsocialOrphanFilesCommand extends Command
{
    protected $signature = 'sae:esocial-sweep-orphans {--older-than=60 : Minutos mínimos desde a gravação} {--dry-run : Só lista a quantidade}';

    protected $description = 'Remove XMLs cifrados de eventos eSocial sem registro correspondente (sobras de falhas)';

    public function handle(SignedEventStorage $storage, ActivityLogger $logger): int
    {
        $orphans = $storage->orphans((int) $this->option('older-than'));
        if ($this->option('dry-run')) {
            $this->info('Arquivos órfãos encontrados: '.count($orphans).' (nada removido).');

            return self::SUCCESS;
        }
        foreach ($orphans as $path) {
            $storage->discard($path);
        }
        if ($orphans !== []) {
            $logger->log('esocial_event.orphan_files_swept', null, newValues: ['count' => count($orphans)]);
        }
        $this->info('Arquivos órfãos removidos: '.count($orphans).'.');

        return self::SUCCESS;
    }
}
