<?php

namespace App\Services\Esocial\S2220;

use App\Models\Aso;
use App\Services\Esocial\Exceptions\EsocialValidationException;
use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Exceptions\XsdValidationException;
use App\Services\Esocial\Support\ValidationError;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Avalia se um ASO tem os dados necessários para gerar o XML do S-2220.
 *
 * Camadas (todas LOCAIS, sem acesso ao eSocial):
 *   1. S.A.E   — coerência do tenant, natureza jurídica, códigos nas Tabelas 27/01;
 *   2. leiaute — S2220InputMapper (obrigatoriedade, formatos, regras condicionais);
 *   3. XSD     — geração de teste + validação no evtMonit.xsd (modo pré-assinatura).
 * Não grava nada, não gera recibo e não altera a situação de lançamento do ASO.
 *
 * `remote_checks` lista o que só o eSocial pode confirmar; sempre "não verificado" aqui.
 */
final class AsoS2220ReadinessService
{
    public const READY = 'ready';
    public const INCOMPLETE = 'incomplete';
    public const BLOCKED = 'blocked';

    public function __construct(
        private readonly AsoS2220InputBuilder $builder,
        private readonly S2220InputMapper $mapper,
        private readonly S2220XmlGenerator $generator,
    ) {
    }

    /**
     * @param bool $checkXml false nas listagens: pula a geração de teste + XSD (custo dominante, ~10 ms por ASO).
     *                       O painel de detalhe e qualquer geração real sempre validam o XSD.
     */
    public function evaluate(Aso $aso, ?DateTimeInterface $now = null, bool $checkXml = true): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone((string) config('esocial.timezone', 'America/Sao_Paulo')));
        $built = $this->builder->build($aso);
        $issues = $built->issues;
        $blockers = $built->blockers;

        if ($aso->esocial_submitted === true) {
            $blockers[] = ['code' => 'declared_as_submitted', 'message' => 'ASO registrado como já lançado no eSocial. Um novo envio duplicaria o evento; o S.A.E não gera XML para ele.'];
        }

        $xmlChecked = false;
        if (! $this->hasBlocker($built->blockers, 'tenant_mismatch')) {
            try {
                $this->mapper->map($built->input, $now);
            } catch (EsocialValidationException $e) {
                $taken = array_column($issues, 'field');
                $natureIssue = in_array('managed_company.legal_nature_code', $taken, true);
                foreach ($e->errors() as $error) {
                    // nrInsc ausente é consequência direta da natureza jurídica pendente: não duplicar.
                    if ($natureIssue && str_starts_with($error->field, 'ideEmpregador')) {
                        continue;
                    }
                    $issue = $this->translate($error, $built->examUuids);
                    if (! in_array($issue['field'], $taken, true)) {
                        $issues[] = $issue;
                        $taken[] = $issue['field'];
                    }
                }
            }

            if ($issues === [] && $checkXml) {
                try {
                    // Geração de teste: valida a estrutura local do XML. O XML não é guardado.
                    $this->generator->generate($built->input, $now, 1);
                    $xmlChecked = true;
                } catch (XsdValidationException $e) {
                    foreach ($e->errors() as $err) {
                        $issues[] = ['field' => 'xml', 'label' => 'Estrutura do XML', 'code' => 'xsd_error', 'message' => $err['message'],
                            'kind' => 'invalid', 'source' => 'xsd', 'fix_in' => 'system', 'layout_path' => null];
                    }
                } catch (XsdSchemaNotFoundException $e) {
                    $blockers[] = ['code' => 'xsd_missing', 'message' => $e->getMessage()];
                } catch (EsocialValidationException) {
                    // Já coberto pelo mapper acima.
                }
            }
        }

        $status = $blockers !== [] ? self::BLOCKED : ($issues === [] ? self::READY : self::INCOMPLETE);

        return [
            'status' => $status,
            'ready_for_xml' => $status === self::READY,
            // null = não verificado nesta chamada (listagem); true/false = resultado da validação XSD.
            'xml_structure_valid' => $checkXml ? $xmlChecked : null,
            'summary' => [
                'missing' => count(array_filter($issues, fn ($i) => $i['kind'] === 'missing')),
                'invalid' => count(array_filter($issues, fn ($i) => $i['kind'] === 'invalid')),
                'blockers' => count($blockers),
            ],
            'issues' => array_values($issues),
            'blockers' => array_values($blockers),
            'remote_checks' => self::remoteChecks(),
            'layout_version' => config('esocial.layout_version'),
            'schema_package' => config('esocial.schema_package'),
            'environment' => (int) config('esocial.environment'),
        ];
    }

    /** Pré-carrega códigos da Tabela 27 de uma listagem inteira (uma consulta). */
    public function warmProcedureCodes(iterable $codes): void
    {
        $this->builder->warmProcedureCodes($codes);
    }

    /** Resumo leve para listagens. */
    public function summary(Aso $aso): array
    {
        $r = $this->evaluate($aso, checkXml: false);

        return ['status' => $r['status'], 'missing' => $r['summary']['missing'], 'invalid' => $r['summary']['invalid'],
            'blockers' => $r['summary']['blockers'], 'xml_checked' => false];
    }

    /** Verificações que dependem do eSocial e NÃO são feitas localmente. */
    public static function remoteChecks(): array
    {
        $items = [
            'employer_s1000' => 'Empregador com S-1000 aceito no ambiente e nrInsc igual ao informado no S-1000.',
            'link_s2200_s2300' => 'Vínculo informado em S-2200/S-2300 (ou S-2190) com a mesma matrícula ou categoria.',
            'obligation_start' => 'Data do ASO igual ou posterior ao início da obrigatoriedade do S-2220 para o empregador.',
            'admissional_order' => 'Exame admissional: inexistência de outro S-2220 do contrato com data de ASO anterior.',
            'deadline_rules' => 'Prazo de envio e regras de eventos extemporâneos, fechamento e CAT com óbito.',
            'worker_abroad' => 'Endereço do trabalhador no exterior (dispensaria CRM do médico): não armazenado no S.A.E.',
            'transmitter_authorization' => 'Certificado digital e procuração do transmissor (etapa futura).',
        ];

        return array_map(fn ($code, $text) => ['code' => $code, 'description' => $text, 'status' => 'not_verified'], array_keys($items), $items);
    }

    private function hasBlocker(array $blockers, string $code): bool
    {
        return in_array($code, array_column($blockers, 'code'), true);
    }

    /** Converte o caminho do leiaute no campo correspondente do S.A.E. */
    private function translate(ValidationError $error, array $examUuids): array
    {
        $path = $error->field;
        $extra = [];
        [$field, $label, $fixIn] = match (true) {
            str_starts_with($path, 'ideEvento') => ['system.event', 'Identificação do evento', 'system'],
            str_starts_with($path, 'ideEmpregador') => ['managed_company.cnpj', 'CNPJ / natureza jurídica do empregador', 'managed_company'],
            $path === 'ideVinculo.cpfTrab' => ['employee.cpf', 'CPF do colaborador', 'employment_link'],
            $path === 'ideVinculo.codCateg' => ['employment_link.worker_category_code', 'Categoria do trabalhador (Tabela 01)', 'employment_link'],
            str_starts_with($path, 'ideVinculo') => ['employment_link.registration', 'Matrícula do vínculo', 'employment_link'],
            $path === 'exMedOcup.tpExameOcup' => ['aso.exam_type', 'Tipo de exame', 'aso'],
            $path === 'exMedOcup.aso.dtAso' => ['aso.performed_at', 'Data do ASO', 'aso'],
            $path === 'exMedOcup.aso.resAso' => ['aso.aso_result', 'Resultado do ASO', 'aso'],
            $path === 'exMedOcup.aso.medico.nrCRM' => ['aso.examining_physician_crm', 'CRM do médico emitente', 'aso'],
            $path === 'exMedOcup.aso.medico.ufCRM' => ['aso.examining_physician_uf', 'UF do CRM do médico emitente', 'aso'],
            str_starts_with($path, 'exMedOcup.aso.medico') => ['aso.examining_physician_name', 'Nome do médico emitente', 'aso'],
            str_starts_with($path, 'exMedOcup.respMonit') => $this->respMonitField($path),
            (bool) preg_match('/^exMedOcup\.aso\.exame\.(\d+)(?:\.(\w+))?$/', $path, $m) => $this->examField($m, $examUuids, $extra),
            str_starts_with($path, 'exMedOcup.aso.exame') => ['aso.exams', 'Exames realizados', 'aso'],
            $path === 'contexto.dataAdmissao' => ['employment_link.admitted_at', 'Data de admissão do vínculo', 'employment_link'],
            default => ['system.'.$path, $path, 'system'],
        };

        return ['field' => $field, 'label' => $label, 'code' => $error->code, 'message' => $error->message,
            'kind' => in_array($error->code, [ValidationError::REQUIRED, ValidationError::CONDITIONAL_REQUIRED], true) ? 'missing' : 'invalid',
            'source' => 'layout', 'fix_in' => $fixIn, 'layout_path' => $path, ...$extra];
    }

    private function respMonitField(string $path): array
    {
        $map = ['nmResp' => ['name', 'Nome do médico responsável pelo PCMSO'], 'nrCRM' => ['crm', 'CRM do médico responsável pelo PCMSO'],
            'ufCRM' => ['uf', 'UF do CRM do médico responsável pelo PCMSO'], 'cpfResp' => ['cpf', 'CPF do médico responsável pelo PCMSO']];
        [$suffix, $label] = $map[substr($path, strrpos($path, '.') + 1)] ?? ['name', 'Médico responsável pelo PCMSO'];

        return ['managed_company.pcmso_physician_'.$suffix, $label, 'managed_company'];
    }

    private function examField(array $m, array $examUuids, array &$extra): array
    {
        $index = (int) $m[1];
        $map = ['dtExm' => ['exam_date', 'data'], 'procRealizado' => ['procedure_code', 'procedimento'], 'obsProc' => ['observation', 'observação'],
            'ordExame' => ['exam_order', 'ordem'], 'indResult' => ['result_indication', 'indicação de resultado']];
        $extra = ['exam_uuid' => $examUuids[$index] ?? null];
        if (! isset($m[2]) || ! isset($map[$m[2]])) {
            return ["aso.exams.$index", 'Exame '.($index + 1), 'aso'];
        }

        return ["aso.exams.$index.".$map[$m[2]][0], 'Exame '.($index + 1).': '.$map[$m[2]][1], 'aso'];
    }
}
