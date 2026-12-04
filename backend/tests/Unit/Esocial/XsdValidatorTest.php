<?php

namespace Tests\Unit\Esocial;

use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Exceptions\XsdValidationException;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Xml\XsdValidator;
use Tests\Concerns\S2220Fixtures;
use Tests\TestCase;

class XsdValidatorTest extends TestCase
{
    use S2220Fixtures;

    private function xsd(): string
    {
        return $this->xsdDir().'/evtMonit.xsd';
    }

    private function generatedXml(): string
    {
        return $this->app->make(S2220XmlGenerator::class)->generate($this->validInput(), $this->now(), 1)->xml;
    }

    public function test_missing_xsd_throws_and_never_passes_silently(): void
    {
        $this->expectException(XsdSchemaNotFoundException::class);

        (new XsdValidator)->validate($this->generatedXml(), $this->xsdDir().'/nao-existe.xsd');
    }

    public function test_unsigned_event_is_rejected_in_strict_mode(): void
    {
        $result = (new XsdValidator)->validate($this->generatedXml(), $this->xsd());

        $this->assertFalse($result->valid);
        $this->assertStringContainsString('Signature', $result->errors[0]['message']);
    }

    public function test_unsigned_event_is_accepted_only_as_signature_pending(): void
    {
        $result = (new XsdValidator)->validate($this->generatedXml(), $this->xsd(), allowMissingSignature: true);

        $this->assertTrue($result->valid);
        $this->assertTrue($result->signaturePending);
        $this->assertSame([], $result->errors);
    }

    public function test_other_errors_are_not_masked_by_signature_tolerance(): void
    {
        // Remove o elemento obrigatório <dtAso>: além da assinatura, há erro estrutural.
        $xml = preg_replace('#<dtAso>[^<]*</dtAso>#', '', $this->generatedXml());

        $result = (new XsdValidator)->validate($xml, $this->xsd(), allowMissingSignature: true);

        $this->assertFalse($result->valid);
        $this->assertStringContainsString('resAso', $result->errors[0]['message']);
    }

    public function test_incompatible_values_are_rejected(): void
    {
        $validator = new XsdValidator;
        $base = $this->generatedXml();

        $cases = [
            'tpExameOcup fora do domínio' => str_replace('<tpExameOcup>1</tpExameOcup>', '<tpExameOcup>5</tpExameOcup>', $base),
            'tpAmb fora do domínio' => str_replace('<tpAmb>2</tpAmb>', '<tpAmb>3</tpAmb>', $base),
            'procRealizado com 3 dígitos' => str_replace('<procRealizado>1234</procRealizado>', '<procRealizado>123</procRealizado>', $base),
            'UF inexistente' => str_replace('<ufCRM>SP</ufCRM>', '<ufCRM>XX</ufCRM>', $base),
            'elemento desconhecido' => str_replace('<resAso>1</resAso>', '<resAso>1</resAso><extra>1</extra>', $base),
            'ordem trocada' => preg_replace('#(<ideEmpregador>.*?</ideEmpregador>)(<ideVinculo>.*?</ideVinculo>)#', '$2$1', $base),
            'Id inválido' => preg_replace('/Id="ID\d+"/', 'Id="ID123"', $base),
            'namespace antigo do protótipo' => str_replace('v_S_01_03_00', 'v_S_1_3_0', $base),
        ];

        foreach ($cases as $label => $xml) {
            $this->assertNotSame($base, $xml, "Caso '$label' não alterou o XML.");
            $result = $validator->validate($xml, $this->xsd(), allowMissingSignature: true);
            $this->assertFalse($result->valid, "Caso '$label' deveria ser rejeitado.");
            $this->assertNotEmpty($result->errors, "Caso '$label' sem mensagem de erro.");
        }
    }

    public function test_malformed_or_empty_xml_is_invalid(): void
    {
        $validator = new XsdValidator;

        $this->assertFalse($validator->validate('<eSocial><evtMonit>', $this->xsd(), true)->valid);
        $this->assertFalse($validator->validate('', $this->xsd(), true)->valid);
    }

    public function test_assert_valid_throws_with_structured_errors(): void
    {
        try {
            (new XsdValidator)->assertValid('<eSocial xmlns="urn:outro"/>', $this->xsd(), true);
            $this->fail('Deveria lançar XsdValidationException.');
        } catch (XsdValidationException $e) {
            $this->assertNotEmpty($e->errors());
            $this->assertArrayHasKey('line', $e->errors()[0]);
            $this->assertArrayHasKey('message', $e->errors()[0]);
        }
    }

    public function test_libxml_error_handling_is_restored(): void
    {
        $before = libxml_use_internal_errors(false);
        (new XsdValidator)->validate('<x/>', $this->xsd(), true);
        $this->assertFalse(libxml_use_internal_errors($before));
    }
}
