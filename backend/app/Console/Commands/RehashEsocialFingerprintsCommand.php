<?php

namespace App\Console\Commands;

use App\Models\EsocialEvent;
use App\Services\Esocial\Transmission\EventContentIntegrity;
use Illuminate\Console\Command;
use Throwable;

/**
 * Migra as impressões de integridade para a chave ATUAL (PR 7), recalculando-as a partir do XML assinado
 * guardado (cifrado e conferido por hash). Não altera o XML, o Id, a situação nem o histórico do evento.
 */
class RehashEsocialFingerprintsCommand extends Command
{
    protected $signature = 'sae:esocial-rehash-fingerprints {--dry-run : Só conta quantos seriam migrados}';

    protected $description = 'Regrava as impressões de integridade dos eventos eSocial com a chave atual';

    public function handle(EventContentIntegrity $integrity): int
    {
        $migrated = 0; $failed = 0; $pending = 0;
        EsocialEvent::whereNotNull('xml_path')->orderBy('id')->each(function (EsocialEvent $event) use ($integrity, &$migrated, &$failed, &$pending) {
            if ($this->option('dry-run')) {
                $pending += ($event->content_fingerprint['v'] ?? null) === null ? 1 : 0;

                return;
            }
            try {
                $integrity->rehash($event) && $migrated++;
            } catch (Throwable) {
                $failed++; // XML ilegível/adulterado: a impressão antiga é mantida e o envio continua bloqueado
            }
        });
        $this->info($this->option('dry-run') ? "Sem versão (legado): {$pending}." : "Migradas: {$migrated} · Falhas: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
