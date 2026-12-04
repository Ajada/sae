<?php

namespace App\Services\Esocial\Transmission;

use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/**
 * Consulta ao resultado do processamento do lote — WsConsultarLoteEventos-v1_1_0.wsdl (Pacote v1.6):
 *  Envelope SOAP 1.1 / Body / tns:ConsultarLoteEventos / tns:consulta / eSocial(ConsultaLoteEventos v1_0_0)
 *  tns = http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/consulta/retornoProcessamento/v1_1_0
 *  SOAPAction = .../retornoProcessamento/v1_1_0/ServicoConsultarLoteEventos/ConsultarLoteEventos
 *
 * Retorno: Body / ConsultarLoteEventosResponse / ConsultarLoteEventosResult / eSocial (RetornoProcessamentoLote
 * v1_3_0). Cada evento/retornoEvento contém um eSocial do RetornoEvento v1_3_0. Ambos são validados nos XSDs
 * oficiais ANTES de qualquer interpretação; fora do contrato => InvalidResponseException (nada se conclui).
 * Dados pessoais do retorno (ex.: grupo "contrato" do recibo) não são extraídos.
 */
final class ProcessingQueryEnvelope
{
    /** Formato do protocolo (XSD ConsultaLoteEventos): A.B.NNNNNNNNNNNNNNNNNNN, aceitando o segmento AAAAMM usado na recepção. */
    public const PROTOCOL_PATTERN = '/^[12]\.[1-9]\.(\d{6}\.)?\d{19}$/';

    public function __construct(private readonly XsdValidator $xsd, private readonly ReturnSignatureVerifier $signatures = new ReturnSignatureVerifier)
    {
    }

    /** Mensagem de consulta validada no XSD oficial. */
    public function request(string $protocol): string
    {
        if (! preg_match(self::PROTOCOL_PATTERN, $protocol)) {
            throw new InvalidArgumentException('Protocolo de envio em formato inesperado.');
        }
        $message = '<eSocial xmlns="'.config('esocial.communication.query_namespace').'"><consultaLoteEventos>'
            .'<protocoloEnvio>'.htmlspecialchars($protocol, ENT_XML1).'</protocoloEnvio></consultaLoteEventos></eSocial>';
        if (! $this->xsd->validate($message, (string) config('esocial.communication.query_xsd'))->valid) {
            throw new InvalidArgumentException('Mensagem de consulta fora do XSD oficial.');
        }

        return $message;
    }

    public function wrap(string $message): string
    {
        $tns = (string) config('esocial.communication.query_service_namespace');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="'.SoapEnvelope::SOAP11_NS.'" xmlns:v1="'.$tns.'">'
            .'<soapenv:Header/><soapenv:Body><v1:ConsultarLoteEventos><v1:consulta>'
            .$message
            .'</v1:consulta></v1:ConsultarLoteEventos></soapenv:Body></soapenv:Envelope>';
    }

    /** Protocolo pedido num envelope de consulta (transporte simulado e testes). */
    public function protocolFrom(string $envelope): string
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($envelope, LIBXML_NONET)) {
            throw new InvalidArgumentException('Envelope de consulta inválido.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', SoapEnvelope::SOAP11_NS);
        $xp->registerNamespace('v1', (string) config('esocial.communication.query_service_namespace'));
        $xp->registerNamespace('c', (string) config('esocial.communication.query_namespace'));
        $node = $xp->query('/s:Envelope/s:Body/v1:ConsultarLoteEventos/v1:consulta/c:eSocial/c:consultaLoteEventos/c:protocoloEnvio')->item(0);
        if (! $node) {
            throw new InvalidArgumentException('Envelope sem protocolo.');
        }

        return trim($node->textContent);
    }

    /** @throws InvalidResponseException */
    public function parse(string $body): LoteProcessingResult
    {
        $doc = new DOMDocument;
        if (trim($body) === '' || ! @$doc->loadXML($body, LIBXML_NONET)) {
            throw new InvalidResponseException('malformed', 'Resposta não é XML válido.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('s', SoapEnvelope::SOAP11_NS);
        $xp->registerNamespace('r', (string) config('esocial.communication.processing_namespace'));
        if ($xp->query('/s:Envelope/s:Body/s:Fault')->length > 0) {
            throw new InvalidResponseException('soap_fault', 'O serviço retornou SOAP Fault.');
        }
        $root = $xp->query('/s:Envelope/s:Body/*[local-name()="ConsultarLoteEventosResponse"]/*[local-name()="ConsultarLoteEventosResult"]/r:eSocial')->item(0);
        if (! $root instanceof DOMElement) {
            throw new InvalidResponseException('unexpected_structure', 'Resposta sem o retorno do processamento do lote.');
        }

        // Serializa (não importNode): preserva namespaces exatamente, requisito para conferir assinaturas internas.
        $standalone = new DOMDocument('1.0', 'UTF-8');
        if (! @$standalone->loadXML((string) $doc->saveXML($root), LIBXML_NONET)) {
            throw new InvalidResponseException('unexpected_structure', 'Retorno do processamento ilegível.');
        }
        if (! $this->xsd->validate($standalone->saveXML(), (string) config('esocial.communication.processing_xsd'))->valid) {
            throw new InvalidResponseException('retorno_xsd', 'Retorno do processamento fora do XSD oficial.');
        }

        $rx = new DOMXPath($standalone);
        $rx->registerNamespace('r', (string) config('esocial.communication.processing_namespace'));
        $text = fn (string $path, ?\DOMNode $ctx = null) => ($n = $rx->query($path, $ctx)->item(0)) ? trim($n->textContent) : null;

        $events = [];
        foreach ($rx->query('/r:eSocial/r:retornoProcessamentoLoteEventos/r:retornoEventos/r:evento') as $evento) {
            /** @var DOMElement $evento */
            $id = $evento->getAttribute('Id');
            $inner = $rx->query('r:retornoEvento/*', $evento)->item(0);
            if (! $inner instanceof DOMElement || isset($events[$id])) {
                throw new InvalidResponseException('event_return', 'Retorno de evento ausente ou duplicado.');
            }
            $events[$id] = $this->parseEventReturn($inner, $id, in_array(strtolower($evento->getAttribute('evtDupl')), ['true', '1'], true));
        }

        $base = '/r:eSocial/r:retornoProcessamentoLoteEventos/';

        return new LoteProcessingResult(
            code: (string) $text($base.'r:status/r:cdResposta'),
            description: mb_substr((string) $text($base.'r:status/r:descResposta'), 0, 500),
            estimatedSeconds: ($t = $text($base.'r:status/r:tempoEstimadoConclusao')) !== null ? (int) $t : null,
            protocol: $text($base.'r:dadosRecepcaoLote/r:protocoloEnvio'),
            employerNrInsc: $text($base.'r:ideEmpregador/r:nrInsc'),
            transmitterNrInsc: $text($base.'r:ideTransmissor/r:nrInsc'),
            occurrences: $this->occurrences($rx, $rx->query($base.'r:status/r:ocorrencias/r:ocorrencia'), 'r'),
            events: $events,
        );
    }

    /** RetornoEvento v1_3_0 de um evento: valida no XSD e extrai SOMENTE processamento e recibo (nrRecibo). */
    private function parseEventReturn(DOMElement $inner, string $id, bool $duplicate): array
    {
        // Serializa o nó (não importNode): importNode altera prefixos/namespaces e invalidaria a assinatura do retorno.
        $doc = new DOMDocument('1.0', 'UTF-8');
        if (! @$doc->loadXML((string) $inner->ownerDocument->saveXML($inner), LIBXML_NONET)) {
            throw new InvalidResponseException('event_return', 'Retorno do evento ilegível.');
        }
        if (! $this->xsd->validate($doc->saveXML(), (string) config('esocial.communication.event_return_xsd'))->valid) {
            throw new InvalidResponseException('event_return_xsd', 'Retorno do evento fora do XSD oficial.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('e', (string) config('esocial.communication.event_return_namespace'));
        $evt = $xp->query('/e:eSocial/e:retornoEvento')->item(0);
        if (! $evt instanceof DOMElement || $evt->getAttribute('Id') !== $id) {
            throw new InvalidResponseException('event_return_id', 'Id do retorno do evento não confere com o lote.');
        }
        $text = fn (string $p) => ($n = $xp->query($p, $evt)->item(0)) ? trim($n->textContent) : null;

        return [
            'id' => $id,
            'duplicate' => $duplicate,
            'code' => $text('e:processamento/e:cdResposta'),
            'description' => mb_substr((string) $text('e:processamento/e:descResposta'), 0, 500),
            'receipt' => $text('e:recibo/e:nrRecibo'),
            'processedAt' => $text('e:processamento/e:dhProcessamento'),
            'occurrences' => $this->occurrences($xp, $xp->query('e:processamento/e:ocorrencias/e:ocorrencia', $evt), 'e'),
            // PR 8: integridade e confiança do signatário (ReturnSignatureResult), Id esperado = Id do evento no lote
            'signature' => $this->signatures->inspect($doc, $id),
        ];
    }

    private function occurrences(DOMXPath $xp, \DOMNodeList $nodes, string $prefix): array
    {
        $out = [];
        foreach ($nodes as $o) {
            $get = fn (string $name) => ($n = $xp->query($prefix.':'.$name, $o)->item(0)) ? mb_substr(trim($n->textContent), 0, 500) : null;
            $out[] = ['codigo' => (string) $get('codigo'), 'descricao' => (string) $get('descricao'),
                'tipo' => (string) $get('tipo'), 'localizacao' => $get('localizacao')];
        }

        return $out;
    }
}
