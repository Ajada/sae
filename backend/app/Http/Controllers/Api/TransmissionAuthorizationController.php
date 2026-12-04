<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesAccountAccess;
use App\Http\Controllers\Controller;
use App\Models\DigitalCertificate;
use App\Models\ManagedCompany;
use App\Models\TransmissionAuthorization;
use App\Services\Credentials\Exceptions\CredentialException;
use App\Services\Credentials\TransmissionAuthorizationService;
use App\Services\Credentials\TransmissionCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Autorizações de transmissão (próprio empregador ou representação) e prontidão por empresa. */
class TransmissionAuthorizationController extends Controller
{
    use ResolvesAccountAccess;

    private function scoped(TransmissionAuthorization $authorization): TransmissionAuthorization
    {
        abort_unless($authorization->company_id === $this->tenant(), 404);

        return $authorization;
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant();
        $companyUuid = $request->query('managed_company_uuid');
        $items = TransmissionAuthorization::with(['managedCompany', 'certificate'])->where('company_id', $tenant)
            ->when($companyUuid, fn ($q) => $q->whereHas('managedCompany', fn ($m) => $m->where('uuid', $companyUuid)->where('company_id', $tenant)))
            ->orderByRaw("CASE status WHEN 'active' THEN 0 ELSE 1 END")->orderByDesc('id')->get();

        return response()->json(['data' => $items->map->toPublicArray()->values(), 'can_manage' => $this->canManageCredentials()]);
    }

    public function store(Request $request, TransmissionAuthorizationService $service)
    {
        $tenant = $this->tenant();
        $this->ensureCredentialManager();
        $data = $request->validate([
            'managed_company_uuid' => ['required', 'uuid'],
            'certificate_uuid' => ['required', 'uuid'],
            'usage_type' => ['required', Rule::in([TransmissionAuthorization::OWN, TransmissionAuthorization::REPRESENTATION])],
            'authorization_kind' => ['exclude_unless:usage_type,representation', 'required', Rule::in(TransmissionAuthorization::KINDS)],
            'authorization_reference' => ['exclude_unless:usage_type,representation', 'required', 'string', 'min:3', 'max:120'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'declared' => ['sometimes', 'boolean'],
        ]);

        // Busca restrita à conta: uuid de outra conta resulta em 404, sem revelar existência.
        $company = ManagedCompany::where('uuid', $data['managed_company_uuid'])->where('company_id', $tenant)->firstOrFail();
        $certificate = DigitalCertificate::where('uuid', $data['certificate_uuid'])->where('company_id', $tenant)->firstOrFail();

        try {
            $authorization = $service->create($company, $certificate, $data, auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Autorização registrada. Isto não é validação do eSocial.',
            'authorization' => $authorization->load(['managedCompany', 'certificate'])->toPublicArray()], 201);
    }

    public function validateAuthorization(Request $request, TransmissionAuthorization $authorization, TransmissionAuthorizationService $service)
    {
        $authorization = $this->scoped($authorization);
        $this->ensureCredentialManager();
        $data = $request->validate(['validation_method' => ['required', 'string', 'min:10', 'max:255']], [
            'validation_method.min' => 'Descreva como a procuração foi conferida (fonte, data e responsável).',
        ]);

        try {
            $service->validate($authorization, $data['validation_method'], auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Procuração registrada como conferida por gestor. A validação oficial ocorrerá somente no eSocial.', 'authorization' => $authorization->load(['managedCompany', 'certificate'])->toPublicArray()]);
    }

    public function revoke(Request $request, TransmissionAuthorization $authorization, TransmissionAuthorizationService $service)
    {
        $authorization = $this->scoped($authorization);
        $this->ensureCredentialManager();
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);

        try {
            $service->revoke($authorization, $data['reason'], auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Autorização revogada.', 'authorization' => $authorization->load(['managedCompany', 'certificate'])->toPublicArray()]);
    }

    /** Situação de cada empresa gerenciada ativa: existe credencial utilizável para transmissão futura? */
    public function overview(TransmissionCredentialResolver $resolver)
    {
        $companies = ManagedCompany::where('company_id', $this->tenant())->where('is_active', true)->orderBy('corporate_name')->get();

        return response()->json(['data' => $companies->map(function (ManagedCompany $company) use ($resolver) {
            $r = $resolver->resolve($company);

            return [
                'managed_company' => ['uuid' => $company->uuid, 'name' => $company->trade_name ?: $company->corporate_name, 'cnpj' => $company->cnpj],
                'usable' => $r['usable'],
                // PR 3.1: "pré-requisitos locais atendidos" NÃO é confirmação do governo.
                'local_prerequisites_met' => $r['usable'],
                'official_validation' => 'not_performed',
                'local_check' => $r['authorization']?->localCheck(),
                'certificate' => $r['certificate'] ? ['uuid' => $r['certificate']->uuid, 'label' => $r['certificate']->label,
                    'effective_status' => $r['certificate']->effectiveStatus()] : null,
                'authorization' => $r['authorization']?->uuid,
                'usage_type' => $r['authorization']?->usage_type,
                'reasons' => $r['reasons'],
            ];
        })->values()]);
    }
}
