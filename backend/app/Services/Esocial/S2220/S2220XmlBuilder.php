<?php

namespace App\Services\Esocial\S2220;

use App\Services\Esocial\S2220\Data\Exame;
use App\Services\Esocial\S2220\Data\S2220Event;
use DOMDocument;
use DOMElement;

/**
 * Monta o XML do S-2220 (evtMonit) com DOMDocument, na ordem de elementos do
 * evtMonit.xsd (S-1.3). Não assina: o <ds:Signature> exigido pelo XSD será
 * acrescentado na etapa de assinatura (PR futuro).
 *
 * Saída sem indentação, para não alterar o conteúdo canonicalizado na assinatura.
 */
final class S2220XmlBuilder
{
    public const XML_NAMESPACE = 'http://www.esocial.gov.br/schema/evt/evtMonit/v_S_01_03_00';

    /** ideEvento/procEmi = 1 (aplicativo do empregador). */
    public const PROC_EMI = 1;

    private DOMDocument $doc;

    public function build(S2220Event $event, string $eventId, string $verProc): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = false;
        $this->doc->preserveWhiteSpace = false;

        $root = $this->doc->createElementNS(self::XML_NAMESPACE, 'eSocial');
        $this->doc->appendChild($root);

        $evt = $this->el($root, 'evtMonit');
        $evt->setAttribute('Id', $eventId);

        $ide = $this->el($evt, 'ideEvento');
        $this->el($ide, 'indRetif', $event->ideEvento->indRetif->value);
        if ($event->ideEvento->nrRecibo !== null) {
            $this->el($ide, 'nrRecibo', $event->ideEvento->nrRecibo);
        }
        $this->el($ide, 'tpAmb', $event->ideEvento->tpAmb->value);
        $this->el($ide, 'procEmi', self::PROC_EMI);
        $this->el($ide, 'verProc', $verProc);

        $emp = $this->el($evt, 'ideEmpregador');
        $this->el($emp, 'tpInsc', $event->ideEmpregador->tpInsc->value);
        $this->el($emp, 'nrInsc', $event->ideEmpregador->nrInsc);

        $vin = $this->el($evt, 'ideVinculo');
        $this->el($vin, 'cpfTrab', $event->ideVinculo->cpfTrab);
        $this->opt($vin, 'matricula', $event->ideVinculo->matricula);
        $this->opt($vin, 'codCateg', $event->ideVinculo->codCateg);

        $ex = $this->el($evt, 'exMedOcup');
        $this->el($ex, 'tpExameOcup', $event->tpExameOcup->value);

        $aso = $this->el($ex, 'aso');
        $this->el($aso, 'dtAso', $event->aso->dtAso->format('Y-m-d'));
        $this->opt($aso, 'resAso', $event->aso->resAso?->value);
        foreach ($event->aso->exames as $exame) {
            $this->exame($aso, $exame);
        }

        $med = $this->el($aso, 'medico');
        $this->el($med, 'nmMed', $event->aso->medico->nmMed);
        $this->opt($med, 'nrCRM', $event->aso->medico->nrCRM);
        $this->opt($med, 'ufCRM', $event->aso->medico->ufCRM);

        if ($event->respMonit !== null) {
            $resp = $this->el($ex, 'respMonit');
            $this->opt($resp, 'cpfResp', $event->respMonit->cpfResp);
            $this->el($resp, 'nmResp', $event->respMonit->nmResp);
            $this->el($resp, 'nrCRM', $event->respMonit->nrCRM);
            $this->el($resp, 'ufCRM', $event->respMonit->ufCRM);
        }

        return $this->doc->saveXML();
    }

    private function exame(DOMElement $aso, Exame $exame): void
    {
        $node = $this->el($aso, 'exame');
        $this->el($node, 'dtExm', $exame->dtExm->format('Y-m-d'));
        $this->el($node, 'procRealizado', $exame->procRealizado);
        $this->opt($node, 'obsProc', $exame->obsProc);
        $this->opt($node, 'ordExame', $exame->ordExame?->value);
        $this->opt($node, 'indResult', $exame->indResult?->value);
    }

    /** Cria elemento no namespace do evento; texto via createTextNode (escape automático). */
    private function el(DOMElement $parent, string $name, string|int|null $value = null): DOMElement
    {
        $node = $this->doc->createElementNS(self::XML_NAMESPACE, $name);
        if ($value !== null) {
            $node->appendChild($this->doc->createTextNode((string) $value));
        }
        $parent->appendChild($node);

        return $node;
    }

    private function opt(DOMElement $parent, string $name, string|int|null $value): void
    {
        if ($value !== null && $value !== '') {
            $this->el($parent, $name, $value);
        }
    }
}
