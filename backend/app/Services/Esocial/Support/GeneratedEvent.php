<?php

namespace App\Services\Esocial\Support;

/** Resultado da geração: XML validado pelo XSD, ainda NÃO assinado. */
final readonly class GeneratedEvent
{
    public function __construct(
        public string $eventType,
        public string $eventId,
        public string $xml,
        public string $namespace,
        public string $layoutVersion,
        public string $schemaPackage,
        public bool $signed = false,
    ) {
    }
}
