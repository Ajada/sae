<?php

namespace Tests\Unit\Esocial;

use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use App\Services\Esocial\Signature\EventXmlSigner;
use App\Services\Esocial\Signature\SignatureException;
use App\Services\Esocial\Signature\XmlDsigProfile;
use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\S2220Fixtures;
use Tests\TestCase;

/** Assinatura XMLDSig do S-2220 com certificados FICTÍCIOS gerados no teste. */
class EventXmlSignatureTest extends TestCase
{
    use FakeCertificates;
    use S2220Fixtures;

    private string $unsigned;
    private string $eventId;
    private string $certPem;
    private $key;
    private string $thumbprint;

    protected function setUp(): void
    {
        parent::setUp();
        $event = $this->app->make(S2220XmlGenerator::class)->generate($this->validInput(), $this->now(), 1);
        $this->unsigned = $event->xml;
        $this->eventId = $event->eventId;
        [$this->certPem, $this->key] = $this->material();
        $this->thumbprint = openssl_x509_fingerprint($this->certPem, 'sha256');
    }

    /** @return array{0: string, 1: \OpenSSLAsymmetricKey} */
    private function material(string $cn = 'EMPRESA FICTICIA LTDA:11222333000181', string $slot = 'a'): array
    {
        $store = [];
        openssl_pkcs12_read($this->makePkcs12($cn, keySlot: $slot), $store, self::FAKE_PASSWORD);

        return [$store['cert'], openssl_pkey_get_private($store['pkey'])];
    }

    private function sign(): string
    {
        return (new EventXmlSigner)->sign($this->unsigned, $this->certPem, $this->key);
    }

    private function verify(string $xml, ?string $eventId = null, ?string $thumb = null)
    {
        return (new EventSignatureVerifier(new XsdValidator))->verify($xml, $this->xsdDir().'/evtMonit.xsd', $eventId ?? $this->eventId, $thumb ?? $this->thumbprint);
    }

    // ------------------------------------------------------------ assinatura válida

    public function test_signed_event_passes_every_local_check_including_strict_xsd(): void
    {
        $result = $this->verify($this->sign());

        $this->assertTrue($result->valid, json_encode($result->checks, JSON_UNESCAPED_UNICODE));
        foreach (['digest', 'signature_value', 'reference_uri', 'transforms', 'algorithms', 'event_id_expected',
            'certificate_expected', 'certificate_time_valid', 'signature_placement', 'xsd_strict'] as $check) {
            $this->assertTrue($result->checks[$check]['ok'], "Verificação '$check' deveria passar.");
        }
        $this->assertSame($this->eventId, $result->eventId);
        $this->assertSame(['icp_brasil_chain' => 'not_verified', 'government_acceptance' => 'not_verified'], $result->trust());
    }

    public function test_signature_follows_esocial_profile_and_preserves_event_unchanged(): void
    {
        $signed = $this->sign();

        // O conteúdo do evento é exatamente o original: a assinatura só é acrescentada antes de </eSocial>.
        $prefix = substr($this->unsigned, 0, strrpos($this->unsigned, '</eSocial>'));
        $this->assertStringStartsWith($prefix.'<Signature xmlns="'.XmlDsigProfile::DSIG_NS.'">', $signed);
        $this->assertStringEndsWith("</Signature></eSocial>\n", $signed);
        $this->assertStringContainsString('Id="'.$this->eventId.'"', $signed);
        $this->assertStringContainsString('<Reference URI="">', $signed);
        $this->assertStringContainsString('<Transform Algorithm="'.XmlDsigProfile::ENVELOPED.'"/><Transform Algorithm="'.XmlDsigProfile::C14N.'"/>', $signed);
        $this->assertStringContainsString('<SignatureMethod Algorithm="'.XmlDsigProfile::RSA_SHA256.'"/>', $signed);
        $this->assertStringContainsString('<DigestMethod Algorithm="'.XmlDsigProfile::SHA256.'"/>', $signed);
        $this->assertSame(1, substr_count($signed, '<X509Certificate>'), 'EndCertOnly: um único certificado.');
        $this->assertStringNotContainsString('PRIVATE KEY', $signed);
        $this->assertStringNotContainsString("\n  ", $signed, 'Sem reformatação.');
    }

    public function test_unsigned_event_fails_strict_xsd(): void
    {
        $this->assertFalse((new XsdValidator)->validate($this->unsigned, $this->xsdDir().'/evtMonit.xsd')->valid);
        $this->assertFalse($this->verify($this->unsigned)->valid);
    }

    // ------------------------------------------------------------ adulterações

    public function test_any_change_to_event_content_after_signing_invalidates_digest(): void
    {
        $signed = $this->sign();
        $tampered = [
            'valor do exame' => str_replace('<tpExameOcup>1</tpExameOcup>', '<tpExameOcup>2</tpExameOcup>', $signed),
            'CPF' => str_replace('<cpfTrab>52998224725</cpfTrab>', '<cpfTrab>11144477735</cpfTrab>', $signed),
            'espaço dentro de texto' => str_replace('<nmMed>Medica Ficticia de Teste</nmMed>', '<nmMed>Medica Ficticia  de Teste</nmMed>', $signed),
        ];
        foreach ($tampered as $label => $xml) {
            $this->assertNotSame($signed, $xml, $label);
            $result = $this->verify($xml);
            $this->assertFalse($result->valid, "Alteração '$label' deveria invalidar.");
            $this->assertFalse($result->checks['digest']['ok'], "Digest deveria falhar em '$label'.");
        }
    }

    public function test_reformatting_after_signing_invalidates(): void
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;
        $doc->loadXML($this->sign());
        $doc->formatOutput = true;

        $this->assertFalse($this->verify($doc->saveXML())->valid);
    }

    public function test_tampered_signature_or_digest_value_is_rejected(): void
    {
        $signed = $this->sign();
        $flip = fn (string $tag) => preg_replace_callback("#<$tag>(.)#", fn ($m) => "<$tag>".($m[1] === 'A' ? 'B' : 'A'), $signed, 1);

        $bySignature = $this->verify($flip('SignatureValue'));
        $this->assertFalse($bySignature->checks['signature_value']['ok']);

        $byDigest = $this->verify($flip('DigestValue'));
        $this->assertFalse($byDigest->checks['digest']['ok']);
        $this->assertFalse($byDigest->checks['signature_value']['ok'], 'Alterar o SignedInfo invalida a assinatura.');
    }

    public function test_reference_to_other_uri_or_wrong_event_id_is_rejected(): void
    {
        $signed = $this->sign();

        $byUri = $this->verify(str_replace('<Reference URI="">', '<Reference URI="#'.$this->eventId.'">', $signed));
        $this->assertFalse($byUri->checks['reference_uri']['ok']);
        $this->assertFalse($byUri->checks['signature_value']['ok']);

        $byExpectedId = $this->verify($signed, eventId: 'ID1112223330000002026120410301599999');
        $this->assertFalse($byExpectedId->valid);
        $this->assertFalse($byExpectedId->checks['event_id_expected']['ok']);

        $byChangedId = $this->verify(str_replace($this->eventId, 'ID1112223330000002026120410301599999', $signed));
        $this->assertFalse($byChangedId->checks['digest']['ok']);
    }

    public function test_weaker_algorithm_is_rejected(): void
    {
        $signed = str_replace(XmlDsigProfile::RSA_SHA256, 'http://www.w3.org/2000/09/xmldsig#rsa-sha1', $this->sign());

        $this->assertFalse($this->verify($signed)->checks['algorithms']['ok']);
    }

    // ------------------------------------------------------------ certificado

    public function test_swapped_certificate_is_rejected(): void
    {
        [$otherPem] = $this->material('OUTRA EMPRESA FICTICIA:11444777000161', 'b');
        $signed = $this->sign();
        $swapped = preg_replace('#<X509Certificate>[^<]+</X509Certificate>#',
            '<X509Certificate>'.EventXmlSigner::certificateBase64($otherPem).'</X509Certificate>', $signed);

        $result = $this->verify($swapped);
        $this->assertFalse($result->checks['signature_value']['ok'], 'Chave pública não corresponde à assinatura.');
        $this->assertFalse($result->checks['certificate_expected']['ok'], 'Certificado diferente do autorizado.');
    }

    public function test_key_that_does_not_match_certificate_is_refused(): void
    {
        [, $otherKey] = $this->material('OUTRA EMPRESA FICTICIA:11444777000161', 'b');

        $this->expectException(SignatureException::class);
        (new EventXmlSigner)->sign($this->unsigned, $this->certPem, $otherKey);
    }

    public function test_already_signed_or_malformed_xml_is_refused(): void
    {
        $signer = new EventXmlSigner;
        foreach ([$this->sign(), '<eSocial><evtMonit>', ''] as $xml) {
            try {
                $signer->sign($xml, $this->certPem, $this->key);
                $this->fail('Deveria recusar.');
            } catch (SignatureException $e) {
                $this->assertContains($e->errorCode, ['already_signed', 'invalid_xml']);
            }
        }
    }
}
