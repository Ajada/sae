<?php

namespace Tests\Unit\Esocial;

use App\Services\Esocial\Exceptions\EsocialValidationException;
use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Exceptions\XsdValidationException;
use App\Services\Esocial\S2220\Enums\TipoExameOcupacional;
use App\Services\Esocial\S2220\S2220InputMapper;
use App\Services\Esocial\S2220\S2220XmlBuilder;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Support\EventIdGenerator;
use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\S2220Fixtures;
use Tests\TestCase;

class S2220XmlGeneratorTest extends TestCase
{
    use S2220Fixtures;

    private const NS = 'http://www.esocial.gov.br/schema/evt/evtMonit/v_S_01_03_00';

    private function generator(?string $xsdDir = null): S2220XmlGenerator
    {
        return new S2220XmlGenerator(new S2220InputMapper, new EventIdGenerator, new S2220XmlBuilder, new XsdValidator, $xsdDir ?? $this->xsdDir(), 'SAE-TESTE');
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('e', self::NS);

        return $xp;
    }

    private function value(string $xml, string $path): ?string
    {
        $node = $this->xpath($xml)->query($path)->item(0);

        return $node?->textContent;
    }

    private function assertXsdValidPendingSignature(string $xml): void
    {
        $result = (new XsdValidator)->validate($xml, $this->xsdDir().'/evtMonit.xsd', allowMissingSignature: true);
        $this->assertTrue($result->valid, json_encode($result->errors, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($result->signaturePending);
    }

    // ------------------------------------------------------------ XML válido / estrutura

    public function test_generates_xsd_valid_xml_with_metadata(): void
    {
        $event = $this->generator()->generate($this->validInput(), $this->now(), 1);

        $this->assertXsdValidPendingSignature($event->xml);
        $this->assertSame('S-2220', $event->eventType);
        $this->assertSame('ID1112223330000002026120410301500001', $event->eventId);
        $this->assertSame(self::NS, $event->namespace);
        $this->assertSame('S-1.3', $event->layoutVersion);
        $this->assertSame('2026-12-01', $event->schemaPackage);
        $this->assertFalse($event->signed);
    }

    public function test_container_resolves_generator_with_official_configuration(): void
    {
        $event = $this->app->make(S2220XmlGenerator::class)->generate($this->validInput(), $this->now(), 1);

        $this->assertXsdValidPendingSignature($event->xml);
        $this->assertSame(config('esocial.ver_proc'), $this->value($event->xml, '//e:ideEvento/e:verProc'));
    }

    public function test_event_structure_follows_xsd_order(): void
    {
        $xml = $this->generator()->generate($this->validInput(), $this->now(), 1)->xml;
        $xp = $this->xpath($xml);

        $this->assertSame('eSocial', $xp->document->documentElement->localName);
        $children = [];
        foreach ($xp->query('/e:eSocial/e:evtMonit/*') as $node) {
            $children[] = $node->localName;
        }
        $this->assertSame(['ideEvento', 'ideEmpregador', 'ideVinculo', 'exMedOcup'], $children);

        $this->assertSame('ID1112223330000002026120410301500001', $xp->query('/e:eSocial/e:evtMonit/@Id')->item(0)->nodeValue);
        $this->assertSame('1', $this->value($xml, '//e:ideEvento/e:indRetif'));
        $this->assertSame('2', $this->value($xml, '//e:ideEvento/e:tpAmb'));
        $this->assertSame('1', $this->value($xml, '//e:ideEvento/e:procEmi'));
        $this->assertSame('SAE-TESTE', $this->value($xml, '//e:ideEvento/e:verProc'));
        $this->assertSame(2, $xp->query('//e:aso/e:exame')->length);
        $this->assertSame(0, $xp->query('//e:ideEvento/e:nrRecibo')->length);
        $this->assertStringNotContainsString("\n  ", $xml, 'XML não deve ser indentado (assinatura).');
    }

    public function test_optional_groups_and_fields_are_omitted_when_absent(): void
    {
        $input = $this->validInput();
        unset($input['exMedOcup']['respMonit'], $input['exMedOcup']['aso']['resAso']);
        $input['exMedOcup']['aso']['exame'] = [['dtExm' => '2026-11-20', 'procRealizado' => '1234']];

        $xml = $this->generator()->generate($input, $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $xp = $this->xpath($xml);
        $this->assertSame(0, $xp->query('//e:respMonit')->length);
        $this->assertSame(0, $xp->query('//e:resAso')->length);
        $this->assertSame(0, $xp->query('//e:exame/e:indResult')->length);
    }

    public function test_special_characters_are_escaped(): void
    {
        $xml = $this->generator()->generate($this->validInput([
            'exMedOcup' => ['aso' => ['medico' => ['nmMed' => 'Dra. Ficticia & Cia <Teste> Açaí']]],
        ]), $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $this->assertStringContainsString('Dra. Ficticia &amp; Cia &lt;Teste&gt; Açaí', $xml);
        $this->assertSame('Dra. Ficticia & Cia <Teste> Açaí', $this->value($xml, '//e:medico/e:nmMed'));
    }

    public function test_rectification_includes_receipt_in_xsd_position(): void
    {
        $xml = $this->generator()->generate($this->validInput([
            'ideEvento' => ['indRetif' => 2, 'nrRecibo' => '1.2.0000000000000000001'],
        ]), $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $names = [];
        foreach ($this->xpath($xml)->query('//e:ideEvento/*') as $n) {
            $names[] = $n->localName;
        }
        $this->assertSame(['indRetif', 'nrRecibo', 'tpAmb', 'procEmi', 'verProc'], $names);
    }

    public function test_conditional_exam_fields_are_serialized(): void
    {
        $xml = $this->generator()->generate($this->validInput([
            'exMedOcup' => ['aso' => ['exame' => [
                ['dtExm' => '2026-11-20', 'procRealizado' => '0281', 'ordExame' => 1, 'indResult' => 2],
                ['dtExm' => '2026-11-19', 'procRealizado' => '9999', 'obsProc' => 'Procedimento ficticio descrito'],
            ]]],
        ]), $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $this->assertSame('1', $this->value($xml, '//e:exame[e:procRealizado="0281"]/e:ordExame'));
        $this->assertSame('Procedimento ficticio descrito', $this->value($xml, '//e:exame[e:procRealizado="9999"]/e:obsProc'));
    }

    // ------------------------------------------------------------ tipos de exame

    public static function examTypes(): array
    {
        return [
            'admissional' => [0], 'periódico' => [1], 'retorno ao trabalho' => [2],
            'mudança de função/risco' => [3], 'monitoração pontual' => [4], 'demissional' => [9],
        ];
    }

    #[DataProvider('examTypes')]
    public function test_each_occupational_exam_type_generates_valid_xml(int $type): void
    {
        $xml = $this->generator()->generate($this->validInput(['exMedOcup' => ['tpExameOcup' => $type]]), $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $this->assertSame((string) $type, $this->value($xml, '//e:exMedOcup/e:tpExameOcup'));
    }

    public function test_sae_exam_types_map_to_layout_codes(): void
    {
        $this->assertSame(TipoExameOcupacional::Admissional, TipoExameOcupacional::fromSaeExamType('admissional'));
        $this->assertSame(TipoExameOcupacional::Periodico, TipoExameOcupacional::fromSaeExamType('periodico'));
        $this->assertSame(TipoExameOcupacional::RetornoAoTrabalho, TipoExameOcupacional::fromSaeExamType('retorno'));
        $this->assertSame(TipoExameOcupacional::MudancaDeFuncaoOuRisco, TipoExameOcupacional::fromSaeExamType('mudanca_risco'));
        $this->assertSame(TipoExameOcupacional::Demissional, TipoExameOcupacional::fromSaeExamType('demissional'));
        $this->assertNull(TipoExameOcupacional::fromSaeExamType('outro'));
    }

    // ------------------------------------------------------------ empregador e vínculo

    public static function employers(): array
    {
        return [
            'CNPJ base' => [1, '11222333', '11222333', 'ID111222333000000'],
            'CNPJ base com máscara' => [1, '11.222.333', '11222333', 'ID111222333000000'],
            'CNPJ completo (natureza jurídica pública)' => [1, '11.222.333/0001-81', '11222333000181', 'ID111222333000181'],
            'CPF' => [2, '529.982.247-25', '52998224725', 'ID252998224725000'],
        ];
    }

    #[DataProvider('employers')]
    public function test_employer_identification(int $tpInsc, string $input, string $nrInsc, string $idPrefix): void
    {
        $event = $this->generator()->generate($this->validInput([
            'ideEmpregador' => ['tpInsc' => $tpInsc, 'nrInsc' => $input],
        ]), $this->now(), 1);

        $this->assertXsdValidPendingSignature($event->xml);
        $this->assertSame((string) $tpInsc, $this->value($event->xml, '//e:ideEmpregador/e:tpInsc'));
        $this->assertSame($nrInsc, $this->value($event->xml, '//e:ideEmpregador/e:nrInsc'));
        $this->assertStringStartsWith($idPrefix, $event->eventId);
    }

    public function test_link_identified_by_registration(): void
    {
        $xml = $this->generator()->generate($this->validInput([
            'ideVinculo' => ['cpfTrab' => '529.982.247-25', 'matricula' => '000123'],
        ]), $this->now(), 1)->xml;

        $this->assertSame('52998224725', $this->value($xml, '//e:ideVinculo/e:cpfTrab'));
        $this->assertSame('000123', $this->value($xml, '//e:ideVinculo/e:matricula'), 'Zeros à esquerda da matrícula devem ser preservados.');
        $this->assertSame(0, $this->xpath($xml)->query('//e:ideVinculo/e:codCateg')->length);
    }

    public function test_tsve_without_registration_uses_category(): void
    {
        $input = $this->validInput();
        unset($input['ideVinculo']['matricula']);
        $input['ideVinculo']['codCateg'] = '701';

        $xml = $this->generator()->generate($input, $this->now(), 1)->xml;

        $this->assertXsdValidPendingSignature($xml);
        $this->assertSame('701', $this->value($xml, '//e:ideVinculo/e:codCateg'));
        $this->assertSame(0, $this->xpath($xml)->query('//e:ideVinculo/e:matricula')->length);
    }

    // ------------------------------------------------------------ falhas

    public function test_invalid_input_never_produces_xml(): void
    {
        $this->expectException(EsocialValidationException::class);

        $this->generator()->generate($this->without($this->validInput(), 'ideVinculo.cpfTrab'), $this->now(), 1);
    }

    public function test_missing_xsd_directory_fails_before_generation(): void
    {
        $this->expectException(XsdSchemaNotFoundException::class);

        $this->generator(storage_path('framework/testing/xsd-inexistente'))->generate($this->validInput(), $this->now(), 1);
    }

    public function test_xml_incompatible_with_schema_is_rejected(): void
    {
        // Esquema propositalmente diferente (outro namespace): o XML gerado não pode passar.
        $dir = storage_path('framework/testing/xsd-incompativel-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        File::put($dir.'/evtMonit.xsd', '<?xml version="1.0"?><xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema" '
            .'targetNamespace="urn:outro" elementFormDefault="qualified"><xs:element name="eSocial"/></xs:schema>');

        try {
            $this->generator($dir)->generate($this->validInput(), $this->now(), 1);
            $this->fail('Deveria lançar XsdValidationException.');
        } catch (XsdValidationException $e) {
            $this->assertNotEmpty($e->errors());
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
