<?php

namespace App\Services\Esocial\Exceptions;

use App\Services\Esocial\Xml\XsdValidationResult;
use RuntimeException;

/** O XML não está em conformidade com o XSD oficial. */
class XsdValidationException extends RuntimeException
{
    public function __construct(public readonly XsdValidationResult $result)
    {
        parent::__construct('XML incompatível com o XSD '.$result->schemaFile.': '
            .implode(' | ', array_map(fn (array $e) => $e['message'], $result->errors)));
    }

    /** @return list<array{line: int, message: string}> */
    public function errors(): array
    {
        return $this->result->errors;
    }
}
