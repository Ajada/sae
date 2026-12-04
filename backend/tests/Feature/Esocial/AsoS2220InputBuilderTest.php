<?php

namespace Tests\Feature\Esocial;

use App\Models\AsoExam;
use App\Services\Esocial\S2220\AsoS2220InputBuilder;
use App\Services\Esocial\S2220\S2220InputMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\TestCase;

/** Transformação banco -> entrada do gerador XML (dados fictícios). */
class AsoS2220InputBuilderTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEsocialTables();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
    }

    public function test_missing_data_is_never_filled_with_invented_values(): void
    {
        $built = app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh());
        $input = $built->input;

        $this->assertSame(['tpInsc' => 1], $input['ideEmpregador'], 'Sem natureza jurídica não há nrInsc.');
        $this->assertSame([], $input['exMedOcup']['aso']['medico']);
        $this->assertSame([], $input['exMedOcup']['aso']['exame']);
        $this->assertArrayNotHasKey('resAso', $input['exMedOcup']['aso']);
        $this->assertArrayNotHasKey('respMonit', $input['exMedOcup']);
        $this->assertSame([], $built->blockers);
        $this->assertSame('managed_company.legal_nature_code', $built->issues[0]['field']);
    }

    public function test_complete_records_are_transformed_into_layout_input(): void
    {
        $this->completeS2220($this->a, []);
        foreach ([['2026-01-15', '0281', 2], ['2026-01-12', '0001', null]] as [$date, $code, $order]) {
            AsoExam::create(['company_id' => $this->a['company']->id, 'aso_id' => $this->a['aso']->id,
                'exam_date' => $date, 'procedure_code' => $code, 'exam_order' => $order, 'result_indication' => 3]);
        }

        $built = app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh());

        $this->assertSame([], $built->issues);
        $this->assertSame(['indRetif' => 1, 'tpAmb' => 2], $built->input['ideEvento']);
        $this->assertSame(['tpInsc' => 1, 'nrInsc' => '11222333'], $built->input['ideEmpregador']);
        $this->assertSame(['cpfTrab' => '52998224725', 'matricula' => 'MAT-A'], $built->input['ideVinculo']);
        $this->assertSame(1, $built->input['exMedOcup']['tpExameOcup']);
        $this->assertSame('2026-01-15', $built->input['exMedOcup']['aso']['dtAso']);
        $this->assertSame(1, $built->input['exMedOcup']['aso']['resAso']);
        $this->assertSame(['nmMed' => 'Medico Ficticio Examinador', 'nrCRM' => '000123', 'ufCRM' => 'SP'], $built->input['exMedOcup']['aso']['medico']);
        // Exames em ordem de data; uuids preservados para apontar pendências na interface.
        $this->assertSame(['0001', '0281'], array_column($built->input['exMedOcup']['aso']['exame'], 'procRealizado'));
        $this->assertSame(2, $built->input['exMedOcup']['aso']['exame'][1]['ordExame']);
        $this->assertCount(2, $built->examUuids);
        $this->assertSame(['nmResp' => 'Coordenadora Ficticia PCMSO', 'nrCRM' => '000456', 'ufCRM' => 'RJ'], $built->input['exMedOcup']['respMonit']);
        $this->assertSame(['dataAdmissao' => '2025-01-10', 'trabalhadorResideExterior' => false], $built->input['contexto']);

        // A entrada transformada é aceita pelo mapper do PR 1.
        $event = (new S2220InputMapper)->map($built->input);
        $this->assertCount(2, $event->aso->exames);
    }

    public function test_tenant_inconsistency_blocks_transformation(): void
    {
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        $aso = $this->a['aso']->fresh();
        $aso->employment_link_id = $b['link']->id; // incoerência simulada em memória

        $built = app(AsoS2220InputBuilder::class)->build($aso);

        $this->assertSame('tenant_mismatch', $built->blockers[0]['code']);
        $this->assertSame([], $built->input);
    }
}
