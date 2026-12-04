<?php

namespace Tests\Concerns;

use App\Models\AsoExam;
use Database\Seeders\EsocialReferenceTablesSeeder;

/**
 * Complementa, com dados FICTÍCIOS, um tenant criado por BuildsTenantFixtures.
 * Códigos de procedimento usados existem na Tabela 27 oficial carregada pelo seeder:
 * 0281 (audiometria tonal ocupacional, exige ordExame), 1230 (ultrassonografia, exige obsProc), 0001.
 */
trait CompletesS2220Data
{
    protected function seedEsocialTables(): void
    {
        $this->seed(EsocialReferenceTablesSeeder::class);
    }

    protected function asoUrlFor(array $t, ?array $asoOwner = null, ?array $linkOwner = null, ?array $companyOwner = null): string
    {
        $c = $companyOwner ?? $t;
        $l = $linkOwner ?? $t;
        $a = $asoOwner ?? $t;

        return '/api/v1/managed-companies/'.$c['managed']->uuid.'/employment-links/'.$l['link']->uuid.'/asos/'.$a['aso']->uuid.'/s2220';
    }

    /** Preenche empresa (natureza jurídica + PCMSO), ASO (resultado + médico) e um exame. */
    protected function completeS2220(array $t, array $examCodes = ['0001']): void
    {
        $t['managed']->update([
            'legal_nature_code' => '2062',
            'pcmso_physician_name' => 'Coordenadora Ficticia PCMSO',
            'pcmso_physician_crm' => '000456',
            'pcmso_physician_uf' => 'RJ',
        ]);
        $t['aso']->update([
            'aso_result' => 1,
            'examining_physician_name' => 'Medico Ficticio Examinador',
            'examining_physician_crm' => '000123',
            'examining_physician_uf' => 'SP',
        ]);
        foreach ($examCodes as $i => $code) {
            AsoExam::create([
                'company_id' => $t['company']->id, 'aso_id' => $t['aso']->id,
                'exam_date' => '2026-01-1'.($i + 1), 'procedure_code' => $code,
            ]);
        }
    }
}
