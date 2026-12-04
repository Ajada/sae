<?php

namespace App\Services\Esocial\Xml;

use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Exceptions\XsdValidationException;
use DOMDocument;
use DOMElement;

/**
 * Validação de XML contra XSD oficial. Regras:
 *  - XSD ausente/ilegível => exceção (nunca "pula" a validação);
 *  - XML malformado => inválido;
 *  - sem acesso à rede (LIBXML_NONET);
 *  - modo pré-assinatura: o XSD de evento exige <ds:Signature> como último filho de
 *    <eSocial>. Antes da etapa de assinatura, SOMENTE esse erro específico é tolerado,
 *    e o resultado informa signaturePending = true. Qualquer outro erro invalida.
 */
final class XsdValidator
{
    private const DSIG_NS = 'http://www.w3.org/2000/09/xmldsig#';

    public function validate(string $xml, string $xsdPath, bool $allowMissingSignature = false): XsdValidationResult
    {
        if (! is_file($xsdPath) || ! is_readable($xsdPath)) {
            throw XsdSchemaNotFoundException::at($xsdPath);
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            if (trim($xml) === '' || ! $dom->loadXML($xml, LIBXML_NONET)) {
                return new XsdValidationResult(false, $this->collectErrors() ?: [['line' => 0, 'message' => 'XML vazio ou malformado.']], basename($xsdPath));
            }
            libxml_clear_errors();

            $ok = $dom->schemaValidate($xsdPath);
            $errors = $this->collectErrors();

            if ($ok) {
                return new XsdValidationResult(true, [], basename($xsdPath));
            }

            if ($errors === []) {
                // Falha sem diagnóstico (ex.: esquema que não pôde ser compilado): tratar como inválido.
                $errors = [['line' => 0, 'message' => 'Falha na validação XSD sem detalhes do libxml.']];
            }

            if ($allowMissingSignature && $this->onlyMissingSignature($dom, $errors)) {
                return new XsdValidationResult(true, [], basename($xsdPath), signaturePending: true);
            }

            return new XsdValidationResult(false, $errors, basename($xsdPath));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @throws XsdValidationException */
    public function assertValid(string $xml, string $xsdPath, bool $allowMissingSignature = false): XsdValidationResult
    {
        $result = $this->validate($xml, $xsdPath, $allowMissingSignature);
        if (! $result->valid) {
            throw new XsdValidationException($result);
        }

        return $result;
    }

    /** @return list<array{line: int, message: string}> */
    private function collectErrors(): array
    {
        $errors = [];
        foreach (libxml_get_errors() as $error) {
            $errors[] = ['line' => (int) $error->line, 'message' => trim($error->message)];
        }

        return $errors;
    }

    /**
     * Verdadeiro apenas se: há exatamente um erro, ele é o "Missing child element(s)"
     * esperando ds:Signature no elemento raiz eSocial, e o documento de fato não tem
     * assinatura como filho da raiz.
     *
     * @param list<array{line: int, message: string}> $errors
     */
    private function onlyMissingSignature(DOMDocument $dom, array $errors): bool
    {
        if (count($errors) !== 1) {
            return false;
        }

        $expected = '/^Element \'\{http:\/\/www\.esocial\.gov\.br\/schema\/evt\/[A-Za-z]+\/v_S_\d{2}_\d{2}_\d{2}\}eSocial\': '
            .'Missing child element\(s\)\. Expected is \( \{http:\/\/www\.w3\.org\/2000\/09\/xmldsig#\}Signature \)\.$/';
        if (! preg_match($expected, $errors[0]['message'])) {
            return false;
        }

        $root = $dom->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'eSocial') {
            return false;
        }

        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::DSIG_NS) {
                return false;
            }
        }

        return true;
    }
}
