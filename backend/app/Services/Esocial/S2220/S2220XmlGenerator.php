<?php

namespace App\Services\Esocial\S2220;

use App\Services\Esocial\Exceptions\EsocialValidationException;
use App\Services\Esocial\Exceptions\XsdSchemaNotFoundException;
use App\Services\Esocial\Exceptions\XsdValidationException;
use App\Services\Esocial\Support\EventIdGenerator;
use App\Services\Esocial\Support\GeneratedEvent;
use App\Services\Esocial\Xml\XsdValidator;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Gera o XML do S-2220 a partir de dados de entrada (sem banco, sem assinatura, sem rede):
 *   1. valida e converte a entrada (erros estruturados);
 *   2. gera o Id do evento;
 *   3. monta o XML com DOMDocument;
 *   4. valida OBRIGATORIAMENTE contra o evtMonit.xsd oficial (modo pré-assinatura).
 */
final class S2220XmlGenerator
{
    public const EVENT_TYPE = 'S-2220';
    public const XSD_FILE = 'evtMonit.xsd';

    private readonly string $xsdDir;
    private readonly string $verProc;

    public function __construct(
        private readonly S2220InputMapper $mapper,
        private readonly EventIdGenerator $ids,
        private readonly S2220XmlBuilder $builder,
        private readonly XsdValidator $validator,
        ?string $xsdDir = null,
        ?string $verProc = null,
    ) {
        $this->xsdDir = rtrim($xsdDir ?? (string) config('esocial.xsd_path'), '/\\');
        $this->verProc = $verProc ?? (string) config('esocial.ver_proc');

        $len = mb_strlen($this->verProc);
        if ($len < 1 || $len > 20 || trim($this->verProc) === '') {
            throw new InvalidArgumentException('esocial.ver_proc deve ter de 1 a 20 caracteres.');
        }
    }

    /**
     * @throws EsocialValidationException dados ausentes/inválidos (lista de erros por campo)
     * @throws XsdSchemaNotFoundException XSD ausente — a validação nunca é ignorada
     * @throws XsdValidationException     XML gerado incompatível com o XSD
     */
    public function generate(
        array $input,
        ?DateTimeInterface $generatedAt = null,
        ?int $sequence = null,
    ): GeneratedEvent {
        $xsdPath = $this->xsdDir.DIRECTORY_SEPARATOR.self::XSD_FILE;
        if (! is_file($xsdPath) || ! is_readable($xsdPath)) {
            // Falha antes de qualquer processamento.
            throw XsdSchemaNotFoundException::at($xsdPath);
        }

        $event = $this->mapper->map($input, $generatedAt);
        $eventId = $this->ids->generate($event->ideEmpregador, $generatedAt, $sequence);
        $xml = $this->builder->build($event, $eventId, $this->verProc);

        $this->validator->assertValid($xml, $xsdPath, allowMissingSignature: true);

        return new GeneratedEvent(
            eventType: self::EVENT_TYPE,
            eventId: $eventId,
            xml: $xml,
            namespace: S2220XmlBuilder::XML_NAMESPACE,
            layoutVersion: (string) config('esocial.layout_version', 'S-1.3'),
            schemaPackage: (string) config('esocial.schema_package', basename($this->xsdDir)),
            signed: false,
        );
    }
}
