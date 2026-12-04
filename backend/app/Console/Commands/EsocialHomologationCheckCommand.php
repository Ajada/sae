<?php

namespace App\Console\Commands;

use App\Models\Aso;
use App\Models\ManagedCompany;
use App\Services\Esocial\HomologationReadiness;
use Illuminate\Console\Command;

/** Diagnóstico de prontidão para homologação (PR 8). Somente leitura; não acessa a rede; não exibe segredos. */
class EsocialHomologationCheckCommand extends Command
{
    protected $signature = 'sae:esocial-homologation-check {managed_company : uuid da empresa gerenciada} {--aso= : uuid do ASO de teste}';

    protected $description = 'Diagnóstico somente leitura da prontidão para a primeira comunicação com a produção restrita';

    public function handle(HomologationReadiness $readiness): int
    {
        $company = ManagedCompany::where('uuid', (string) $this->argument('managed_company'))->first();
        if (! $company) {
            $this->error('Empresa gerenciada não encontrada.');

            return self::INVALID;
        }
        $aso = null;
        if ($this->option('aso')) {
            $aso = Aso::where('uuid', (string) $this->option('aso'))->where('managed_company_id', $company->id)->first();
            if (! $aso) {
                $this->error('ASO não encontrado nesta empresa.');

                return self::INVALID;
            }
        }
        $result = $readiness->evaluate($company, $aso);
        $this->table(['Grupo', 'Item', 'Situação', 'Detalhe'], array_map(fn ($i) => [$i['group'], $i['label'], $i['status'], $i['detail']], $result['items']));
        $this->line($result['ready'] ? 'Pronto (todos os itens conferidos).' : 'NÃO pronto para homologação. Nenhuma conexão foi feita.');

        return self::SUCCESS;
    }
}
