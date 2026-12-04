<?php

namespace App\Services\Esocial\Transmission;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

/**
 * Conferência da assinatura XMLDSig de um RetornoEvento (PR 7). O Manual (8.6) informa que o retorno é
 * assinado quando o evento é aceito; o XSD permite ds:Signature como último filho de <eSocial>.
 *
 * Confere: posição única da assinatura, algoritmos permitidos, referência ao documento ("") ou ao Id do
 * retornoEvento, transformações (enveloped + C14N), digest e valor da assinatura com o certificado embutido.
 * NÃO confere: cadeia ICP-Brasil, LCR nem se o certificado pertence ao eSocial/Serpro — "valid" significa
 * criptograficamente íntegro, não confiança institucional (pendência antes da produção).
 *
 * Resultado: valid | missing | invalid | unsupported_algorithm
 */
final class ReturnSignatureVerifier
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const C14N = [
        'http://www.w3.org/TR/2001/REC-xml-c14n-20010315' => [false, false],
        'http://www.w3.org/TR/2001/REC-xml-c14n-20010315#WithComments' => [false, true],
        'http://www.w3.org/2001/10/xml-exc-c14n#' => [true, false],
    ];
    private const SIGNATURE = [
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => OPENSSL_ALGO_SHA256,
        'http://www.w3.org/2000/09/xmldsig#rsa-sha1' => OPENSSL_ALGO_SHA1,
    ];
    private const DIGEST = ['http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256', 'http://www.w3.org/2000/09/xmldsig#sha1' => 'sha1'];
    private const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    public function inspect(DOMDocument $doc): string
    {
        try {
            $xp = new DOMXPath($doc);
            $xp->registerNamespace('ds', self::DS);
            $root = $doc->documentElement;
            $all = $xp->query('//ds:Signature');
            if ($all->length === 0) {
                return 'missing';
            }
            $sig = $all->item(0);
            if ($all->length !== 1 || $sig->parentNode !== $root) {
                return 'invalid';
            }
            $signedInfo = $xp->query('ds:SignedInfo', $sig)->item(0);
            $c14nAlg = $xp->query('ds:SignedInfo/ds:CanonicalizationMethod/@Algorithm', $sig)->item(0)?->nodeValue;
            $sigAlg = $xp->query('ds:SignedInfo/ds:SignatureMethod/@Algorithm', $sig)->item(0)?->nodeValue;
            $refs = $xp->query('ds:SignedInfo/ds:Reference', $sig);
            if (! $signedInfo instanceof DOMElement || $refs->length !== 1) {
                return 'invalid';
            }
            if (! isset(self::C14N[$c14nAlg], self::SIGNATURE[$sigAlg])) {
                return 'unsupported_algorithm';
            }
            /** @var DOMElement $ref */
            $ref = $refs->item(0);
            $digestAlg = $xp->query('ds:DigestMethod/@Algorithm', $ref)->item(0)?->nodeValue;
            if (! isset(self::DIGEST[$digestAlg])) {
                return 'unsupported_algorithm';
            }
            [$exclusive, $comments] = [false, false];
            foreach ($xp->query('ds:Transforms/ds:Transform/@Algorithm', $ref) as $t) {
                if ($t->nodeValue === self::ENVELOPED) {
                    continue;
                }
                if (! isset(self::C14N[$t->nodeValue])) {
                    return 'unsupported_algorithm';
                }
                [$exclusive, $comments] = self::C14N[$t->nodeValue];
            }

            // Digest: documento sem a assinatura (enveloped), no nó referenciado.
            $copy = new DOMDocument;
            $copy->loadXML($doc->saveXML(), LIBXML_NONET);
            $cx = new DOMXPath($copy);
            $cx->registerNamespace('ds', self::DS);
            $copySig = $cx->query('//ds:Signature')->item(0);
            $copySig->parentNode->removeChild($copySig);
            $uri = $ref->getAttribute('URI');
            if ($uri === '') {
                $target = $copy->documentElement;
            } elseif (str_starts_with($uri, '#') && preg_match('/^#[A-Za-z_][\w.-]*$/', $uri)) {
                $nodes = $cx->query('//*[@Id="'.substr($uri, 1).'"]');
                if ($nodes->length !== 1) {
                    return 'invalid';
                }
                $target = $nodes->item(0);
            } else {
                return 'invalid';
            }
            $digest = base64_encode(hash(self::DIGEST[$digestAlg], $target->C14N($exclusive, $comments), true));
            $expected = preg_replace('/\s+/', '', (string) $xp->query('ds:DigestValue', $ref)->item(0)?->textContent);
            if (! hash_equals($expected, $digest)) {
                return 'invalid';
            }

            [$siExclusive, $siComments] = self::C14N[$c14nAlg];
            $value = base64_decode(preg_replace('/\s+/', '', (string) $xp->query('ds:SignatureValue', $sig)->item(0)?->textContent), true);
            $certB64 = preg_replace('/\s+/', '', (string) $xp->query('ds:KeyInfo/ds:X509Data/ds:X509Certificate', $sig)->item(0)?->textContent);
            if ($value === false || $certB64 === '') {
                return 'invalid';
            }
            $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($certB64, 64, "\n")."-----END CERTIFICATE-----\n";
            $key = openssl_pkey_get_public($pem);
            if ($key === false) {
                return 'invalid';
            }

            return openssl_verify($signedInfo->C14N($siExclusive, $siComments), $value, $key, self::SIGNATURE[$sigAlg]) === 1 ? 'valid' : 'invalid';
        } catch (Throwable) {
            return 'invalid';
        }
    }
}
