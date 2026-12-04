<?php

namespace App\Services\Esocial\S2220;

use App\Models\Aso;
use App\Models\EsocialProcedure;
use App\Models\EsocialWorkerCategory;
use App\Models\ManagedCompany;
use App\Services\Esocial\S2220\Enums\TipoExameOcupacional;
use App\Services\Esocial\Support\Ambiente;

/**
 * Transforma os registros persistidos do S.A.E (ASO, exames, vínculo, colaborador e
 * empresa gerenciada) na entrada esperada pelo S2220InputMapper / S2220XmlGenerator.
 *
 * Regras:
 *  - NUNCA inventa valores: dado ausente fica ausente na entrada (o mapper o reporta);
 *  - verifica a coerência do tenant entre ASO, vínculo, colaborador e empresa;
 *  - verifica a existência dos códigos nas tabelas oficiais (27 e 01), que o mapper não conhece;
 *  - deriva ideEmpregador/nrInsc da natureza jurídica (base de 8 posições ou CNPJ completo).
 */
final class AsoS2220InputBuilder
{
    /** Cache por instância (uma requisição): evita repetir consultas às tabelas de referência. */
    private ?bool $proceduresLoaded = null;
    /** @var array<string, bool> */
    private array $procedureCodes = [];
    /** @var array<string, bool> */
    private array $categoryCodes = [];

    /** Pré-carrega, numa única consulta, os códigos de procedimento de vários ASOs (listagens). */
    public function warmProcedureCodes(iterable $codes): void
    {
        $pending = array_values(array_diff(array_unique(is_array($codes) ? $codes : iterator_to_array($codes)), array_keys($this->procedureCodes)));
        if ($pending === []) {
            return;
        }
        $found = EsocialProcedure::whereIn('code', $pending)->pluck('code')->all();
        foreach ($pending as $code) {
            $this->procedureCodes[$code] = in_array($code, $found, true);
        }
    }

    private function proceduresLoaded(): bool
    {
        return $this->proceduresLoaded ??= EsocialProcedure::query()->exists();
    }

    private function categoryExists(string $code): bool
    {
        return $this->categoryCodes[$code] ??= EsocialWorkerCategory::where('code', $code)->exists();
    }

    public function build(Aso $aso): AsoS2220Input
    {
        $aso->loadMissing(['employmentLink.employee', 'managedCompany', 'exams']);
        $link = $aso->employmentLink;
        $company = $aso->managedCompany;
        $employee = $link?->employee;

        $issues = [];
        $blockers = [];

        $consistent = $link && $company && $employee
            && $link->company_id === $aso->company_id
            && $company->company_id === $aso->company_id
            && $employee->company_id === $aso->company_id
            && $link->managed_company_id === $company->id
            && $aso->managed_company_id === $company->id;
        if (! $consistent) {
            $blockers[] = ['code' => 'tenant_mismatch', 'message' => 'ASO, vínculo, colaborador e empresa não pertencem ao mesmo contexto. Geração bloqueada.'];

            return new AsoS2220Input([], [], $blockers, []);
        }

        // ------------------------------------------------ ideEvento
        $input = [];
        $input['ideEvento'] = [
            'indRetif' => 1,
            'tpAmb' => (int) config('esocial.environment', Ambiente::ProducaoRestrita->value),
        ];

        // ------------------------------------------------ ideEmpregador (tpInsc = 1: empresa gerenciada sempre tem CNPJ)
        $employer = ['tpInsc' => 1];
        $nature = $company->legal_nature_code;
        if ($nature === null || $nature === '') {
            $issues[] = $this->issue('managed_company.legal_nature_code', 'Natureza jurídica do empregador', 'required',
                'Informe a natureza jurídica para definir o número de inscrição (CNPJ base ou completo) igual ao do S-1000.', 'managed_company');
        } elseif (! preg_match('/^\d{4}$/', $nature)) {
            $issues[] = $this->issue('managed_company.legal_nature_code', 'Natureza jurídica do empregador', 'invalid_format',
                'Natureza jurídica deve ter 4 dígitos.', 'managed_company');
        } else {
            $employer['nrInsc'] = in_array($nature, ManagedCompany::FULL_CNPJ_LEGAL_NATURES, true)
                ? $company->cnpj
                : substr((string) $company->cnpj, 0, 8);
        }
        $input['ideEmpregador'] = $employer;

        // ------------------------------------------------ ideVinculo
        $vinculo = ['cpfTrab' => $employee->cpf];
        $registration = $link->registration;
        if ($registration !== null && trim($registration) !== '') {
            $vinculo['matricula'] = $registration;
        } elseif ($link->worker_category_code !== null && $link->worker_category_code !== '') {
            $vinculo['codCateg'] = $link->worker_category_code;
            if (! $this->categoryExists($link->worker_category_code)) {
                $issues[] = $this->issue('employment_link.worker_category_code', 'Categoria do trabalhador (Tabela 01)', 'unknown_code',
                    'Código de categoria inexistente na Tabela 01 do eSocial.', 'employment_link');
            }
        }
        $input['ideVinculo'] = $vinculo;

        // ------------------------------------------------ exMedOcup
        $type = TipoExameOcupacional::fromSaeExamType((string) $aso->exam_type);
        if ($type === null) {
            $issues[] = $this->issue('aso.exam_type', 'Tipo de exame', 'invalid_value', 'Tipo de exame sem correspondência no S-2220.', 'aso');
        }

        $asoGroup = ['dtAso' => $aso->performed_at?->format('Y-m-d')];
        if ($aso->aso_result !== null) {
            $asoGroup['resAso'] = (int) $aso->aso_result;
        }

        $exams = $aso->exams->values();
        $examUuids = [];
        $asoGroup['exame'] = [];
        $this->warmProcedureCodes($exams->pluck('procedure_code')->all());
        if (! $this->proceduresLoaded()) {
            $blockers[] = ['code' => 'reference_table_missing', 'message' => 'Tabela 27 do eSocial não carregada no sistema (executar EsocialReferenceTablesSeeder).'];
        }
        foreach ($exams as $i => $exam) {
            $examUuids[$i] = $exam->uuid;
            $item = ['dtExm' => $exam->exam_date?->format('Y-m-d'), 'procRealizado' => $exam->procedure_code];
            if ($exam->observation !== null && $exam->observation !== '') {
                $item['obsProc'] = $exam->observation;
            }
            if ($exam->exam_order !== null) {
                $item['ordExame'] = (int) $exam->exam_order;
            }
            if ($exam->result_indication !== null) {
                $item['indResult'] = (int) $exam->result_indication;
            }
            $asoGroup['exame'][] = $item;

            if (! ($this->procedureCodes[$exam->procedure_code] ?? false)) {
                $issues[] = $this->issue("aso.exams.$i.procedure_code", 'Exame '.($i + 1).': procedimento', 'unknown_code',
                    'Código inexistente na Tabela 27 do eSocial.', 'aso', ['exam_uuid' => $exam->uuid]);
            }
        }

        $medico = array_filter([
            'nmMed' => $aso->examining_physician_name,
            'nrCRM' => $aso->examining_physician_crm,
            'ufCRM' => $aso->examining_physician_uf,
        ], fn ($v) => $v !== null && $v !== '');
        $asoGroup['medico'] = $medico;

        $exMedOcup = ['aso' => $asoGroup];
        if ($type !== null) {
            $exMedOcup['tpExameOcup'] = $type->value;
        }

        // respMonit: grupo opcional; incluído quando a empresa tem algum dado do médico do PCMSO.
        $resp = array_filter([
            'cpfResp' => $company->pcmso_physician_cpf,
            'nmResp' => $company->pcmso_physician_name,
            'nrCRM' => $company->pcmso_physician_crm,
            'ufCRM' => $company->pcmso_physician_uf,
        ], fn ($v) => $v !== null && $v !== '');
        if ($resp !== []) {
            $exMedOcup['respMonit'] = $resp;
        }
        $input['exMedOcup'] = $exMedOcup;

        // Somente para validação (não vai ao XML). O endereço do trabalhador não é armazenado
        // no S.A.E; por isso o CRM do médico emitente é tratado como obrigatório.
        $input['contexto'] = [
            'dataAdmissao' => $link->admitted_at?->format('Y-m-d'),
            'trabalhadorResideExterior' => false,
        ];

        return new AsoS2220Input($input, $issues, $blockers, $examUuids);
    }

    private function issue(string $field, string $label, string $code, string $message, string $fixIn, array $extra = []): array
    {
        return ['field' => $field, 'label' => $label, 'code' => $code, 'message' => $message,
            'kind' => in_array($code, ['required', 'conditional_required'], true) ? 'missing' : 'invalid',
            'source' => 'sae', 'fix_in' => $fixIn, 'layout_path' => null, ...$extra];
    }
}
