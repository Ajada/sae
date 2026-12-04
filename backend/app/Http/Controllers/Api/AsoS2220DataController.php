<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Aso;
use App\Models\AsoExam;
use App\Models\EmploymentLink;
use App\Models\ManagedCompany;
use App\Services\ActivityLogger;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use App\Services\Esocial\S2220\S2220InputMapper;
use App\Services\Esocial\Signature\S2220SigningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dados complementares do S-2220 de um ASO (resultado, médico emitente e exames realizados)
 * e avaliação de prontidão. Não gera XML persistido, não transmite e NÃO altera a situação
 * de lançamento no eSocial (esocial_submitted / receipt_number).
 */
class AsoS2220DataController extends Controller
{
    private function tenant(): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)
            ->where('user_id', auth()->id())->exists(), 403);

        return $id;
    }

    /** Garante que empresa, vínculo e ASO pertencem ao tenant e entre si. */
    private function scope(ManagedCompany $company, EmploymentLink $link, Aso $aso): void
    {
        $tenant = $this->tenant();
        abort_unless($company->company_id === $tenant
            && $link->company_id === $tenant && $link->managed_company_id === $company->id
            && $aso->company_id === $tenant && $aso->managed_company_id === $company->id
            && $aso->employment_link_id === $link->id, 404);
    }

    public function show(ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, AsoS2220ReadinessService $readiness)
    {
        $this->scope($managedCompany, $employmentLink, $aso);

        return response()->json($this->payload($managedCompany, $employmentLink, $aso->fresh(), $readiness));
    }

    /**
     * PR 4: conferência LOCAL da assinatura (gera, assina em memória e verifica). Não transmite, não grava o XML,
     * não altera a situação de lançamento do ASO e NÃO devolve o XML assinado (dados pessoais e clínicos).
     */
    public function signatureCheck(ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, S2220SigningService $signing)
    {
        $this->scope($managedCompany, $employmentLink, $aso);

        return response()->json($signing->check($aso->fresh(), auth()->id()));
    }

    public function update(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso,
        AsoS2220ReadinessService $readiness, ActivityLogger $logger)
    {
        $this->scope($managedCompany, $employmentLink, $aso);

        if (is_string($request->input('examining_physician_uf'))) {
            $request->merge(['examining_physician_uf' => strtoupper(trim($request->input('examining_physician_uf')))]);
        }
        $data = $request->validate([
            'aso_result' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'examining_physician_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:70'],
            'examining_physician_crm' => ['sometimes', 'nullable', 'string', 'max:10'],
            'examining_physician_uf' => ['sometimes', 'nullable', Rule::in(S2220InputMapper::UFS)],
            'exams' => ['sometimes', 'array', 'max:99'],
            'exams.*.uuid' => ['nullable', 'uuid'],
            'exams.*.exam_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'exams.*.procedure_code' => ['required', 'string', 'regex:/^\d{4}$/', Rule::exists('esocial_procedures', 'code')],
            'exams.*.observation' => ['nullable', 'string', 'max:999'],
            'exams.*.exam_order' => ['nullable', 'integer', Rule::in([1, 2])],
            'exams.*.result_indication' => ['nullable', 'integer', Rule::in([1, 2, 3, 4])],
        ], [
            'exams.*.procedure_code.exists' => 'Código de procedimento inexistente na Tabela 27 do eSocial.',
            'exams.*.procedure_code.regex' => 'O código de procedimento deve ter 4 dígitos.',
        ]);

        if (array_key_exists('exams', $data)) {
            $seen = [];
            foreach ($data['exams'] as $i => $exam) {
                $key = $exam['exam_date'].'|'.$exam['procedure_code'];
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(["exams.$i.procedure_code" => 'Exame repetido: mesma data e procedimento.']);
                }
                $seen[$key] = true;
            }
        }

        $counts = DB::transaction(function () use ($aso, $data) {
            $locked = Aso::whereKey($aso->id)->lockForUpdate()->firstOrFail();
            $fields = array_intersect_key($data, array_flip(['aso_result', 'examining_physician_name', 'examining_physician_crm', 'examining_physician_uf']));
            $fields = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $fields);
            $locked->fill($fields);
            $changed = array_keys($locked->getDirty());
            $locked->save();

            $created = $updated = $removed = 0;
            if (array_key_exists('exams', $data)) {
                $current = AsoExam::where('aso_id', $locked->id)->get()->keyBy('uuid');
                $keep = [];
                foreach ($data['exams'] as $i => $item) {
                    $values = [
                        'exam_date' => $item['exam_date'],
                        'procedure_code' => $item['procedure_code'],
                        'observation' => isset($item['observation']) && trim((string) $item['observation']) !== '' ? trim($item['observation']) : null,
                        'exam_order' => $item['exam_order'] ?? null,
                        'result_indication' => $item['result_indication'] ?? null,
                    ];
                    $uuid = $item['uuid'] ?? null;
                    if ($uuid !== null) {
                        $exam = $current->get($uuid);
                        if (! $exam) {
                            throw ValidationException::withMessages(["exams.$i.uuid" => 'Exame não pertence a este ASO.']);
                        }
                        $exam->fill($values);
                        if ($exam->isDirty()) {
                            $exam->save();
                            $updated++;
                        }
                        $keep[] = $uuid;
                    } else {
                        AsoExam::create([...$values, 'company_id' => $locked->company_id, 'aso_id' => $locked->id, 'created_by' => auth()->id()]);
                        $created++;
                    }
                }
                foreach ($current as $uuid => $exam) {
                    if (! in_array($uuid, $keep, true)) {
                        $exam->delete(); // exclusão lógica: o registro permanece no banco
                        $removed++;
                    }
                }
            }

            return compact('changed', 'created', 'updated', 'removed');
        }, 3);

        // Auditoria sem dados clínicos ou pessoais: somente nomes de campos e contagens.
        $logger->log('aso.s2220_data.updated', $aso, newValues: [
            'fields_changed' => $counts['changed'],
            'exams_created' => $counts['created'],
            'exams_updated' => $counts['updated'],
            'exams_removed' => $counts['removed'],
        ], companyId: $this->tenant());

        return response()->json([
            'message' => 'Dados do S-2220 atualizados.',
            ...$this->payload($managedCompany, $employmentLink, $aso->fresh(), $readiness),
        ]);
    }

    private function payload(ManagedCompany $company, EmploymentLink $link, Aso $aso, AsoS2220ReadinessService $readiness): array
    {
        $aso->load('exams');
        $nature = $company->legal_nature_code;

        return [
            'aso' => [
                'uuid' => $aso->uuid,
                'exam_type' => $aso->exam_type,
                'performed_at' => $aso->performed_at?->format('Y-m-d'),
                'aso_result' => $aso->aso_result,
                'examining_physician_name' => $aso->examining_physician_name,
                'examining_physician_crm' => $aso->examining_physician_crm,
                'examining_physician_uf' => $aso->examining_physician_uf,
                'esocial_submitted' => $aso->esocial_submitted,
            ],
            'exams' => $aso->exams->map(fn (AsoExam $e) => [
                'uuid' => $e->uuid,
                'exam_date' => $e->exam_date?->format('Y-m-d'),
                'procedure_code' => $e->procedure_code,
                'observation' => $e->observation,
                'exam_order' => $e->exam_order,
                'result_indication' => $e->result_indication,
            ])->values(),
            'employment_link' => [
                'uuid' => $link->uuid,
                'registration' => $link->registration,
                'registration_length' => $link->registration === null ? 0 : mb_strlen($link->registration),
                'worker_category_code' => $link->worker_category_code,
                'admitted_at' => $link->admitted_at?->format('Y-m-d'),
            ],
            'employer' => [
                'legal_nature_code' => $nature,
                'esocial_inscription' => $nature === null ? null
                    : (in_array($nature, ManagedCompany::FULL_CNPJ_LEGAL_NATURES, true) ? 'cnpj_completo' : 'cnpj_base'),
                'pcmso_physician_name' => $company->pcmso_physician_name,
                'pcmso_physician_crm' => $company->pcmso_physician_crm,
                'pcmso_physician_uf' => $company->pcmso_physician_uf,
            ],
            'readiness' => $readiness->evaluate($aso),
        ];
    }
}
