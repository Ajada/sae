<?php

namespace App\Services\Esocial\Signature;

use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Support\EventIdGenerator;
use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

/**
 * Verificação local e independente de um evento eSocial assinado (perfil XmlDsigProfile).
 *
 * Verifica: estrutura e posição da <Signature>; algoritmos e transformações exigidos; Reference URI="";
 * Id do evento (formato e, opcionalmente, valor esperado); DigestValue; SignatureValue (RSA-SHA256) com a
 * chave pública do certificado embutido; certificado embutido (único, esperado e dentro da validade);
 * e XSD ESTRITO (com ds:Signature obrigatória).
 *
 * Qualquer alteração no XML após a assinatura invalida o digest e/ou a assinatura.
 * Não verifica cadeia ICP-Brasil/LCR nem aceitação pelo governo (SignatureVerificationResult::trust()).
 */
final class EventSignatureVerifier
{
    public function __construct(private readonly XsdValidator $xsd)
    {
    }

    public function verify(string $signedXml, string $xsdPath, ?string $expectedEventId = null, ?string $expectedThumbprint = null): SignatureVerificationResult
    {
        $checks = [];
        $add = function (string $code, bool $ok, string $message) use (&$checks): bool {
            $checks[$code] = ['ok' => $ok, 'message' => $message];

            return $ok;
        };

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        if (trim($signedXml) === '' || ! @$doc->loadXML($signedXml, LIBXML_NONET)) {
            $add('xml_well_formed', false, 'XML malformado ou vazio.');

            return new SignatureVerificationResult(false, $checks, null, null);
        }
        $add('xml_well_formed', true, 'XML bem formado.');

        $root = $doc->documentElement;
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('ds', XmlDsigProfile::DSIG_NS);

        // --- Estrutura e evento
        $eventId = null;
        $evt = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI !== XmlDsigProfile::DSIG_NS) {
                $evt = $evt === null ? $child : false;
            }
        }
        if ($root->localName === 'eSocial' && $evt instanceof DOMElement && $evt->hasAttribute('Id')) {
            $eventId = $evt->getAttribute('Id');
            $add('event_id_format', EventIdGenerator::isValid($eventId), 'Id do evento no formato oficial (36 posições).');
            if ($expectedEventId !== null) {
                $add('event_id_expected', hash_equals($expectedEventId, $eventId), 'Id do evento igual ao gerado pelo S.A.E.');
            }
        } else {
            $add('event_structure', false, 'Raiz <eSocial> deve conter exatamente um evento com Id.');
        }

        $signatures = $xp->query('//ds:Signature');
        $signature = $signatures->length === 1 ? $signatures->item(0) : null;
        $lastChild = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $lastChild = $child;
            }
        }
        $placed = $signature instanceof DOMElement && $signature->parentNode === $root && $lastChild === $signature
            && $signature->prefix === '' && $signature->lookupNamespaceURI(null) === XmlDsigProfile::DSIG_NS;
        if (! $add('signature_placement', $placed, 'Uma única <Signature>, último filho de <eSocial>, com namespace na própria tag.')) {
            return $this->finish($checks, $eventId, null);
        }

        // --- SignedInfo: algoritmos, referência e transformações exigidos
        $q = fn (string $path) => $xp->query($path, $signature);
        $signedInfo = $q('ds:SignedInfo')->item(0);
        $references = $q('ds:SignedInfo/ds:Reference');
        $reference = $references->length === 1 ? $references->item(0) : null;
        $transforms = [];
        foreach ($q('ds:SignedInfo/ds:Reference/ds:Transforms/ds:Transform') as $t) {
            $transforms[] = $t->getAttribute('Algorithm');
        }
        $add('algorithms', $signedInfo
            && $q('ds:SignedInfo/ds:CanonicalizationMethod')->item(0)?->getAttribute('Algorithm') === XmlDsigProfile::C14N
            && $q('ds:SignedInfo/ds:SignatureMethod')->item(0)?->getAttribute('Algorithm') === XmlDsigProfile::RSA_SHA256
            && $q('ds:SignedInfo/ds:Reference/ds:DigestMethod')->item(0)?->getAttribute('Algorithm') === XmlDsigProfile::SHA256,
            'C14N 1.0, RSA-SHA256 e SHA-256, conforme o Manual do Desenvolvedor.');
        $add('reference_uri', $reference instanceof DOMElement && $reference->hasAttribute('URI')
            && $reference->getAttribute('URI') === XmlDsigProfile::REFERENCE_URI,
            'Uma única referência, URI="" (documento inteiro, incluindo o evento identificado).');
        $add('transforms', $transforms === XmlDsigProfile::TRANSFORMS, 'Transformações enveloped-signature e C14N 1.0, nessa ordem.');

        // --- Certificado embutido (EndCertOnly)
        $certNodes = $q('ds:KeyInfo/ds:X509Data/ds:X509Certificate');
        $keyInfoChildren = $q('ds:KeyInfo/*')->length;
        $x509Children = $q('ds:KeyInfo/ds:X509Data/*')->length;
        $pem = null;
        $certificate = null;
        if ($certNodes->length === 1 && $keyInfoChildren === 1 && $x509Children === 1) {
            $b64 = preg_replace('/\s+/', '', (string) $certNodes->item(0)->textContent);
            $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($b64, 64, "\n")."-----END CERTIFICATE-----\n";
            $parsed = @openssl_x509_parse($pem);
            if (is_array($parsed)) {
                $certificate = [
                    'subject_cn' => is_array($parsed['subject']['CN'] ?? null) ? end($parsed['subject']['CN']) : ($parsed['subject']['CN'] ?? null),
                    'thumbprint_sha256' => (string) openssl_x509_fingerprint($pem, 'sha256'),
                    'valid_from' => gmdate('c', $parsed['validFrom_time_t']),
                    'valid_until' => gmdate('c', $parsed['validTo_time_t']),
                ];
            } else {
                $pem = null;
            }
        }
        $add('certificate_embedded', $pem !== null, 'Somente o certificado do usuário final em KeyInfo/X509Data/X509Certificate.');
        if ($certificate) {
            $now = time();
            $add('certificate_time_valid', strtotime($certificate['valid_from']) <= $now && $now <= strtotime($certificate['valid_until']),
                'Certificado dentro do prazo de validade.');
            if ($expectedThumbprint !== null) {
                $add('certificate_expected', hash_equals(strtolower($expectedThumbprint), $certificate['thumbprint_sha256']),
                    'Certificado embutido é o certificado autorizado no S.A.E.');
            }
        }

        // --- Digest: aplica enveloped (remove a assinatura) + C14N 1.0 sobre o documento inteiro
        $digestNode = $q('ds:SignedInfo/ds:Reference/ds:DigestValue')->item(0);
        $copy = new DOMDocument('1.0', 'UTF-8');
        $copy->preserveWhiteSpace = true;
        $copy->loadXML($signedXml, LIBXML_NONET);
        $copyXp = new DOMXPath($copy);
        $copyXp->registerNamespace('ds', XmlDsigProfile::DSIG_NS);
        foreach ($copyXp->query('/*/ds:Signature') as $s) {
            $s->parentNode->removeChild($s);
        }
        $computed = base64_encode(hash('sha256', $copy->documentElement->C14N(false, false), true));
        $add('digest', $digestNode !== null && hash_equals(trim($digestNode->textContent), $computed),
            'DigestValue confere com o conteúdo do documento (nenhuma alteração após a assinatura).');

        // --- Assinatura RSA-SHA256 sobre o SignedInfo canonicalizado, com a chave pública do certificado embutido
        $sigNode = $q('ds:SignatureValue')->item(0);
        $cryptoOk = false;
        if ($signedInfo && $sigNode && $pem) {
            $raw = base64_decode(preg_replace('/\s+/', '', $sigNode->textContent), true);
            $public = @openssl_pkey_get_public($pem);
            $cryptoOk = $raw !== false && $public !== false
                && openssl_verify($signedInfo->C14N(false, false), $raw, $public, OPENSSL_ALGO_SHA256) === 1;
            while (openssl_error_string() !== false) {
                // descarta a fila de erros do OpenSSL
            }
        }
        $add('signature_value', $cryptoOk, 'Assinatura RSA-SHA256 válida para a chave pública do certificado embutido.');

        // --- XSD estrito (exige ds:Signature)
        try {
            $result = $this->xsd->validate($signedXml, $xsdPath, allowMissingSignature: false);
            $add('xsd_strict', $result->valid, $result->valid ? 'XML assinado válido no XSD oficial (modo estrito).'
                : 'XSD: '.($result->errors[0]['message'] ?? 'inválido'));
        } catch (XsdSchemaNotFoundException $e) {
            $add('xsd_strict', false, $e->getMessage());
        } catch (Throwable) {
            $add('xsd_strict', false, 'Falha na validação XSD.');
        }

        return $this->finish($checks, $eventId, $certificate);
    }

    private function finish(array $checks, ?string $eventId, ?array $certificate): SignatureVerificationResult
    {
        $valid = $checks !== [] && ! in_array(false, array_column($checks, 'ok'), true);

        return new SignatureVerificationResult($valid, $checks, $eventId, $certificate);
    }
}
