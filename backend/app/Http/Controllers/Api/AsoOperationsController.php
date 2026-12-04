<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Aso;
use App\Models\EmploymentLink;
use App\Models\ManagedCompany;
use App\Services\ActivityLogger;
use App\Services\AsoMonitoringService;
use App\Services\AsoCancellationService;
use App\Services\Esocial\EsocialPermissions;
use App\Models\EsocialEvent;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AsoOperationsController extends Controller
{
    private function tenant(): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)
            ->where('user_id', auth()->id())->exists(), 403);
        return $id;
    }

    private function company(ManagedCompany $managedCompany): ManagedCompany
    {
        abort_unless($managedCompany->company_id === $this->tenant(), 404);
        return $managedCompany;
    }

    public function report(AsoMonitoringService $monitor)
    {
        return response()->json($monitor->report($this->tenant()));
    }

    public function index(ManagedCompany $managedCompany, EmploymentLink $employmentLink)
    {
        $company = $this->company($managedCompany);
        abort_unless($employmentLink->company_id === $this->tenant()
            && $employmentLink->managed_company_id === $company->id, 404);
        $page = Aso::where('company_id', $this->tenant())
            ->where('employment_link_id', $employmentLink->id)
            ->with('exams')
            ->orderByDesc('performed_at')->paginate(30);
        // Acréscimo (PR 2): resumo de prontidão do S-2220. Campos existentes inalterados.
        // PR 2.1: vínculo, colaborador e empresa são os mesmos para toda a página -> carregados uma vez.
        $employmentLink->loadMissing('employee');
        $readiness = app(AsoS2220ReadinessService::class);
        $readiness->warmProcedureCodes($page->getCollection()->flatMap(fn (Aso $a) => $a->exams->pluck('procedure_code')));
        // PR 7: avaliação do cancelamento lógico por ASO (eventos carregados de uma vez para a página).
        $cancellation = app(AsoCancellationService::class);
        $canCancel = app(EsocialPermissions::class)->allows(auth()->id(), $this->tenant(), EsocialPermissions::CANCEL_ASO);
        $eventsByAso = EsocialEvent::whereIn('aso_id', $page->getCollection()->pluck('id'))->get(['id', 'uuid', 'event_id', 'status', 'aso_id'])->groupBy('aso_id');
        $page->getCollection()->each(function (Aso $aso) use ($readiness, $employmentLink, $company, $cancellation, $canCancel, $eventsByAso) {
            $aso->setRelation('employmentLink', $employmentLink)->setRelation('managedCompany', $company);
            $aso->setAttribute('s2220', $readiness->summary($aso));
            $assessment = $cancellation->assess($aso, $eventsByAso->get($aso->id, collect()));
            $aso->setAttribute('cancellation', $canCancel ? $assessment
                : ['allowed' => false, 'code' => 'not_permitted', 'message' => 'Somente responsáveis pela conta podem cancelar ASOs.', 'requires_portal_acknowledgement' => false]);
            // Não expor relações carregadas para o cálculo: a resposta mantém o formato anterior.
            $aso->setRelations([]);
        });

        return response()->json($page);
    }

    public function store(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, ActivityLogger $logger)
    {
        $company = $this->company($managedCompany);
        abort_unless($employmentLink->company_id === $this->tenant()
            && $employmentLink->managed_company_id === $company->id, 404);
        $data = $request->validate([
            'exam_type' => ['required', Rule::in(Aso::EXAM_TYPES)],
            'performed_at' => ['required','date_format:Y-m-d','before_or_equal:today'],
            'next_due_at' => ['nullable','date_format:Y-m-d','after:performed_at'],
            'esocial_submitted' => ['required','boolean'],
            'esocial_submitted_at' => ['nullable','date'],
            'receipt_number' => ['nullable','string','max:255'],
            'notes' => ['nullable','string','max:3000'],
        ]);
        if ($data['exam_type'] === 'demissional' && !empty($data['next_due_at'])) {
            throw ValidationException::withMessages(['next_due_at' => 'ASO demissional não gera vencimento periódico.']);
        }
        // Monitoração pontual (tpExameOcup 4) não substitui o periódico: vencimento opcional.
        if (! in_array($data['exam_type'], Aso::TYPES_WITHOUT_REQUIRED_DUE, true) && empty($data['next_due_at'])) {
            throw ValidationException::withMessages(['next_due_at' => 'Informe o próximo vencimento conforme PCMSO.']);
        }
        if (!$data['esocial_submitted'] && (!empty($data['receipt_number']) || !empty($data['esocial_submitted_at']))) {
            throw ValidationException::withMessages(['esocial_submitted' => 'Não informe transmissão ou recibo quando não enviado.']);
        }
        if ($data['esocial_submitted'] && empty($data['esocial_submitted_at'])) {
            $data['esocial_submitted_at'] = now();
        }
        $aso = Aso::create([...$data, 'company_id' => $this->tenant(),
            'managed_company_id' => $company->id, 'employment_link_id' => $employmentLink->id,
            'created_by' => auth()->id()]);
        $logger->log('aso.created', $aso, newValues: $aso->toArray(), companyId: $this->tenant());
        return response()->json(['aso' => $aso, 'message' => 'ASO registrado.'], 201);
    }
}
