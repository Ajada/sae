<?php

namespace App\Services\Esocial\Exceptions;

use App\Services\Esocial\Support\ValidationError;
use RuntimeException;

/**
 * Dados de entrada insuficientes ou incompatíveis com o leiaute.
 * Reúne TODOS os erros encontrados (não para no primeiro).
 */
class EsocialValidationException extends RuntimeException
{
    /** @param list<ValidationError> $errors */
    public function __construct(private readonly array $errors, string $message = 'Dados do evento inválidos para o eSocial.')
    {
        parent::__construct($message);
    }

    /** @return list<ValidationError> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return list<string> */
    public function fields(): array
    {
        return array_values(array_unique(array_map(fn (ValidationError $e) => $e->field, $this->errors)));
    }

    public function hasError(string $field, ?string $code = null): bool
    {
        foreach ($this->errors as $error) {
            if ($error->field === $field && ($code === null || $error->code === $code)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{message: string, errors: list<array{field: string, code: string, message: string}>} */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'errors' => array_map(fn (ValidationError $e) => $e->toArray(), $this->errors),
        ];
    }
}
