<?php

namespace Tests\Feature\Tenancy;

use App\Models\Aso;
use App\Models\AsoExam;
use App\Models\Employee;
use App\Models\EmploymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\TestCase;

/** Isolamento entre assinantes nos dados complementares do S-2220. */
class AsoS2220TenantIsolationTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use RefreshDatabase;

    private array $a;
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEsocialTables();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($this->a['user']);
    }

    private function payload(): array
    {
        return [
            'aso_result' => 2,
            'examining_physician_name' => 'Intruso Ficticio',
            'exams' => [['exam_date' => '2026-01-15', 'procedure_code' => '0001']],
        ];
    }

    private function assertBUntouched(): void
    {
        $aso = $this->b['aso']->fresh();
        $this->assertNull($aso->aso_result);
        $this->assertNull($aso->examining_physician_name);
        $this->assertSame(0, AsoExam::withTrashed()->where('aso_id', $aso->id)->count());
    }

    public function test_user_cannot_read_s2220_data_of_other_account(): void
    {
        $this->getJson($this->asoUrlFor($this->b))->assertNotFound()->assertJsonMissing(['cpf' => $this->b['employee']->cpf]);
    }

    public function test_user_cannot_update_s2220_data_of_other_account(): void
    {
        $this->putJson($this->asoUrlFor($this->b), $this->payload())->assertNotFound();

        $this->assertBUntouched();
    }

    public function test_mixing_own_company_and_link_with_aso_of_other_account_is_rejected(): void
    {
        $url = $this->asoUrlFor($this->a, asoOwner: $this->b);

        $this->getJson($url)->assertNotFound();
        $this->putJson($url, $this->payload())->assertNotFound();
        $this->assertBUntouched();
    }

    public function test_mixing_own_aso_with_company_of_other_account_is_rejected(): void
    {
        $this->putJson($this->asoUrlFor($this->a, companyOwner: $this->b, linkOwner: $this->b), $this->payload())->assertNotFound();

        $this->assertNull($this->a['aso']->fresh()->aso_result);
    }

    public function test_aso_must_belong_to_the_link_in_the_url_even_within_same_account(): void
    {
        $employee = Employee::create(['company_id' => $this->a['company']->id, 'name' => 'Segundo Ficticio', 'cpf' => '39053344705']);
        $otherLink = EmploymentLink::create(['company_id' => $this->a['company']->id, 'managed_company_id' => $this->a['managed']->id,
            'employee_id' => $employee->id, 'registration' => 'MAT-A2', 'admitted_at' => '2025-03-01']);
        $otherAso = Aso::create(['company_id' => $this->a['company']->id, 'managed_company_id' => $this->a['managed']->id,
            'employment_link_id' => $otherLink->id, 'exam_type' => 'periodico', 'performed_at' => '2026-02-01', 'next_due_at' => '2027-02-01']);

        $this->putJson($this->asoUrlFor($this->a, asoOwner: ['aso' => $otherAso]), $this->payload())->assertNotFound();

        $this->assertNull($otherAso->fresh()->aso_result);
    }

    public function test_company_header_of_other_account_is_forbidden(): void
    {
        $this->withHeader('X-Company-Id', (string) $this->b['company']->id)
            ->putJson($this->asoUrlFor($this->b), $this->payload())->assertForbidden();

        $this->assertBUntouched();
    }

    public function test_user_cannot_change_esocial_fields_of_other_account_company_or_link(): void
    {
        $this->putJson('/api/v1/managed-companies/'.$this->b['managed']->uuid, ['legal_nature_code' => '2062'])->assertNotFound();
        $this->patchJson('/api/v1/employment-links/'.$this->b['link']->uuid, ['worker_category_code' => '701'])->assertNotFound();

        $this->assertNull($this->b['managed']->fresh()->legal_nature_code);
        $this->assertNull($this->b['link']->fresh()->worker_category_code);
    }

    public function test_reference_tables_require_authentication(): void
    {
        $this->getJson('/api/v1/esocial/procedures?search=audiometria')->assertOk()->assertJsonPath('data.0.code', '0281');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/esocial/procedures?search=audiometria')->assertUnauthorized();
        $this->getJson('/api/v1/esocial/worker-categories')->assertUnauthorized();
    }
}
