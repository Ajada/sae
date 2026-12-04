<?php

namespace Tests\Concerns;

use App\Models\Aso;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmploymentLink;
use App\Models\ManagedCompany;
use App\Models\User;

/**
 * Cria dados FICTÍCIOS por conta assinante (tenant) para testes de isolamento.
 * CPFs e CNPJs abaixo são números de teste válidos apenas no dígito verificador.
 */
trait BuildsTenantFixtures
{
    /**
     * @return array{user: User, company: Company, managed: ManagedCompany, employee: Employee, link: EmploymentLink, aso: Aso}
     */
    protected function makeTenant(string $label, string $cnpj, string $cpf): array
    {
        $company = Company::create(['name' => "Conta {$label}"]);

        $user = User::factory()->create(['current_company_id' => $company->id]);
        $user->companies()->attach($company->id, ['role' => 'owner', 'is_owner' => true]);

        $managed = ManagedCompany::create([
            'company_id' => $company->id,
            'corporate_name' => "Cliente Ficticio {$label} LTDA",
            'cnpj' => $cnpj,
            'risk_grade' => 2,
        ]);

        $employee = Employee::create([
            'company_id' => $company->id,
            'name' => "Colaborador Ficticio {$label}",
            'cpf' => $cpf,
        ]);

        $link = EmploymentLink::create([
            'company_id' => $company->id,
            'managed_company_id' => $managed->id,
            'employee_id' => $employee->id,
            'registration' => "MAT-{$label}",
            'admitted_at' => '2025-01-10',
        ]);

        $aso = Aso::create([
            'company_id' => $company->id,
            'managed_company_id' => $managed->id,
            'employment_link_id' => $link->id,
            'exam_type' => 'periodico',
            'performed_at' => '2026-01-15',
            'next_due_at' => '2027-01-15',
            'esocial_submitted' => false,
        ]);

        return compact('user', 'company', 'managed', 'employee', 'link', 'aso');
    }
}
