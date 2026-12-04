<?php

namespace Tests\Feature\Esocial;

use App\Models\AsoExam;
use Database\Seeders\EsocialReferenceTablesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\TestCase;

/** PR 2.1 — consolidação do fluxo de ASOs (dados fictícios). */
class AsoConsolidationTest extends TestCase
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
        Sanctum::actingAs($this->a['user']);
    }

    public function test_imported_aso_with_unknown_status_stays_accessible_editable_and_unknown(): void
    {
        // ASO como gravado pela importação de planilha: situação de envio desconhecida (NULL).
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['esocial_submitted' => null, 'notes' => 'Importado de planilha']);

        $this->getJson($this->asoUrlFor($this->a))->assertOk()
            ->assertJsonPath('aso.esocial_submitted', null)
            ->assertJsonPath('readiness.status', 'incomplete');

        $this->completeS2220($this->a);
        $this->putJson($this->asoUrlFor($this->a), ['aso_result' => 1])->assertOk()
            ->assertJsonPath('readiness.status', 'ready');

        $row = DB::table('asos')->where('id', $this->a['aso']->id)->first();
        $this->assertNull($row->esocial_submitted, 'A complementação não pode alterar a situação de envio.');
        $this->assertNull($row->receipt_number);
        $this->assertSame('Importado de planilha', $row->notes);
    }

    public function test_new_aso_defaults_are_not_declared_as_submitted_by_the_api(): void
    {
        $url = '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos';

        // O frontend envia false por padrão; a API continua exigindo a escolha explícita.
        $this->postJson($url, ['exam_type' => 'periodico', 'performed_at' => '2026-02-01', 'next_due_at' => '2027-02-01'])
            ->assertStatus(422)->assertJsonValidationErrors('esocial_submitted');
        $this->postJson($url, ['exam_type' => 'periodico', 'performed_at' => '2026-02-01', 'next_due_at' => '2027-02-01', 'esocial_submitted' => false])
            ->assertCreated()->assertJsonPath('aso.esocial_submitted', false);
    }

    public function test_detail_view_still_validates_xsd_while_listing_does_not(): void
    {
        $this->completeS2220($this->a);

        $this->getJson($this->asoUrlFor($this->a))->assertJsonPath('readiness.xml_structure_valid', true);
        $url = '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos';
        $this->getJson($url)->assertJsonPath('data.0.s2220.status', 'ready')->assertJsonPath('data.0.s2220.xml_checked', false);
    }

    public function test_validation_errors_are_keyed_by_exam_index_for_the_interface(): void
    {
        $this->putJson($this->asoUrlFor($this->a), ['examining_physician_uf' => 'XX', 'exams' => [
            ['exam_date' => '2026-01-10', 'procedure_code' => '0001'],
            ['exam_date' => '2099-01-01', 'procedure_code' => '9X'],
        ]])->assertStatus(422)->assertJsonValidationErrors([
            'examining_physician_uf', 'exams.1.exam_date', 'exams.1.procedure_code',
        ])->assertJsonMissingValidationErrors(['exams.0.exam_date', 'exams.0.procedure_code']);

        $this->assertSame(0, AsoExam::withTrashed()->count(), 'Nada é gravado quando a validação falha.');
    }

    public function test_enum_rollback_is_refused_when_point_monitoring_asos_exist(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['exam_type' => 'monitoracao_pontual']);
        $migration = require database_path('migrations/2026_12_04_000002_add_monitoracao_pontual_to_asos_exam_type.php');

        try {
            $migration->down();
            $this->fail('A reversão deveria ser recusada.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('monitoração pontual', $e->getMessage());
        }
        $this->assertSame('monitoracao_pontual', DB::table('asos')->where('id', $this->a['aso']->id)->value('exam_type'));
    }

    public function test_reference_seeder_is_idempotent_and_never_deletes(): void
    {
        DB::table('esocial_procedures')->insert(['code' => '8888', 'description' => 'Registro local ficticio',
            'source_version' => 'teste', 'created_at' => now(), 'updated_at' => now()]);

        $this->seed(EsocialReferenceTablesSeeder::class);
        $this->seed(EsocialReferenceTablesSeeder::class);

        $this->assertSame(1451, DB::table('esocial_procedures')->count());
        $this->assertSame(47, DB::table('esocial_worker_categories')->count());
        $this->assertTrue(DB::table('esocial_procedures')->where('code', '8888')->exists());
        $this->assertSame('Audiometria tonal ocupacional', DB::table('esocial_procedures')->where('code', '0281')->value('description'));
        $this->assertSame('2022-12-31', (string) DB::table('esocial_worker_categories')->whereNotNull('valid_until')->orderBy('valid_until')->value('valid_until'));
    }
}
