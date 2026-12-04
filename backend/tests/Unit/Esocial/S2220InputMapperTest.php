<?php

namespace Tests\Unit\Esocial;

use App\Services\Esocial\Exceptions\EsocialValidationException;
use App\Services\Esocial\S2220\S2220InputMapper;
use App\Services\Esocial\Support\ValidationError as E;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\S2220Fixtures;
use Tests\TestCase;

class S2220InputMapperTest extends TestCase
{
    use S2220Fixtures;

    private function errorsFor(array $input): EsocialValidationException
    {
        try {
            (new S2220InputMapper)->map($input, $this->now());
        } catch (EsocialValidationException $e) {
            return $e;
        }
        $this->fail('Deveria lançar EsocialValidationException.');
    }

    public function test_valid_input_maps_without_errors(): void
    {
        $event = (new S2220InputMapper)->map($this->validInput(), $this->now());

        $this->assertSame('52998224725', $event->ideVinculo->cpfTrab);
        $this->assertCount(2, $event->aso->exames);
        $this->assertNotNull($event->respMonit);
    }

    // ------------------------------------------------------------ obrigatórios ausentes

    public static function requiredFields(): array
    {
        return [
            ['ideEvento', 'ideEvento', E::REQUIRED],
            ['ideEvento.indRetif', 'ideEvento.indRetif', E::REQUIRED],
            ['ideEvento.tpAmb', 'ideEvento.tpAmb', E::REQUIRED],
            ['ideEmpregador', 'ideEmpregador', E::REQUIRED],
            ['ideEmpregador.tpInsc', 'ideEmpregador.tpInsc', E::REQUIRED],
            ['ideEmpregador.nrInsc', 'ideEmpregador.nrInsc', E::REQUIRED],
            ['ideVinculo', 'ideVinculo', E::REQUIRED],
            ['ideVinculo.cpfTrab', 'ideVinculo.cpfTrab', E::REQUIRED],
            ['ideVinculo.matricula', 'ideVinculo.matricula', E::CONDITIONAL_REQUIRED],
            ['exMedOcup', 'exMedOcup', E::REQUIRED],
            ['exMedOcup.tpExameOcup', 'exMedOcup.tpExameOcup', E::REQUIRED],
            ['exMedOcup.aso', 'exMedOcup.aso', E::REQUIRED],
            ['exMedOcup.aso.dtAso', 'exMedOcup.aso.dtAso', E::REQUIRED],
            ['exMedOcup.aso.exame', 'exMedOcup.aso.exame', E::REQUIRED],
            ['exMedOcup.aso.exame.0.dtExm', 'exMedOcup.aso.exame.0.dtExm', E::REQUIRED],
            ['exMedOcup.aso.exame.0.procRealizado', 'exMedOcup.aso.exame.0.procRealizado', E::REQUIRED],
            ['exMedOcup.aso.medico', 'exMedOcup.aso.medico', E::REQUIRED],
            ['exMedOcup.aso.medico.nmMed', 'exMedOcup.aso.medico.nmMed', E::REQUIRED],
            ['exMedOcup.aso.medico.nrCRM', 'exMedOcup.aso.medico.nrCRM', E::CONDITIONAL_REQUIRED],
            ['exMedOcup.aso.medico.ufCRM', 'exMedOcup.aso.medico.ufCRM', E::CONDITIONAL_REQUIRED],
            ['exMedOcup.respMonit.nmResp', 'exMedOcup.respMonit.nmResp', E::REQUIRED],
            ['exMedOcup.respMonit.nrCRM', 'exMedOcup.respMonit.nrCRM', E::REQUIRED],
            ['exMedOcup.respMonit.ufCRM', 'exMedOcup.respMonit.ufCRM', E::REQUIRED],
        ];
    }

    #[DataProvider('requiredFields')]
    public function test_missing_required_field_is_reported(string $remove, string $field, string $code): void
    {
        $e = $this->errorsFor($this->without($this->validInput(), $remove));

        $this->assertTrue($e->hasError($field, $code), "Esperado $code em $field; obtido: ".json_encode($e->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_blank_strings_count_as_missing(): void
    {
        $e = $this->errorsFor($this->validInput([
            'ideVinculo' => ['cpfTrab' => '   '],
            'exMedOcup' => ['aso' => ['medico' => ['nmMed' => '']]],
        ]));

        $this->assertTrue($e->hasError('ideVinculo.cpfTrab', E::REQUIRED));
        $this->assertTrue($e->hasError('exMedOcup.aso.medico.nmMed', E::REQUIRED));
    }

    public function test_all_errors_are_collected_at_once_with_structured_output(): void
    {
        $input = $this->without($this->without($this->validInput(), 'ideVinculo.cpfTrab'), 'exMedOcup.aso.dtAso');
        $input['ideEvento']['tpAmb'] = 7;

        $e = $this->errorsFor($input);

        $this->assertEqualsCanonicalizing(['ideVinculo.cpfTrab', 'exMedOcup.aso.dtAso', 'ideEvento.tpAmb'], $e->fields());
        $payload = $e->toArray();
        $this->assertSame('Dados do evento inválidos para o eSocial.', $payload['message']);
        $this->assertSame(['field', 'code', 'message'], array_keys($payload['errors'][0]));
    }

    // ------------------------------------------------------------ regras do leiaute

    public function test_internal_environments_are_rejected(): void
    {
        foreach ([7, 8, 9, 3] as $tpAmb) {
            $e = $this->errorsFor($this->validInput(['ideEvento' => ['tpAmb' => $tpAmb]]));
            $this->assertTrue($e->hasError('ideEvento.tpAmb', E::INVALID_VALUE), "tpAmb=$tpAmb");
        }
    }

    public function test_invalid_exam_type_is_rejected(): void
    {
        foreach ([5, 8, 'X', '1a'] as $type) {
            $e = $this->errorsFor($this->validInput(['exMedOcup' => ['tpExameOcup' => $type]]));
            $this->assertTrue($e->hasError('exMedOcup.tpExameOcup', E::INVALID_VALUE), 'tpExameOcup='.var_export($type, true));
        }
    }

    public function test_receipt_rules_for_rectification(): void
    {
        $this->assertTrue($this->errorsFor($this->validInput(['ideEvento' => ['indRetif' => 2]]))
            ->hasError('ideEvento.nrRecibo', E::CONDITIONAL_REQUIRED));
        $this->assertTrue($this->errorsFor($this->validInput(['ideEvento' => ['indRetif' => 2, 'nrRecibo' => '123']]))
            ->hasError('ideEvento.nrRecibo', E::INVALID_FORMAT));
        $this->assertTrue($this->errorsFor($this->validInput(['ideEvento' => ['nrRecibo' => '1.2.0000000000000000001']]))
            ->hasError('ideEvento.nrRecibo', E::NOT_ALLOWED));
    }

    public function test_employer_document_rules(): void
    {
        $cases = [
            [['tpInsc' => 1, 'nrInsc' => '11222333000180'], E::INVALID_DOCUMENT],
            [['tpInsc' => 1, 'nrInsc' => '1122233'], E::INVALID_FORMAT],
            [['tpInsc' => 2, 'nrInsc' => '52998224724'], E::INVALID_DOCUMENT],
            [['tpInsc' => 2, 'nrInsc' => '11222333'], E::INVALID_FORMAT],
            [['tpInsc' => 3, 'nrInsc' => '11222333'], E::INVALID_VALUE],
        ];
        foreach ($cases as [$emp, $code]) {
            $e = $this->errorsFor($this->validInput(['ideEmpregador' => $emp]));
            $field = $code === E::INVALID_VALUE ? 'ideEmpregador.tpInsc' : 'ideEmpregador.nrInsc';
            $this->assertTrue($e->hasError($field, $code), json_encode($emp));
        }
    }

    public function test_worker_cpf_must_be_valid(): void
    {
        $this->assertTrue($this->errorsFor($this->validInput(['ideVinculo' => ['cpfTrab' => '52998224724']]))
            ->hasError('ideVinculo.cpfTrab', E::INVALID_DOCUMENT));
        $this->assertTrue($this->errorsFor($this->validInput(['ideVinculo' => ['cpfTrab' => '1234']]))
            ->hasError('ideVinculo.cpfTrab', E::INVALID_FORMAT));
        $this->assertTrue($this->errorsFor($this->validInput(['ideVinculo' => ['cpfTrab' => '11111111111']]))
            ->hasError('ideVinculo.cpfTrab', E::INVALID_DOCUMENT));
    }

    public function test_registration_and_category_are_mutually_exclusive(): void
    {
        $e = $this->errorsFor($this->validInput(['ideVinculo' => ['codCateg' => '701']]));
        $this->assertTrue($e->hasError('ideVinculo.codCateg', E::NOT_ALLOWED));

        $e = $this->errorsFor($this->validInput(['ideVinculo' => ['matricula' => str_repeat('9', 31)]]));
        $this->assertTrue($e->hasError('ideVinculo.matricula', E::TOO_LONG), 'Leiaute admite matrícula com até 30 caracteres.');

        $input = $this->without($this->validInput(), 'ideVinculo.matricula');
        $input['ideVinculo']['codCateg'] = '70';
        $this->assertTrue($this->errorsFor($input)->hasError('ideVinculo.codCateg', E::INVALID_FORMAT));
    }

    public function test_aso_date_rules(): void
    {
        $this->assertTrue($this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['dtAso' => '2026-12-05']]]))
            ->hasError('exMedOcup.aso.dtAso', E::FUTURE_DATE));
        $this->assertTrue($this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['dtAso' => '20/11/2026']]]))
            ->hasError('exMedOcup.aso.dtAso', E::INVALID_DATE));
        $this->assertTrue($this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['dtAso' => '2026-02-30']]]))
            ->hasError('exMedOcup.aso.dtAso', E::INVALID_DATE));
        $this->assertTrue($this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['exame' => [['dtExm' => '2026-11-21']]]]]))
            ->hasError('exMedOcup.aso.exame.0.dtExm', E::DATE_ORDER));
    }

    public function test_aso_before_admission_only_allowed_for_admissional(): void
    {
        $context = ['contexto' => ['dataAdmissao' => '2026-11-25']];

        $this->assertTrue($this->errorsFor($this->validInput($context))->hasError('exMedOcup.aso.dtAso', E::DATE_ORDER));

        $event = (new S2220InputMapper)->map($this->validInput($context + ['exMedOcup' => ['tpExameOcup' => 0]]), $this->now());
        $this->assertSame(0, $event->tpExameOcup->value);
    }

    public function test_exam_conditional_rules(): void
    {
        $e = $this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['exame' => [
            ['dtExm' => '2026-11-20', 'procRealizado' => '9999'],
            ['dtExm' => '2026-11-20', 'procRealizado' => '0281'],
            ['dtExm' => '2026-11-19', 'procRealizado' => '12A4'],
            ['dtExm' => '2026-11-19', 'procRealizado' => '0583', 'obsProc' => str_repeat('x', 1000)],
            ['dtExm' => '2026-11-19', 'procRealizado' => '4321', 'indResult' => 5, 'ordExame' => 3],
        ]]]]));

        $this->assertTrue($e->hasError('exMedOcup.aso.exame.0.obsProc', E::CONDITIONAL_REQUIRED));
        $this->assertTrue($e->hasError('exMedOcup.aso.exame.1.ordExame', E::CONDITIONAL_REQUIRED));
        $this->assertTrue($e->hasError('exMedOcup.aso.exame.2.procRealizado', E::INVALID_FORMAT));
        $this->assertTrue($e->hasError('exMedOcup.aso.exame.3.obsProc', E::TOO_LONG));
        $this->assertTrue($e->hasError('exMedOcup.aso.exame.4.indResult', E::INVALID_VALUE));
        $this->assertTrue($e->hasError('exMedOcup.aso.exame.4.ordExame', E::INVALID_VALUE));
    }

    public function test_exam_count_and_duplicates(): void
    {
        $dup = ['dtExm' => '2026-11-20', 'procRealizado' => '1234'];
        $this->assertTrue($this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['exame' => [$dup, $dup]]]]))
            ->hasError('exMedOcup.aso.exame.1', E::DUPLICATE));

        $many = [];
        for ($i = 0; $i < 100; $i++) {
            $many[] = ['dtExm' => '2026-11-20', 'procRealizado' => str_pad((string) $i, 4, '0', STR_PAD_LEFT)];
        }
        $input = $this->validInput();
        $input['exMedOcup']['aso']['exame'] = $many;
        $this->assertTrue($this->errorsFor($input)->hasError('exMedOcup.aso.exame', E::OUT_OF_RANGE));
    }

    public function test_crm_can_be_omitted_only_for_worker_abroad(): void
    {
        $input = $this->without($this->without($this->validInput(), 'exMedOcup.aso.medico.nrCRM'), 'exMedOcup.aso.medico.ufCRM');
        $input['contexto'] = ['trabalhadorResideExterior' => true];

        $event = (new S2220InputMapper)->map($input, $this->now());

        $this->assertNull($event->aso->medico->nrCRM);
        $this->assertNull($event->aso->medico->ufCRM);
    }

    public function test_doctor_and_pcmso_field_limits(): void
    {
        $e = $this->errorsFor($this->validInput(['exMedOcup' => [
            'aso' => ['medico' => ['nmMed' => 'A', 'nrCRM' => '12345678901', 'ufCRM' => 'XX']],
            'respMonit' => ['cpfResp' => '11144477734', 'nmResp' => str_repeat('N', 71)],
        ]]));

        $this->assertTrue($e->hasError('exMedOcup.aso.medico.nmMed', E::TOO_SHORT));
        $this->assertTrue($e->hasError('exMedOcup.aso.medico.nrCRM', E::TOO_LONG));
        $this->assertTrue($e->hasError('exMedOcup.aso.medico.ufCRM', E::INVALID_VALUE));
        $this->assertTrue($e->hasError('exMedOcup.respMonit.cpfResp', E::INVALID_DOCUMENT));
        $this->assertTrue($e->hasError('exMedOcup.respMonit.nmResp', E::TOO_LONG));
    }

    public function test_invalid_xml_characters_are_reported_not_stripped(): void
    {
        $e = $this->errorsFor($this->validInput(['exMedOcup' => ['aso' => ['medico' => ['nmMed' => "Nome\x01Ficticio"]]]]));

        $this->assertTrue($e->hasError('exMedOcup.aso.medico.nmMed', E::INVALID_VALUE));
        $this->assertFalse($e->hasError('exMedOcup.aso.medico.nmMed', E::REQUIRED));
    }

    public function test_lowercase_uf_is_normalized(): void
    {
        $event = (new S2220InputMapper)->map($this->validInput(['exMedOcup' => ['aso' => ['medico' => ['ufCRM' => 'sp']]]]), $this->now());

        $this->assertSame('SP', $event->aso->medico->ufCRM);
    }
}
