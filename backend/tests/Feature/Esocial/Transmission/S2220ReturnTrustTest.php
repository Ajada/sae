<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\Esocial\Transmission\EsocialTransport;
use App\Services\Esocial\Transmission\ReturnSignatureVerifier;
use App\Services\Esocial\Transmission\S2220ProcessingQueryService;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedQueryTransport;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransportRequest;
use App\Services\Esocial\Transmission\TransportResponse;
use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/**
 * PR 8 — confiança nos retornos oficiais: integridade × confiança no signatário, cadeia até âncora configurada,
 * identidade esperada e endurecimento XMLDSig. Toda a PKI aqui é FICTÍCIA e gerada no teste; nada acessa a rede.
 */
class S2220ReturnTrustTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const SIGNER_CNPJ = '00394460000141'; // fictício para o teste
    private static ?array $pki = null;
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------ PKI fictícia

    private static function cnf(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sae-pr8-pki-'.getmypid().'.cnf';
        file_put_contents($path, "[ req ]\ndistinguished_name = dn\n[ dn ]\n[ v3_ca ]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign\n"
            ."subjectKeyIdentifier = hash\n[ v3_leaf ]\nbasicConstraints = critical,CA:FALSE\nkeyUsage = critical,digitalSignature,nonRepudiation\n");

        return $path;
    }

    /** @return array{0:string,1:\OpenSSLAsymmetricKey} [certPem, key] */
    private static function issue(string $cn, ?array $issuer, string $ext, int $days = 365): array
    {
        $opts = ['config' => self::cnf(), 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($opts);
        $csr = openssl_csr_new(['commonName' => $cn, 'organizationName' => 'PKI Ficticia de Testes'], $key, $opts);
        $cert = openssl_csr_sign($csr, $issuer[0] ?? null, $issuer[1] ?? $key, $days, $opts + ['x509_extensions' => $ext], random_int(1, PHP_INT_MAX));
        openssl_x509_export($cert, $pem);

        return [$pem, $key];
    }

    private static function pki(): array
    {
        if (self::$pki === null) {
            $root = self::issue('RAIZ FICTICIA DE TESTES', null, 'v3_ca', 3650);
            $other = self::issue('OUTRA RAIZ NAO CONFIAVEL', null, 'v3_ca', 3650);
            self::$pki = [
                'root' => $root,
                'official' => self::issue('SERVICO FICTICIO DE RETORNO:'.self::SIGNER_CNPJ, $root, 'v3_leaf'),
                'other_cnpj' => self::issue('OUTRO SERVICO:11222333000181', $root, 'v3_leaf'),
                'untrusted' => self::issue('SERVICO FICTICIO DE RETORNO:'.self::SIGNER_CNPJ, $other, 'v3_leaf'),
                'ca_as_signer' => self::issue('AC INTERMEDIARIA:'.self::SIGNER_CNPJ, $root, 'v3_ca'),
            ];
        }

        return self::$pki;
    }

    private function trustRoot(?string $cnpjs = self::SIGNER_CNPJ): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'trust');
        file_put_contents($bundle, self::pki()['root'][0]);
        $this->tmp[] = $bundle;
        config(['esocial.returns.trust_bundle' => $bundle, 'esocial.returns.signer_cnpjs' => (string) $cnpjs]);
    }

    /** Assina um <eSocial> de retorno (enveloped). Opções permitem montar estruturas hostis. */
    private function sign(string $xml, array $signer, array $o = []): string
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $uri = $o['uri'] ?? '';
        $target = $uri === '' ? $doc->documentElement : (new \DOMXPath($doc))->query('//*[@Id="'.substr($uri, 1).'"]')->item(0);
        $digestAlg = $o['digest'] ?? 'http://www.w3.org/2001/04/xmlenc#sha256';
        $digest = base64_encode(hash($digestAlg === 'http://www.w3.org/2000/09/xmldsig#sha1' ? 'sha1' : 'sha256', $target->C14N(), true));
        $transforms = $o['transforms'] ?? '<Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><Transform Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/>';
        $si = '<SignedInfo xmlns="'.self::DS.'"><CanonicalizationMethod Algorithm="'.($o['c14n'] ?? 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315').'"/>'
            .'<SignatureMethod Algorithm="'.($o['sigalg'] ?? 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256').'"/><Reference URI="'.$uri.'"><Transforms>'
            .$transforms.'</Transforms>'.($o['no_transforms'] ?? false ? '' : '').'<DigestMethod Algorithm="'.$digestAlg.'"/><DigestValue>'.$digest.'</DigestValue></Reference></SignedInfo>';
        $siDoc = new DOMDocument;
        $siDoc->loadXML($si);
        openssl_sign($siDoc->documentElement->C14N(), $value, $signer[1], OPENSSL_ALGO_SHA256);
        $cert = preg_replace('/-----[^-]+-----|\s+/', '', $signer[0]);
        if ($o['no_transforms'] ?? false) {
            $si = str_replace('<Transforms></Transforms>', '', $si);
        }
        $sig = '<Signature xmlns="'.self::DS.'">'.$si.'<SignatureValue>'.base64_encode($value).'</SignatureValue><KeyInfo>'
            .($o['keyinfo_extra'] ?? '').'<X509Data><X509Certificate>'.$cert.'</X509Certificate>'.($o['x509_extra'] ?? '').'</X509Data></KeyInfo></Signature>';
        $body = trim(preg_replace('/^<\?xml[^>]*>\s*/', '', $doc->saveXML()));

        return preg_replace('#</eSocial>$#', $sig.($o['after_signature'] ?? '').'</eSocial>', $body);
    }

    private function inspect(string $xml, ?string $expectedId = 'ID1')
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);

        return app(ReturnSignatureVerifier::class)->inspect($doc, $expectedId);
    }

    private function retorno(string $id = 'ID1'): string
    {
        return '<eSocial xmlns="'.config('esocial.communication.event_return_namespace').'"><retornoEvento Id="'.$id.'"><recibo><nrRecibo>1.2.3</nrRecibo></recibo></retornoEvento></eSocial>';
    }

    // ------------------------------------------------------------ verificador (unidade)

    public function test_integrity_and_trust_are_evaluated_separately(): void
    {
        $pki = self::pki();
        $this->assertSame(['valid', 'no_trust_material'], $this->pair($this->inspect($this->sign($this->retorno(), $pki['official']))));

        $this->trustRoot();
        $this->assertSame(['valid', 'trusted'], $this->pair($r = $this->inspect($this->sign($this->retorno(), $pki['official']))));
        $this->assertSame(self::SIGNER_CNPJ, $r->signerDocument);
        $this->assertTrue($r->isOfficial());

        $this->assertSame(['valid', 'untrusted_chain'], $this->pair($this->inspect($this->sign($this->retorno(), $pki['untrusted']))),
            'Assinatura válida de emissor não confiável não é oficial.');
        $this->assertSame(['valid', 'signer_identity_mismatch'], $this->pair($this->inspect($this->sign($this->retorno(), $pki['other_cnpj']))));
        $this->assertSame(['valid', 'signer_not_end_entity'], $this->pair($this->inspect($this->sign($this->retorno(), $pki['ca_as_signer']))));

        $tampered = str_replace('1.2.3', '9.9.9', $this->sign($this->retorno(), $pki['official']));
        $this->assertSame(['invalid', 'not_evaluated'], $this->pair($this->inspect($tampered)));

        $this->trustRoot(''); // âncora sem identidade esperada => sem material suficiente
        $this->assertSame('no_trust_material', $this->inspect($this->sign($this->retorno(), $pki['official']))->trust);
    }

    public function test_hostile_xmldsig_structures_are_rejected(): void
    {
        $this->trustRoot();
        $pki = self::pki();
        $ok = $pki['official'];
        $cases = [
            'referência a outro Id' => [$this->sign($this->retorno('ID2'), $ok, ['uri' => '#ID2']), 'unsafe_structure'],
            'Id duplicado (wrapping)' => [$this->sign(str_replace('<recibo>', '<x Id="ID1"/><recibo>', $this->retorno()), $ok), 'unsafe_structure'],
            'transformação XPath' => [$this->sign($this->retorno(), $ok, ['transforms' => '<Transform Algorithm="http://www.w3.org/TR/1999/REC-xpath-19991116"><XPath>1</XPath></Transform>']), 'unsafe_structure'],
            'transformação desconhecida' => [$this->sign($this->retorno(), $ok, ['transforms' => '<Transform Algorithm="http://www.w3.org/TR/1999/REC-xslt-19991116"/>']), 'unsupported_transforms'],
            'digest SHA-1' => [$this->sign($this->retorno(), $ok, ['digest' => 'http://www.w3.org/2000/09/xmldsig#sha1']), 'unsupported_algorithm'],
            'assinatura RSA-SHA1' => [$this->sign($this->retorno(), $ok, ['sigalg' => 'http://www.w3.org/2000/09/xmldsig#rsa-sha1']), 'unsupported_algorithm'],
            'KeyValue no KeyInfo' => [$this->sign($this->retorno(), $ok, ['keyinfo_extra' => '<KeyValue/>']), 'unsafe_structure'],
            'assinatura fora do fim' => [$this->sign($this->retorno(), $ok, ['after_signature' => '<extra/>']), 'unsafe_structure'],
            'duas assinaturas' => [preg_replace('#(<Signature .*</Signature>)#s', '$1$1', $this->sign($this->retorno(), $ok)), 'unsafe_structure'],
        ];
        foreach ($cases as $name => [$xml, $expected]) {
            $this->assertSame($expected, $this->inspect($xml)->integrity, $name);
        }

        $withDoctype = '<!DOCTYPE eSocial [<!ENTITY x "1">]>'.$this->sign($this->retorno(), $ok);
        $this->assertSame('unsafe_structure', $this->inspect($withDoctype)->integrity, 'DOCTYPE/entidades');
    }

    public function test_official_profile_transforms_are_required_exactly_in_order(): void
    {
        $this->trustRoot();
        $ok = self::pki()['official'];
        $env = '<Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/>';
        $c14 = '<Transform Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/>';
        $cases = [
            'sem elemento Transforms' => [['no_transforms' => true, 'transforms' => ''], 'unsupported_transforms'],
            'Transforms vazio' => [['transforms' => ''], 'unsupported_transforms'],
            'só enveloped' => [['transforms' => $env], 'unsupported_transforms'],
            'só C14N (assinatura não pode ser removida implicitamente)' => [['transforms' => $c14], 'unsupported_transforms'],
            'ordem invertida' => [['transforms' => $c14.$env], 'unsupported_transforms'],
            'enveloped repetida' => [['transforms' => $env.$env.$c14], 'unsupported_transforms'],
            'C14N repetida' => [['transforms' => $env.$c14.$c14], 'unsupported_transforms'],
            'C14N exclusiva' => [['transforms' => $env.'<Transform Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"/>'], 'unsupported_transforms'],
            'transformação com parâmetro' => [['transforms' => $env.'<Transform Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"><x/></Transform>'], 'unsafe_structure'],
            'canonicalização com comentários' => [['c14n' => 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315#WithComments'], 'unsupported_algorithm'],
            'canonicalização exclusiva' => [['c14n' => 'http://www.w3.org/2001/10/xml-exc-c14n#'], 'unsupported_algorithm'],
            'referência por Id (fora do perfil)' => [['uri' => '#ID1'], 'unsafe_structure'],
            'dois certificados (não é EndCertOnly)' => [['x509_extra' => '<X509Certificate>AAAA</X509Certificate>'], 'unsafe_structure'],
            'KeyName adicional' => [['keyinfo_extra' => '<KeyName>x</KeyName>'], 'unsafe_structure'],
        ];
        foreach ($cases as $name => [$opts, $expected]) {
            $this->assertSame($expected, $this->inspect($this->sign($this->retorno(), $ok, $opts))->integrity, $name);
        }
        // Perfil correto segue íntegro e confiável; retornoEvento com Id diferente do esperado é recusado.
        $this->assertSame(['valid', 'trusted'], $this->pair($this->inspect($this->sign($this->retorno(), $ok))));
        $this->assertSame('unsafe_structure', $this->inspect($this->sign($this->retorno('ID9'), $ok))->integrity);
        // Digest correto com SignatureValue de outra chave => inválida.
        $forged = preg_replace('#<SignatureValue>[^<]+#', '<SignatureValue>'.base64_encode(str_repeat(" ", 256)), $this->sign($this->retorno(), $ok));
        $this->assertSame('invalid', $this->inspect($forged)->integrity);
    }

    private function pair($r): array { return [$r->integrity, $r->trust]; }

    // ------------------------------------------------------------ fluxo de consulta (transporte "externo" em memória)

    private function scenario(array $signer, ?callable $mutate = null): array
    {
        $a = $this->setUpTransmissionEnvironment();
        $this->authorizeOwnCertificate($a);
        $event = $this->preparedEvent($a);
        config(['esocial.transmission.enabled' => true]);
        app(S2220TransmissionService::class)->transmit($event, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));
        config(['esocial.transmission.restricted_enabled' => true]);
        $event = $event->fresh();
        $transport = new class($event, $signer, fn ($x, $s) => $this->sign($x, $s), $mutate) implements EsocialTransport {
            public function __construct(private EsocialEvent $e, private array $signer, private \Closure $sign, private ?\Closure $mutate) {}
            public function name(): string { return 'curl'; }
            public function isExternal(): bool { return true; }
            public function send(TransportRequest $r): TransportResponse
            {
                $body = (new SimulatedQueryTransport(app(XsdValidator::class), 'accepted', $this->e))->send($r)->body;
                $ns = preg_quote(config('esocial.communication.event_return_namespace'), '#');
                $body = preg_replace_callback('#<eSocial xmlns="'.$ns.'">.*?</eSocial>#s', fn ($m) => ($this->sign)($m[0], $this->signer), $body);

                return new TransportResponse(200, $this->mutate ? ($this->mutate)($body) : $body, 3);
            }
        };

        return [app(S2220ProcessingQueryService::class)->query($event, $this->operator(), $transport), $event];
    }

    public function test_only_trusted_signer_makes_an_acceptance_official(): void
    {
        $this->trustRoot();
        [$q, $event] = $this->scenario(self::pki()['official']);
        $e = $event->fresh();
        $this->assertSame(['accepted', 'valid', 'trusted', 'esocial_response'], [$q->outcome, $q->return_signature, $q->return_trust, $q->toPublicArray()['origin']]);
        $this->assertTrue($q->toPublicArray()['receipt_official']);
        $this->assertSame([EsocialEvent::ACCEPTED, 'official', 'accepted'], [$e->status, $e->result_source, $e->toPublicArray()['official_validation']]);
    }

    public function test_untrusted_issuer_never_becomes_official(): void
    {
        $this->trustRoot();
        [$q, $event] = $this->scenario(self::pki()['untrusted']);
        $this->assertSame(['invalid_response', 'return_trust_untrusted_chain', false], [$q->outcome, $q->error_code, $q->applied]);
        $this->assertSame([EsocialEvent::RECEIVED, null, 'needs_intervention'], [$event->fresh()->status, $event->fresh()->receipt_number, $event->fresh()->reconciliation_status]);
    }

    public function test_incompatible_signed_response_is_discarded(): void
    {
        $this->trustRoot();
        // Retorno assinado e confiável, mas de outro protocolo: descartado antes de qualquer aceitação.
        [$q, $event] = $this->scenario(self::pki()['official'], fn ($body) => preg_replace('#<protocoloEnvio>[^<]+</protocoloEnvio>#',
            '<protocoloEnvio>1.8.202612.0000000000000000099</protocoloEnvio>', $body, 1));
        $this->assertSame(['mismatch', 'unrecognized_response'], [$q->outcome, $q->toPublicArray()['origin']]);
        $this->assertSame(EsocialEvent::RECEIVED, $event->fresh()->status);
    }

    public function test_no_configuration_can_waive_trust_checks(): void
    {
        $this->assertNull(config('esocial.returns.require_signature'), 'Opção de dispensa removida.');
        config(['esocial.returns' => ['trust_bundle' => null, 'signer_cnpjs' => '', 'require_signature' => false, 'skip_trust' => true]]);
        [$q, $event] = $this->scenario(self::pki()['official']);
        $this->assertSame(['invalid_response', 'no_trust_material'], [$q->outcome, $q->return_trust]);
        $this->assertSame('return_trust_material_missing', $event->fresh()->reconciliation_reason);
    }
}
