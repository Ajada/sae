<?php

namespace Tests\Feature\Esocial;

use App\Models\ActivityLog;
use App\Models\Aso;
use App\Models\AsoExam;
use App\Services\Esocial\S2220\AsoS2220InputBuilder;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\TestCase;

/** Dados complementares do S-2220 e avaliação de prontidão (dados fictícios). */
class AsoS2220ReadinessTest extends TestCase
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

    private function issueFields(array $readiness): array
    {
        return array_column($readiness['issues'], 'field');
    }

    // ------------------------------------------------------------ ASO antigo

    public function test_legacy_aso_without_complementary_data_is_incomplete_and_untouched(): void
    {
        $before = DB::table('asos')->where('id', $this->a['aso']->id)->first();

        $r = $this->getJson($this->asoUrlFor($this->a))->assertOk()->json('readiness');

        $this->assertSame('incomplete', $r['status']);
        $this->assertFalse($r['ready_for_xml']);
        $this->assertFalse($r['xml_structure_valid']);
        foreach (['managed_company.legal_nature_code', 'aso.exams', 'aso.examining_physician_name',
            'aso.examining_physician_crm', 'aso.examining_physician_uf'] as $field) {
            $this->assertContains($field, $this->issueFields($r), "Pendência esperada: $field");
        }
        $this->assertGreaterThanOrEqual(5, $r['summary']['missing']);
        $this->assertNotContains('managed_company.cnpj', $this->issueFields($r), 'nrInsc não deve duplicar a pendência de natureza jurídica.');

        // A consulta não altera o registro (inclusive a situação de lançamento).
        $this->assertEquals($before, DB::table('asos')->where('id', $this->a['aso']->id)->first());
        $this->assertSame(0, AsoExam::withTrashed()->count());
    }

    public function test_aso_list_includes_discrete_readiness_summary(): void
    {
        $url = '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos';

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.s2220.status', 'incomplete')
            ->assertJsonPath('data.0.esocial_submitted', false);
    }

    // ------------------------------------------------------------ ASO completo

    public function test_complete_aso_is_ready_and_generates_xsd_valid_xml(): void
    {
        $this->completeS2220($this->a, ['0001']);

        $r = $this->getJson($this->asoUrlFor($this->a))->assertOk()->json('readiness');

        $this->assertSame('ready', $r['status'], json_encode($r['issues'], JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['ready_for_xml']);
        $this->assertTrue($r['xml_structure_valid']);
        $this->assertSame([], $r['issues']);
        $this->assertSame(2, $r['environment']);

        $input = app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh())->input;
        $event = app(S2220XmlGenerator::class)->generate($input);
        $this->assertStringContainsString('<nrInsc>11222333</nrInsc>', $event->xml);
        $this->assertStringContainsString('<matricula>MAT-A</matricula>', $event->xml);
        $this->assertStringContainsString('<tpAmb>2</tpAmb>', $event->xml);
        $this->assertStringContainsString('<respMonit>', $event->xml);
    }

    public function test_multiple_exams_are_saved_and_reflected_in_readiness(): void
    {
        $this->completeS2220($this->a, []);

        $this->putJson($this->asoUrlFor($this->a), ['exams' => [
            ['exam_date' => '2026-01-15', 'procedure_code' => '0281', 'exam_order' => 1, 'result_indication' => 1],
            ['exam_date' => '2026-01-14', 'procedure_code' => '1230', 'observation' => 'Ultrassonografia ficticia de teste'],
            ['exam_date' => '2026-01-13', 'procedure_code' => '0001'],
        ]])->assertOk()
            ->assertJsonCount(3, 'exams')
            ->assertJsonPath('readiness.status', 'ready');

        $this->assertSame(3, AsoExam::where('aso_id', $this->a['aso']->id)->count());
        $xml = app(S2220XmlGenerator::class)->generate(app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh())->input)->xml;
        $this->assertSame(3, substr_count($xml, '<exame>'));
        $this->assertStringContainsString('<ordExame>1</ordExame>', $xml);
    }

    public function test_conditional_exam_rules_are_reported_per_exam(): void
    {
        $this->completeS2220($this->a, []);

        $r = $this->putJson($this->asoUrlFor($this->a), ['exams' => [
            ['exam_date' => '2026-01-15', 'procedure_code' => '0281'],
            ['exam_date' => '2026-01-14', 'procedure_code' => '1230'],
        ]])->assertOk()->json('readiness');

        $this->assertSame('incomplete', $r['status']);
        $this->assertContains('aso.exams.1.exam_order', $this->issueFields($r));
        $this->assertContains('aso.exams.0.observation', $this->issueFields($r));
        $issue = collect($r['issues'])->firstWhere('field', 'aso.exams.1.exam_order');
        $this->assertNotNull($issue['exam_uuid']);
        $this->assertSame('layout', $issue['source']);
    }

    public function test_removed_exams_are_soft_deleted_not_erased(): void
    {
        $this->completeS2220($this->a, ['0001']);
        $kept = AsoExam::first();

        $this->putJson($this->asoUrlFor($this->a), ['exams' => [
            ['uuid' => $kept->uuid, 'exam_date' => '2026-01-11', 'procedure_code' => '0001'],
            ['exam_date' => '2026-01-12', 'procedure_code' => '0002'],
        ]])->assertOk();
        $this->putJson($this->asoUrlFor($this->a), ['exams' => [
            ['uuid' => $kept->uuid, 'exam_date' => '2026-01-11', 'procedure_code' => '0001'],
        ]])->assertOk()->assertJsonCount(1, 'exams');

        $this->assertSame(1, AsoExam::where('aso_id', $this->a['aso']->id)->count());
        $this->assertSame(2, AsoExam::withTrashed()->where('aso_id', $this->a['aso']->id)->count());
    }

    // ------------------------------------------------------------ código de procedimento

    public function test_invalid_procedure_code_is_rejected_on_save(): void
    {
        foreach (['12A4', '123', '0000'] as $code) {
            $this->putJson($this->asoUrlFor($this->a), ['exams' => [['exam_date' => '2026-01-15', 'procedure_code' => $code]]])
                ->assertStatus(422)->assertJsonValidationErrors('exams.0.procedure_code');
        }
        $this->assertSame(0, AsoExam::withTrashed()->count());
    }

    public function test_duplicate_exam_in_payload_is_rejected(): void
    {
        $exam = ['exam_date' => '2026-01-15', 'procedure_code' => '0001'];

        $this->putJson($this->asoUrlFor($this->a), ['exams' => [$exam, $exam]])
            ->assertStatus(422)->assertJsonValidationErrors('exams.1.procedure_code');
    }

    public function test_unknown_code_already_stored_is_reported_by_readiness(): void
    {
        $this->completeS2220($this->a, ['0000']); // gravado diretamente, contornando a API

        $r = $this->getJson($this->asoUrlFor($this->a))->json('readiness');

        $this->assertSame('incomplete', $r['status']);
        $issue = collect($r['issues'])->firstWhere('field', 'aso.exams.0.procedure_code');
        $this->assertSame('unknown_code', $issue['code']);
        $this->assertSame('sae', $issue['source']);
    }

    public function test_exam_uuid_of_another_aso_is_rejected(): void
    {
        $other = Aso::create([
            'company_id' => $this->a['company']->id, 'managed_company_id' => $this->a['managed']->id,
            'employment_link_id' => $this->a['link']->id, 'exam_type' => 'admissional', 'performed_at' => '2025-01-10',
        ]);
        $foreign = AsoExam::create(['company_id' => $this->a['company']->id, 'aso_id' => $other->id,
            'exam_date' => '2025-01-10', 'procedure_code' => '0001']);

        $this->putJson($this->asoUrlFor($this->a), ['exams' => [
            ['uuid' => $foreign->uuid, 'exam_date' => '2026-01-15', 'procedure_code' => '0002'],
        ]])->assertStatus(422)->assertJsonValidationErrors('exams.0.uuid');

        $this->assertSame('0001', $foreign->fresh()->procedure_code);
    }

    // ------------------------------------------------------------ matrícula incompatível

    public function test_registration_longer_than_30_is_flagged_and_never_modified_silently(): void
    {
        $long = str_repeat('7', 35);
        $this->a['link']->update(['registration' => $long]);
        $this->completeS2220($this->a);

        $r = $this->getJson($this->asoUrlFor($this->a))->assertOk()
            ->assertJsonPath('employment_link.registration_length', 35)->json('readiness');

        $issue = collect($r['issues'])->firstWhere('field', 'employment_link.registration');
        $this->assertSame('too_long', $issue['code']);
        $this->assertSame('employment_link', $issue['fix_in']);
        $this->putJson($this->asoUrlFor($this->a), ['aso_result' => 2])->assertOk();
        $this->assertSame($long, $this->a['link']->fresh()->registration);
    }

    public function test_registration_is_corrected_through_existing_link_endpoint(): void
    {
        $this->a['link']->update(['registration' => str_repeat('7', 35)]);
        $this->completeS2220($this->a);

        $this->patchJson('/api/v1/employment-links/'.$this->a['link']->uuid, ['registration' => 'MAT-CORRIGIDA'])->assertOk();

        $this->getJson($this->asoUrlFor($this->a))->assertJsonPath('readiness.status', 'ready');
        $this->assertTrue(ActivityLog::where('action', 'employment_link.updated')->exists());
    }

    public function test_registration_correction_cannot_duplicate_another_link(): void
    {
        $this->postJson('/api/v1/team-members', [
            'managed_company_uuid' => $this->a['managed']->uuid, 'name' => 'Outro Ficticio',
            'cpf' => '39053344705', 'registration' => 'MAT-OUTRA', 'admitted_at' => '2025-02-01',
        ])->assertCreated();

        $this->patchJson('/api/v1/employment-links/'.$this->a['link']->uuid, ['registration' => 'MAT-OUTRA'])
            ->assertStatus(422)->assertJsonValidationErrors('registration');
        $this->assertSame('MAT-A', $this->a['link']->fresh()->registration);
    }

    // ------------------------------------------------------------ empregador, categoria e PCMSO

    public function test_full_cnpj_is_used_only_for_listed_legal_natures(): void
    {
        $this->completeS2220($this->a);
        $this->a['managed']->update(['legal_nature_code' => '1015']);

        $input = app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh())->input;

        $this->assertSame(['tpInsc' => 1, 'nrInsc' => '11222333000181'], $input['ideEmpregador']);
        $this->getJson($this->asoUrlFor($this->a))->assertJsonPath('employer.esocial_inscription', 'cnpj_completo');
    }

    public function test_category_is_used_only_without_registration_and_must_exist(): void
    {
        $this->completeS2220($this->a);
        $this->a['link']->update(['registration' => null, 'worker_category_code' => '701']);

        $input = app(AsoS2220InputBuilder::class)->build($this->a['aso']->fresh())->input;
        $this->assertSame(['cpfTrab' => '52998224725', 'codCateg' => '701'], $input['ideVinculo']);
        $this->getJson($this->asoUrlFor($this->a))->assertJsonPath('readiness.status', 'ready');

        $this->a['link']->update(['worker_category_code' => '999']);
        $issue = collect($this->getJson($this->asoUrlFor($this->a))->json('readiness.issues'))
            ->firstWhere('field', 'employment_link.worker_category_code');
        $this->assertSame('unknown_code', $issue['code']);
    }

    public function test_category_is_validated_by_existing_link_endpoint(): void
    {
        $this->patchJson('/api/v1/employment-links/'.$this->a['link']->uuid, ['worker_category_code' => '999'])
            ->assertStatus(422)->assertJsonValidationErrors('worker_category_code');
        $this->patchJson('/api/v1/employment-links/'.$this->a['link']->uuid, ['worker_category_code' => '701'])->assertOk();
        $this->assertSame('701', $this->a['link']->fresh()->worker_category_code);
    }

    public function test_partial_pcmso_data_is_reported(): void
    {
        $this->completeS2220($this->a);
        DB::table('managed_companies')->where('id', $this->a['managed']->id)
            ->update(['pcmso_physician_crm' => null, 'pcmso_physician_uf' => null]);

        $fields = $this->issueFields($this->getJson($this->asoUrlFor($this->a))->json('readiness'));

        $this->assertContains('managed_company.pcmso_physician_crm', $fields);
        $this->assertContains('managed_company.pcmso_physician_uf', $fields);
    }

    public function test_managed_company_accepts_esocial_fields_with_validation(): void
    {
        $url = '/api/v1/managed-companies/'.$this->a['managed']->uuid;

        $this->putJson($url, ['legal_nature_code' => '206-2', 'pcmso_physician_name' => 'Dra Ficticia',
            'pcmso_physician_crm' => '1234', 'pcmso_physician_uf' => 'sp', 'pcmso_physician_cpf' => '111.444.777-35'])
            ->assertOk()->assertJsonPath('managed_company.legal_nature_code', '2062')
            ->assertJsonPath('managed_company.pcmso_physician_uf', 'SP');

        $this->putJson($url, ['pcmso_physician_name' => 'Somente Nome', 'pcmso_physician_crm' => null, 'pcmso_physician_uf' => null])
            ->assertStatus(422)->assertJsonValidationErrors(['pcmso_physician_crm', 'pcmso_physician_uf']);
        $this->putJson($url, ['pcmso_physician_cpf' => '11144477734'])->assertStatus(422)->assertJsonValidationErrors('pcmso_physician_cpf');
        $this->putJson($url, ['legal_nature_code' => '12'])->assertStatus(422)->assertJsonValidationErrors('legal_nature_code');
    }

    // ------------------------------------------------------------ bloqueios e verificações remotas

    public function test_aso_declared_as_submitted_is_blocked_and_flag_is_never_changed(): void
    {
        $this->a['aso']->update(['esocial_submitted' => true, 'esocial_submitted_at' => '2026-01-20 10:00:00', 'receipt_number' => 'RECIBO-FICTICIO']);
        $this->completeS2220($this->a);

        $r = $this->putJson($this->asoUrlFor($this->a), ['aso_result' => 2])->assertOk()->json('readiness');

        $this->assertSame('blocked', $r['status']);
        $this->assertSame('declared_as_submitted', $r['blockers'][0]['code']);
        $aso = $this->a['aso']->fresh();
        $this->assertTrue($aso->esocial_submitted);
        $this->assertSame('RECIBO-FICTICIO', $aso->receipt_number);
    }

    public function test_remote_checks_are_listed_as_not_verified(): void
    {
        $this->completeS2220($this->a);

        $checks = $this->getJson($this->asoUrlFor($this->a))->json('readiness.remote_checks');

        $this->assertContains('employer_s1000', array_column($checks, 'code'));
        $this->assertContains('link_s2200_s2300', array_column($checks, 'code'));
        $this->assertSame(['not_verified'], array_values(array_unique(array_column($checks, 'status'))));
    }

    public function test_missing_reference_table_blocks_generation(): void
    {
        $this->completeS2220($this->a);
        DB::table('esocial_procedures')->delete(); // simula ambiente sem carga da Tabela 27

        $r = $this->getJson($this->asoUrlFor($this->a))->json('readiness');

        $this->assertSame('blocked', $r['status']);
        $this->assertContains('reference_table_missing', array_column($r['blockers'], 'code'));
    }

    // ------------------------------------------------------------ auditoria sem dados sensíveis

    public function test_audit_log_has_no_clinical_or_personal_values(): void
    {
        $this->putJson($this->asoUrlFor($this->a), [
            'aso_result' => 2, 'examining_physician_name' => 'Nome Sensivel Ficticio',
            'examining_physician_crm' => '987654', 'examining_physician_uf' => 'MG',
            'exams' => [['exam_date' => '2026-01-15', 'procedure_code' => '1230', 'observation' => 'Observacao clinica ficticia']],
        ])->assertOk();

        $log = ActivityLog::where('action', 'aso.s2220_data.updated')->latest('id')->firstOrFail();
        $json = json_encode($log->new_values, JSON_UNESCAPED_UNICODE);
        foreach (['Nome Sensivel Ficticio', '987654', '1230', 'Observacao clinica', '52998224725'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $json);
        }
        $this->assertSame(1, $log->new_values['exams_created']);
        $this->assertContains('aso_result', $log->new_values['fields_changed']);
    }

    // ------------------------------------------------------------ monitoração pontual

    public function test_point_monitoring_exam_type_is_accepted_and_does_not_reset_periodic_due(): void
    {
        $url = '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos';

        $created = $this->postJson($url, ['exam_type' => 'monitoracao_pontual', 'performed_at' => '2026-03-01',
            'esocial_submitted' => false])->assertCreated()->json('aso');

        $aso = Aso::where('uuid', $created['uuid'])->firstOrFail();
        $this->assertSame(4, app(AsoS2220InputBuilder::class)->build($aso)->input['exMedOcup']['tpExameOcup']);

        // O periódico (vencimento 2027-01-15) continua sendo o ASO de referência do monitoramento.
        $report = $this->getJson('/api/v1/aso-monitoring')->assertOk()->json('companies.0.counts');
        $this->assertSame(0, $report['without_aso']);
    }
}
