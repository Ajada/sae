<?php

namespace App\Services\Esocial\Exceptions;

use RuntimeException;

/**
 * O XSD necessário não existe ou não pode ser lido. A validação NUNCA é ignorada:
 * sem esquema, nenhum XML é considerado válido.
 */
class XsdSchemaNotFoundException extends RuntimeException
{
    public static function at(string $path): self
    {
        return new self('Esquema XSD não encontrado ou ilegível: '.basename($path).'. A validação não pode ser ignorada.');
    }
}
