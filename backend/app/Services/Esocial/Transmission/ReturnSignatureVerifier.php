<?php

namespace App\Services\Esocial\Transmission;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

/**
 * Conferência da assinatura XMLDSig de um RetornoEvento (PR 7/8).
 *
 * Fontes: Manual do Desenvolvedor v1.16 — 8.6 (retorno assinado quando o evento é aceito, no "Padrão de
 * Assinatura Digital" da seção 6.7: enveloped, C14N, RSA-SHA256, SHA-256) e 9.10 (cadeia ICP-Brasil dos
 * serviços). O Manual NÃO identifica o titular do certificado que assina os retornos: a identidade esperada
 * (CNPJ) precisa ser configurada a partir de fonte oficial. Sem ela, nada é confiável.
 *
 * 1) INTEGRIDADE (estrutura endurecida contra "signature wrapping" e transformações perigosas):
 *    - sem DOCTYPE/entidades; uma única ds:Signature, último filho do <eSocial>; um único SignedInfo e Reference;
 *    - Reference URI "" (documento) ou "#Id" do retornoEvento esperado; Ids únicos no documento;
 *    - transformações: somente enveloped e C14N (inclusiva ou exclusiva), no máximo uma de cada, nada de XPath/XSLT;
 *    - algoritmos: RSA-SHA256 e SHA-256 (SHA-1 recusado); KeyInfo somente X509Data/X509Certificate;
 *    - digest e SignatureValue conferidos com a chave do certificado embutido.
 * 2) CONFIANÇA no signatário (só se a integridade for válida):
 *    - âncoras em esocial.returns.trust_bundle (PEM com raiz ICP-Brasil e intermediárias) — a cadeia é montada
 *      SOMENTE com esse arquivo; certificados extras embutidos no XML não são usados como intermediárias;
 *    - certificado de usuário final (não AC), uso de chave compatível com assinatura, dentro da validade;
 *    - CNPJ do titular entre esocial.returns.signer_cnpjs.
 *    Não verificado (pendência): LCR/OCSP.
 */
final class ReturnSignatureVerifier
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const C14N = [
        'http://www.w3.org/TR/2001/REC-xml-c14n-20010315' => [false, false],
        'http://www.w3.org/2001/10/xml-exc-c14n#' => [true, false],
    ];
    private const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    private const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
    private const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';
    private const C14N_INCLUSIVE = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    /** Perfil oficial (Manual v1.16, 6.7): exatamente estas transformações, nesta ordem. */
    private const PROFILE_TRANSFORMS = [self::ENVELOPED, self::C14N_INCLUSIVE];

    public function inspect(DOMDocument $doc, ?string $expectedId = null): ReturnSignatureResult
    {
        try {
            [$integrity, $certB64] = $this->integrity($doc, $expectedId);
        } catch (Throwable) {
            return new ReturnSignatureResult('invalid');
        }
        if ($integrity !== 'valid') {
            return new ReturnSignatureResult($integrity);
        }

        return $this->trust($certB64);
    }

    /** @return array{0:string, 1:?string} */
    private function integrity(DOMDocument $doc, ?string $expectedId): array
    {
        if ($doc->doctype !== null) {
            return ['unsafe_structure', null];
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('ds', self::DS);
        $root = $doc->documentElement;
        $all = $xp->query('//ds:Signature');
        if ($all->length === 0) {
            return ['missing', null];
        }
        $sig = $all->item(0);
        if ($all->length !== 1 || $sig->parentNode !== $root || $root->lastElementChild !== $sig) {
            return ['unsafe_structure', null];
        }
        // Ids únicos: impede que a referência aponte para um nó diferente do que será interpretado.
        $ids = [];
        foreach ($xp->query('//@Id') as $attr) {
            if (isset($ids[$attr->nodeValue])) {
                return ['unsafe_structure', null];
            }
            $ids[$attr->nodeValue] = true;
        }
        $signedInfos = $xp->query('ds:SignedInfo', $sig);
        $refs = $xp->query('ds:SignedInfo/ds:Reference', $sig);
        if ($signedInfos->length !== 1 || $refs->length !== 1) {
            return ['unsafe_structure', null];
        }
        /** @var DOMElement $signedInfo */
        $signedInfo = $signedInfos->item(0);
        $c14nAlg = $xp->query('ds:CanonicalizationMethod/@Algorithm', $signedInfo)->item(0)?->nodeValue;
        $sigAlg = $xp->query('ds:SignatureMethod/@Algorithm', $signedInfo)->item(0)?->nodeValue;
        /** @var DOMElement $ref */
        $ref = $refs->item(0);
        $digestAlg = $xp->query('ds:DigestMethod/@Algorithm', $ref)->item(0)?->nodeValue;
        // PR 9A: perfil oficial (Manual 6.7) — C14N 1.0 inclusiva sem comentários, RSA-SHA256, SHA-256.
        if ($c14nAlg !== self::C14N_INCLUSIVE || $sigAlg !== self::RSA_SHA256 || $digestAlg !== self::SHA256) {
            return ['unsupported_algorithm', null];
        }

        // PR 9A: transformações EXATAMENTE [enveloped-signature, C14N 1.0], nessa ordem, sem parâmetros.
        // Ausentes, repetidas, fora de ordem ou inesperadas => recusa. A assinatura só é retirada do cálculo
        // do digest porque o perfil declara e exige a transformação enveloped.
        $transformsNodes = $xp->query('ds:Transforms', $ref);
        if ($transformsNodes->length !== 1) {
            return ['unsupported_transforms', null];
        }
        $transforms = [];
        foreach ($xp->query('ds:Transforms/*', $ref) as $t) {
            /** @var DOMElement $t */
            if ($t->namespaceURI !== self::DS || $t->localName !== 'Transform' || $t->childNodes->length > 0) {
                return ['unsafe_structure', null]; // parâmetros (XPath/XSLT etc.) ou elementos estranhos
            }
            $transforms[] = $t->getAttribute('Algorithm');
        }
        if ($transforms !== self::PROFILE_TRANSFORMS) {
            return ['unsupported_transforms', null];
        }

        // KeyInfo (EndCertOnly): exatamente um X509Data com exatamente um X509Certificate.
        $keyInfoChildren = $xp->query('ds:KeyInfo/*', $sig);
        $certs = $xp->query('ds:KeyInfo/ds:X509Data/*', $sig);
        if ($keyInfoChildren->length !== 1 || $keyInfoChildren->item(0)->localName !== 'X509Data'
            || $certs->length !== 1 || $certs->item(0)->localName !== 'X509Certificate') {
            return ['unsafe_structure', null];
        }

        // Referência: documento inteiro (URI=""), como no perfil oficial. Referências a Ids ou externas são recusadas.
        if (! $ref->hasAttribute('URI') || $ref->getAttribute('URI') !== '') {
            return ['unsafe_structure', null];
        }
        if ($expectedId !== null) {
            $evt = $root->firstElementChild;
            if (! $evt instanceof DOMElement || $evt->localName !== 'retornoEvento' || $evt->getAttribute('Id') !== $expectedId) {
                return ['unsafe_structure', null];
            }
        }
        $copy = new DOMDocument;
        $copy->loadXML($doc->saveXML(), LIBXML_NONET);
        $cx = new DOMXPath($copy);
        $cx->registerNamespace('ds', self::DS);
        $copySig = $cx->query('/*/ds:Signature')->item(0);
        $copySig->parentNode->removeChild($copySig); // transformação enveloped (exigida acima)
        $target = $copy->documentElement;
        $exclusive = false;

        $digest = base64_encode(hash('sha256', $target->C14N($exclusive, false), true));
        $expected = preg_replace('/\s+/', '', (string) $xp->query('ds:DigestValue', $ref)->item(0)?->textContent);
        if ($expected === '' || ! hash_equals($expected, $digest)) {
            return ['invalid', null];
        }

        [$siExclusive, $siComments] = self::C14N[$c14nAlg];
        $value = base64_decode(preg_replace('/\s+/', '', (string) $xp->query('ds:SignatureValue', $sig)->item(0)?->textContent), true);
        $certB64 = preg_replace('/\s+/', '', (string) $certs->item(0)->textContent);
        $key = $value === false || $certB64 === '' ? false : openssl_pkey_get_public($this->pem($certB64));
        if ($key === false) {
            return ['invalid', null];
        }

        return [openssl_verify($signedInfo->C14N($siExclusive, $siComments), $value, $key, OPENSSL_ALGO_SHA256) === 1 ? 'valid' : 'invalid', $certB64];
    }

    private function trust(string $certB64): ReturnSignatureResult
    {
        $pem = $this->pem($certB64);
        $info = openssl_x509_parse($pem) ?: [];
        $subject = mb_substr((string) ($info['name'] ?? ''), 0, 200);
        $document = $this->holderDocument($info);
        $result = fn (string $trust) => new ReturnSignatureResult('valid', $trust, $subject, $document);

        $bundle = (string) config('esocial.returns.trust_bundle');
        $signers = array_values(array_filter(array_map(fn ($v) => preg_replace('/\D/', '', $v), explode(',', (string) config('esocial.returns.signer_cnpjs')))));
        if ($bundle === '' || ! is_readable($bundle) || ! str_contains((string) file_get_contents($bundle), 'BEGIN CERTIFICATE') || $signers === []) {
            return $result('no_trust_material');
        }
        if (openssl_x509_checkpurpose($pem, X509_PURPOSE_ANY, [$bundle]) !== true) {
            return $result('untrusted_chain');
        }
        if (str_contains(strtoupper((string) ($info['extensions']['basicConstraints'] ?? '')), 'CA:TRUE')) {
            return $result('signer_not_end_entity');
        }
        $usage = (string) ($info['extensions']['keyUsage'] ?? '');
        if ($usage !== '' && ! str_contains($usage, 'Digital Signature') && ! str_contains($usage, 'Non Repudiation')) {
            return $result('signer_key_usage');
        }
        $now = time();
        if (($info['validFrom_time_t'] ?? PHP_INT_MAX) > $now || ($info['validTo_time_t'] ?? 0) < $now) {
            return $result('signer_expired');
        }
        if ($document === null || ! in_array($document, $signers, true)) {
            return $result('signer_identity_mismatch');
        }

        return $result('trusted');
    }

    /** CNPJ do titular: padrão ICP-Brasil "NOME:CNPJ" no CN (ou 14 dígitos isolados no assunto). */
    private function holderDocument(array $info): ?string
    {
        $cn = (string) ($info['subject']['CN'] ?? '');
        if (preg_match('/:(\d{14})$/', $cn, $m)) {
            return $m[1];
        }
        if (preg_match('/(?<!\d)(\d{14})(?!\d)/', (string) ($info['name'] ?? ''), $m)) {
            return $m[1];
        }

        return null;
    }

    private function pem(string $certB64): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split($certB64, 64, "\n")."-----END CERTIFICATE-----\n";
    }
}
