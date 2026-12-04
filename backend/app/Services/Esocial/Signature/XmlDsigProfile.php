<?php

namespace App\Services\Esocial\Signature;

/**
 * Perfil XMLDSig exigido pelo eSocial — Manual de Orientação do Desenvolvedor v1.16 (ago/2026), seção 6.7:
 *  1. XML Digital Signature, formato Enveloped;
 *  3. cadeia "EndCertOnly": só o certificado do usuário final em KeyInfo/X509Data/X509Certificate;
 *  5. RSA-SHA256 (xmldsig-more#rsa-sha256);  6. digest SHA-256 (xmlenc#sha256);
 *  8. transformações: enveloped-signature e C14N 1.0 (REC-xml-c14n-20010315);
 *  exemplo oficial: <Signature xmlns="http://www.w3.org/2000/09/xmldsig#"> (namespace declarado na própria tag),
 *  <Reference URI=""> (o documento inteiro, i.e., o elemento raiz eSocial que contém o evento),
 *  Signature como último filho de <eSocial> (evtMonit.xsd: sequence evtMonit, ds:Signature).
 */
final class XmlDsigProfile
{
    public const DSIG_NS = 'http://www.w3.org/2000/09/xmldsig#';
    public const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    public const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    public const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
    public const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    /** Ordem obrigatória das transformações da referência. */
    public const TRANSFORMS = [self::ENVELOPED, self::C14N];

    /** Referência ao documento inteiro (exemplo oficial do Manual). */
    public const REFERENCE_URI = '';
}
