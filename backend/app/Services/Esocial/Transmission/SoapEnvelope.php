<?php

namespace App\Services\Esocial\Transmission;

use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * SOAP 1.1 document/literal do WsEnviarLoteEventos-v1_1_0.wsdl (Pacote de Comunicação v1.6):
 *  Envelope (http://schemas.xmlsoap.org/soap/envelope/) / Body / tns:EnviarLoteEventos / tns:loteEventos / [lote]
 *  tns = http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/v1_1_0 (elementFormDefault qualified)
 *  SOAPAction = .../envio/v1_1_0/ServicoEnviarLoteEventos/EnviarLoteEventos ; Content-Type: text/xml; charset=utf-8
 *
 * Retorno: Body / EnviarLoteEventosResponse / EnviarLoteEventosResult / eSocial (retornoEnvio v1_1_0),
 * validado no XSD oficial antes de ser interpretado.
 */
final class SoapEnvelope
{
    public const SOAP11_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    public function __construct(private readonly XsdValidator $xsd)
    {
    }

    public function wrapLote(string $lote): string
    {
        $tns = (string) config('esocial.communication.service_namespace');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="'.self::SOAP11_NS.'" xmlns:v1="'.$tns.'">'
            .'<soapenv:Header/><soapenv:Body><v1:EnviarLoteEventos><v1:loteEventos>'
            .$lote
            .'</v1:loteEventos></v1:EnviarLoteEventos></soapenv:Body></soapenv:Envelope>';
    }

    /** Extrai o lote de um envelope (usado pelo transporte simulado e nos testes). */
    public function extractLote(string $envelope): DOMDocument
    {
        $doc = $this->load($envelope);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', self::SOAP11_NS);
        $xp->registerNamespace('v1', (string) config('esocial.communication.service_namespace'));
        $node = $xp->query('/s:Envelope/s:Body/v1:EnviarLoteEventos/v1:loteEventos/*')->item(0);
        if (! $node instanceof DOMElement) {
            throw new RuntimeException('Envelope sem lote.');
        }
        $lote = new DOMDocument('1.0', 'UTF-8');
        $lote->appendChild($lote->importNode($node, true));

        return $lote;
    }

    /** @throws InvalidResponseException resposta fora do contrato (resultado DESCONHECIDO para quem chama) */
    public function parseEnvioResponse(string $body): EnvioLoteResponse
    {
        $doc = $this->load($body, InvalidResponseException::class);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', self::SOAP11_NS);
        $xp->registerNamespace('r', (string) config('esocial.communication.retorno_namespace'));

        if ($xp->query('/s:Envelope/s:Body/s:Fault')->length > 0) {
            throw new InvalidResponseException('soap_fault', 'O serviço retornou SOAP Fault.');
        }
        $retorno = $xp->query('/s:Envelope/s:Body/*[local-name()="EnviarLoteEventosResponse"]/*[local-name()="EnviarLoteEventosResult"]/r:eSocial')->item(0);
        if (! $retorno instanceof DOMElement) {
            throw new InvalidResponseException('unexpected_structure', 'Resposta sem o retorno do envio do lote.');
        }

        $standalone = new DOMDocument('1.0', 'UTF-8');
        $standalone->appendChild($standalone->importNode($retorno, true));
        $result = $this->xsd->validate($standalone->saveXML(), (string) config('esocial.communication.retorno_xsd'));
        if (! $result->valid) {
            throw new InvalidResponseException('retorno_xsd', 'Retorno do envio fora do XSD oficial.');
        }

        $rx = new DOMXPath($standalone);
        $rx->registerNamespace('r', (string) config('esocial.communication.retorno_namespace'));
        $text = fn (string $path) => ($n = $rx->query($path)->item(0)) ? trim($n->textContent) : null;
        $occurrences = [];
        foreach ($rx->query('//r:ocorrencias/r:ocorrencia') as $o) {
            $get = fn (string $name) => ($n = $rx->query('r:'.$name, $o)->item(0)) ? mb_substr(trim($n->textContent), 0, 500) : null;
            $occurrences[] = ['codigo' => (string) $get('codigo'), 'descricao' => (string) $get('descricao'),
                'tipo' => (string) $get('tipo'), 'localizacao' => $get('localizacao')];
        }

        return new EnvioLoteResponse(
            code: (string) $text('//r:status/r:cdResposta'),
            description: mb_substr((string) $text('//r:status/r:descResposta'), 0, 500),
            protocol: $text('//r:dadosRecepcaoLote/r:protocoloEnvio'),
            receivedAt: $text('//r:dadosRecepcaoLote/r:dhRecepcao'),
            occurrences: $occurrences,
        );
    }

    private function load(string $xml, string $exception = RuntimeException::class): DOMDocument
    {
        $doc = new DOMDocument;
        if (trim($xml) === '' || ! @$doc->loadXML($xml, LIBXML_NONET)) {
            throw $exception === InvalidResponseException::class
                ? new InvalidResponseException('malformed', 'Resposta não é XML válido.')
                : new RuntimeException('XML inválido.');
        }

        return $doc;
    }
}
