<?php

namespace Tests\Feature\Tenancy;

use App\Models\Employee;
use App\Models\EmploymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\TestCase;

/**
 * Isolamento entre contas assinantes nos endpoints de colaboradores/vínculos.
 * A conta A nunca pode ler nem alterar dados da conta B.
 */
class TeamMemberTenantIsolationTest extends TestCase
{
    use BuildsTenantFixtures;
    use RefreshDatabase;

    private array $a;
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($this->a['user']);
    }

    public function test_user_lists_team_of_own_managed_company(): void
    {
        $this->getJson('/api/v1/team-members?managed_company_uuid='.$this->a['managed']->uuid)
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $this->a['employee']->uuid)
            ->assertJsonMissing(['cpf' => $this->b['employee']->cpf]);
    }

    public function test_user_cannot_list_team_of_other_account(): void
    {
        $this->getJson('/api/v1/team-members?managed_company_uuid='.$this->b['managed']->uuid)
            ->assertNotFound()
            ->assertJsonMissing(['cpf' => $this->b['employee']->cpf]);
    }

    public function test_user_cannot_create_team_member_in_other_account(): void
    {
        $this->postJson('/api/v1/team-members', [
            'managed_company_uuid' => $this->b['managed']->uuid,
            'name' => 'Intruso Ficticio',
            'cpf' => '39053344705',
            'admitted_at' => '2026-02-01',
        ])->assertNotFound();

        $this->assertDatabaseMissing('employees', ['cpf' => '39053344705']);
    }

    public function test_user_cannot_add_link_to_employee_of_other_account(): void
    {
        $before = EmploymentLink::count();

        // Funcionário de B usando a empresa de B.
        $this->postJson('/api/v1/team-members/'.$this->b['employee']->uuid.'/links', [
            'managed_company_uuid' => $this->b['managed']->uuid,
            'admitted_at' => '2020-01-01',
            'terminated_at' => '2020-12-31',
        ])->assertNotFound();

        // Funcionário de B usando a empresa de A (mistura de contas).
        $this->postJson('/api/v1/team-members/'.$this->b['employee']->uuid.'/links', [
            'managed_company_uuid' => $this->a['managed']->uuid,
            'admitted_at' => '2020-01-01',
            'terminated_at' => '2020-12-31',
        ])->assertNotFound();

        $this->assertSame($before, EmploymentLink::count());
    }

    public function test_user_cannot_update_employment_link_of_other_account(): void
    {
        $this->patchJson('/api/v1/employment-links/'.$this->b['link']->uuid, [
            'terminated_at' => '2026-03-01',
            'job_title' => 'Alterado indevidamente',
        ])->assertNotFound();

        $link = $this->b['link']->fresh();
        $this->assertNull($link->terminated_at);
        $this->assertNull($link->job_title);
    }

    public function test_company_header_of_other_account_is_forbidden(): void
    {
        $this->withHeader('X-Company-Id', (string) $this->b['company']->id)
            ->getJson('/api/v1/team-members?managed_company_uuid='.$this->b['managed']->uuid)
            ->assertForbidden();
    }

    public function test_same_cpf_in_two_accounts_remains_separate_people(): void
    {
        // O CPF identifica o trabalhador DENTRO da conta; outra conta tem cadastro próprio.
        $this->postJson('/api/v1/team-members', [
            'managed_company_uuid' => $this->a['managed']->uuid,
            'name' => 'Nome Diferente Ficticio',
            'cpf' => $this->b['employee']->cpf,
            'admitted_at' => '2026-02-01',
        ])->assertCreated();

        $this->assertSame(2, Employee::where('cpf', $this->b['employee']->cpf)->count());
        $this->assertSame('Colaborador Ficticio B', $this->b['employee']->fresh()->name);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/team-members?managed_company_uuid='.$this->a['managed']->uuid)
            ->assertUnauthorized();
    }
}
