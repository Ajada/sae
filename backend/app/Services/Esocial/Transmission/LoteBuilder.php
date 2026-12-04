<?php

namespace App\Services\Esocial\Transmission;

use App\Services\Esocial\Xml\XsdValidator;
use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Monta o lote EnvioLoteEventos v1_1_1 (Pacote de Comunicação v1.6; Manual do Desenvolvedor v1.16, 7.5.9):
 *  <eSocial xmlns=".../lote/eventos/envio/v1_1_1"><envioLoteEventos grupo="2">
 *    <ideEmpregador/><ideTransmissor/><eventos><evento Id="..."> [evento assinado] </evento></eventos>
 *  </envioLoteEventos></eSocial>
 *
 * - 1 a 50 eventos, todos do mesmo empregador e grupo (S-2220: grupo 2, eventos não periódicos);
 * - ideTransmissor deve ser o CNPJ/CPF do certificado usado na conexão TLS (regra 607);
 * - o XML assinado é inserido BYTE A BYTE (sem reserializar), para não alterar a forma canônica assinada;
 * - o lote é validado no XSD oficial antes de qualquer envio.
 */
final class LoteBuilder
{
    public const GROUP_NON_PERIODIC = 2;
    public const MAX_EVENTS = 50;

    public function __construct(private readonly XsdValidator $xsd)
    {
    }

    /** @param list<string> $signedEvents XML de cada evento assinado (com ou sem declaração XML) */
    public function build(array $signedEvents, int $employerTpInsc, string $employerNrInsc, int $transmitterTpInsc, string $transmitterNrInsc,
        int $group = self::GROUP_NON_PERIODIC): string
    {
        if ($signedEvents === [] || count($signedEvents) > self::MAX_EVENTS) {
            throw new RuntimeException('O lote deve ter de 1 a 50 eventos.');
        }
        foreach ([$employerNrInsc, $transmitterNrInsc] as $nr) {
            if (! preg_match('/^\d{8,15}$/', $nr)) {
                throw new RuntimeException('Número de inscrição inválido para o lote.');
            }
        }

        $events = '';
        foreach ($signedEvents as $xml) {
            $fragment = preg_replace('/^\xEF\xBB\xBF/', '', $xml);
            $fragment = trim((string) preg_replace('/^\s*<\?xml[^>]*\?>\s*/', '', $fragment));
            $id = $this->eventId($fragment);
            $events .= '<evento Id="'.$id.'">'.$fragment.'</evento>';
        }

        $ns = (string) config('esocial.communication.lote_namespace');
        $lote = '<eSocial xmlns="'.$ns.'"><envioLoteEventos grupo="'.$group.'">'
            .'<ideEmpregador><tpInsc>'.$employerTpInsc.'</tpInsc><nrInsc>'.$employerNrInsc.'</nrInsc></ideEmpregador>'
            .'<ideTransmissor><tpInsc>'.$transmitterTpInsc.'</tpInsc><nrInsc>'.$transmitterNrInsc.'</nrInsc></ideTransmissor>'
            .'<eventos>'.$events.'</eventos></envioLoteEventos></eSocial>';

        $result = $this->xsd->validate($lote, (string) config('esocial.communication.lote_xsd'));
        if (! $result->valid) {
            throw new RuntimeException('Lote incompatível com o XSD oficial: '.($result->errors[0]['message'] ?? 'erro'));
        }

        return $lote;
    }

    /** Id do evento assinado (atributo Id do evt*). Garante que o atributo do <evento> coincide. */
    private function eventId(string $eventXml): string
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($eventXml, LIBXML_NONET) || $doc->documentElement?->localName !== 'eSocial') {
            throw new RuntimeException('Evento assinado inválido para o lote.');
        }
        foreach ($doc->documentElement->childNodes as $child) {
            if ($child instanceof DOMElement && str_starts_with($child->localName, 'evt') && $child->hasAttribute('Id')) {
                return $child->getAttribute('Id');
            }
        }
        throw new RuntimeException('Evento sem atributo Id.');
    }
}
