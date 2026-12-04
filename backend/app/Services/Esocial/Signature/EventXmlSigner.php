<?php

namespace App\Services\Esocial\Signature;

use DOMDocument;
use DOMElement;
use OpenSSLAsymmetricKey;

/**
 * Aplica a assinatura XMLDSig enveloped do eSocial a um evento ainda não assinado (ex.: XML do PR 1).
 *
 * Implementação nativa (DOM C14N + OpenSSL), sem dependência externa, seguindo exatamente o perfil
 * XmlDsigProfile. Recebe certificado e chave JÁ em memória (vindos do DigitalCertificateVault);
 * nada é gravado em disco. O XML do evento não é reformatado: a assinatura é apenas acrescentada
 * como último filho de <eSocial>, preservando o Id original do evento.
 */
final class EventXmlSigner
{
    public function sign(string $unsignedXml, string $certificatePem, OpenSSLAsymmetricKey $privateKey): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;
        if (trim($unsignedXml) === '' || ! @$doc->loadXML($unsignedXml, LIBXML_NONET)) {
            throw new SignatureException('invalid_xml', 'XML do evento inválido ou vazio.');
        }

        $root = $doc->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'eSocial') {
            throw new SignatureException('invalid_xml', 'O elemento raiz deve ser <eSocial>.');
        }
        $events = [];
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI === XmlDsigProfile::DSIG_NS) {
                    throw new SignatureException('already_signed', 'O evento já contém assinatura.');
                }
                $events[] = $child;
            }
        }
        if (count($events) !== 1 || ! str_starts_with($events[0]->localName, 'evt') || ! $events[0]->hasAttribute('Id')) {
            throw new SignatureException('invalid_xml', 'O <eSocial> deve conter exatamente um evento com atributo Id.');
        }
        if (! openssl_x509_check_private_key($certificatePem, $privateKey)) {
            throw new SignatureException('key_mismatch', 'A chave privada não corresponde ao certificado.');
        }

        // 1) Digest da referência URI="" com enveloped + C14N 1.0: como a assinatura ainda não existe,
        //    o resultado das transformações é a forma canônica do documento atual.
        $digest = base64_encode(hash('sha256', $root->C14N(false, false), true));

        // 2) <Signature> com namespace na própria tag (sem prefixo), como no exemplo oficial.
        $signature = $doc->createElementNS(XmlDsigProfile::DSIG_NS, 'Signature');
        $root->appendChild($signature);

        $signedInfo = $this->el($doc, $signature, 'SignedInfo');
        $this->el($doc, $signedInfo, 'CanonicalizationMethod')->setAttribute('Algorithm', XmlDsigProfile::C14N);
        $this->el($doc, $signedInfo, 'SignatureMethod')->setAttribute('Algorithm', XmlDsigProfile::RSA_SHA256);
        $reference = $this->el($doc, $signedInfo, 'Reference');
        $reference->setAttribute('URI', XmlDsigProfile::REFERENCE_URI);
        $transforms = $this->el($doc, $reference, 'Transforms');
        foreach (XmlDsigProfile::TRANSFORMS as $algorithm) {
            $this->el($doc, $transforms, 'Transform')->setAttribute('Algorithm', $algorithm);
        }
        $this->el($doc, $reference, 'DigestMethod')->setAttribute('Algorithm', XmlDsigProfile::SHA256);
        $this->el($doc, $reference, 'DigestValue', $digest);

        // 3) SignatureValue = RSA-SHA256 sobre a forma canônica (C14N 1.0) do SignedInfo no contexto do documento.
        $signatureValue = '';
        if (! openssl_sign($signedInfo->C14N(false, false), $signatureValue, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new SignatureException('sign_failed', 'Falha ao calcular a assinatura.');
        }
        $this->el($doc, $signature, 'SignatureValue', base64_encode($signatureValue));

        // 4) KeyInfo: somente o certificado do usuário final (EndCertOnly), em Base64 do DER.
        $keyInfo = $this->el($doc, $signature, 'KeyInfo');
        $x509Data = $this->el($doc, $keyInfo, 'X509Data');
        $this->el($doc, $x509Data, 'X509Certificate', self::certificateBase64($certificatePem));

        return $doc->saveXML();
    }

    /** Base64 do DER do certificado (conteúdo entre os delimitadores PEM, sem quebras). */
    public static function certificateBase64(string $pem): string
    {
        if (! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            throw new SignatureException('invalid_certificate', 'Certificado PEM inválido.');
        }

        return preg_replace('/\s+/', '', $m[1]);
    }

    private function el(DOMDocument $doc, DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        $node = $doc->createElementNS(XmlDsigProfile::DSIG_NS, $name);
        if ($text !== null) {
            $node->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($node);

        return $node;
    }
}
