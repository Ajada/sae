<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\Esocial\Transmission\SignedEventStorage;
use Illuminate\Console\Command;

/**
 * Remove arquivos cifrados de evento que nenhum registro referencia (PR 7/8). Idempotente. Cada arquivo é
 * reconferido no momento do descarte (pode ter sido referenciado entre a listagem e a remoção) e só conta
 * como removido se a exclusão for confirmada.
 */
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
        $counts = [SignedEventStorage::REMOVED => 0, SignedEventStorage::ABSENT => 0, SignedEventStorage::FAILED => 0, SignedEventStorage::REFERENCED => 0];
        foreach ($orphans as $path) {
            $counts[$storage->discard($path)]++;
        }
        if (array_sum($counts) > 0) {
            $logger->log('esocial_event.orphan_files_swept', null, newValues: $counts);
        }
        $this->info("Arquivos órfãos removidos: {$counts['removed']} · Já ausentes: {$counts['absent']} · Falhas: {$counts['failed']} · Referenciados (preservados): {$counts['referenced']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
