<?php

namespace App\Console\Commands;

use App\Services\Credentials\DigitalCertificateVault;
use Illuminate\Console\Command;

/**
 * Conclui a remoção de arquivos cifrados de certificados substituídos/revogados cuja exclusão ficou pendente
 * (ex.: falha momentânea de armazenamento). Idempotente; não toca em certificados ativos.
 */
class PurgeCertificateFilesCommand extends Command
{
    protected $signature = 'sae:certificates-purge {--orphans : Também remove arquivos cifrados sem registro no banco}';

    protected $description = 'Remove arquivos pendentes de certificados substituídos ou revogados (idempotente)';

    public function handle(DigitalCertificateVault $vault): int
    {
        $result = $vault->purgePending((bool) $this->option('orphans'));
        $this->info("Arquivos removidos: {$result['purged']}; pendentes: {$result['pending']}; órfãos removidos: {$result['orphans']}.");

        return $result['pending'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
