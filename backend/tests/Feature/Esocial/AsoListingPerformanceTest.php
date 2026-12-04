<?php

namespace Tests\Feature\Esocial;

use App\Models\Aso;
use App\Models\AsoExam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\TestCase;

/**
 * Regressão de desempenho da listagem de ASOs com selo de prontidão (PR 2.1).
 * Antes: 188 consultas para 30 ASOs. Depois: número constante, independente da quantidade.
 */
class AsoListingPerformanceTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use RefreshDatabase;

    private function listWith(int $extraAsos): array
    {
        $this->seedEsocialTables();
        $a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->completeS2220($a);
        for ($i = 0; $i < $extraAsos; $i++) {
            $aso = Aso::create(['company_id' => $a['company']->id, 'managed_company_id' => $a['managed']->id,
                'employment_link_id' => $a['link']->id, 'exam_type' => 'periodico', 'performed_at' => '2025-0'.(($i % 9) + 1).'-10',
                'next_due_at' => '2026-12-31', 'aso_result' => 1, 'examining_physician_name' => 'Medico Ficticio',
                'examining_physician_crm' => '1', 'examining_physician_uf' => 'SP']);
            AsoExam::create(['company_id' => $a['company']->id, 'aso_id' => $aso->id, 'exam_date' => '2025-01-01',
                'procedure_code' => $i % 2 ? '0001' : '0002']);
        }
        Sanctum::actingAs($a['user']);
        $url = '/api/v1/managed-companies/'.$a['managed']->uuid.'/employment-links/'.$a['link']->uuid.'/asos';

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$response, $queries];
    }

    public function test_listing_query_count_does_not_grow_with_number_of_asos(): void
    {
        [$response, $queries] = $this->listWith(29);

        $this->assertCount(30, $response->json('data'));
        $this->assertLessThanOrEqual(15, $queries, "Consultas na listagem: $queries");
        $this->assertSame(30, collect($response->json('data'))->where('s2220.status', 'ready')->count());
    }

    public function test_listing_response_keeps_previous_shape(): void
    {
        [$response] = $this->listWith(1);
        $item = $response->json('data.0');

        foreach (['uuid', 'exam_type', 'performed_at', 'next_due_at', 'esocial_submitted', 'receipt_number', 's2220'] as $field) {
            $this->assertArrayHasKey($field, $item);
        }
        // Relações usadas no cálculo não vazam para a resposta (dados pessoais/clínicos).
        foreach (['exams', 'employment_link', 'managed_company'] as $relation) {
            $this->assertArrayNotHasKey($relation, $item);
        }
        $this->assertFalse($item['s2220']['xml_checked']);
    }
}
