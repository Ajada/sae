<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Aso;
use App\Models\EmploymentLink;
use App\Models\EsocialHomologationDeclaration;
use App\Models\ManagedCompany;
use App\Services\ActivityLogger;
use App\Services\Esocial\EsocialPermissions;
use App\Services\Esocial\HomologationReadiness;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Diagnóstico de prontidão para homologação (somente leitura) e declarações de cadastro na produção restrita
 * (PR 8). Restrito aos papéis de esocial.homologation_admin_roles. Nenhuma rota acessa o eSocial.
 */
class HomologationReadinessController extends Controller
{
    private function tenant(ManagedCompany $company, EsocialPermissions $permissions): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)->where('user_id', auth()->id())->exists(), 403);
        abort_unless($company->company_id === $id, 404);
        abort_unless($permissions->allows(auth()->id(), $id, EsocialPermissions::HOMOLOGATION_ADMIN), 403, 'Diagnóstico restrito aos responsáveis pela conta.');

        return $id;
    }

    public function show(Request $request, ManagedCompany $managedCompany, HomologationReadiness $readiness, EsocialPermissions $permissions)
    {
        $tenant = $this->tenant($managedCompany, $permissions);
        $aso = null;
        if ($request->filled('aso')) {
            $aso = Aso::where('uuid', (string) $request->query('aso'))->where('company_id', $tenant)->where('managed_company_id', $managedCompany->id)->first();
            abort_unless($aso, 404);
        }

        return response()->json($readiness->evaluate($managedCompany, $aso));
    }

    public function declare(Request $request, ManagedCompany $managedCompany, EsocialPermissions $permissions, ActivityLogger $logger)
    {
        $tenant = $this->tenant($managedCompany, $permissions);
        $data = $request->validate([
            'kind' => ['required', Rule::in(EsocialHomologationDeclaration::KINDS)],
            'employment_link_uuid' => ['nullable', 'required_if:kind,'.EsocialHomologationDeclaration::LINK, 'string'],
            'note' => ['nullable', 'string', 'max:255'],
            'confirm' => ['required', 'accepted'],
        ]);
        $linkId = null;
        if ($data['kind'] === EsocialHomologationDeclaration::LINK) {
            $link = EmploymentLink::where('uuid', $data['employment_link_uuid'])->where('company_id', $tenant)
                ->where('managed_company_id', $managedCompany->id)->first();
            abort_unless($link, 404);
            $linkId = $link->id;
        }
        $declaration = EsocialHomologationDeclaration::create(['company_id' => $tenant, 'managed_company_id' => $managedCompany->id,
            'employment_link_id' => $linkId, 'kind' => $data['kind'], 'environment' => 2, 'note' => $data['note'] ?? null,
            'declared_by' => auth()->id(), 'declared_at' => now()]);
        $logger->log('esocial.homologation_declared', $declaration, newValues: ['declaration' => $declaration->uuid, 'kind' => $declaration->kind],
            companyId: $tenant, userId: auth()->id());

        return response()->json(['message' => 'Declaração registrada. Ela NÃO é verificada no eSocial.',
            'declaration' => $declaration->load(['declaredBy:id,name', 'employmentLink:id,uuid'])->toPublicArray()], 201);
    }

    public function withdraw(ManagedCompany $managedCompany, EsocialHomologationDeclaration $declaration, EsocialPermissions $permissions, ActivityLogger $logger)
    {
        $tenant = $this->tenant($managedCompany, $permissions);
        abort_unless($declaration->company_id === $tenant && $declaration->managed_company_id === $managedCompany->id, 404);
        if (! $declaration->withdrawn_at) {
            $declaration->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => auth()->id()])->save();
            $logger->log('esocial.homologation_declaration_withdrawn', $declaration, newValues: ['declaration' => $declaration->uuid],
                companyId: $tenant, userId: auth()->id());
        }

        return response()->json(['message' => 'Declaração retirada.']);
    }
}
