<?php

namespace App\Services\Esocial\Support;

/**
 * Erro de validação estruturado, pensado para ser exibido pelo frontend.
 * `field` usa o caminho do leiaute (ex.: exMedOcup.aso.exame.0.procRealizado).
 */
final readonly class ValidationError
{
    public const REQUIRED = 'required';
    public const CONDITIONAL_REQUIRED = 'conditional_required';
    public const NOT_ALLOWED = 'not_allowed';
    public const INVALID_FORMAT = 'invalid_format';
    public const INVALID_VALUE = 'invalid_value';
    public const INVALID_DOCUMENT = 'invalid_document';
    public const TOO_SHORT = 'too_short';
    public const TOO_LONG = 'too_long';
    public const INVALID_DATE = 'invalid_date';
    public const FUTURE_DATE = 'future_date';
    public const DATE_ORDER = 'date_order';
    public const DUPLICATE = 'duplicate';
    public const OUT_OF_RANGE = 'out_of_range';

    public function __construct(
        public string $field,
        public string $code,
        public string $message,
    ) {
    }

    /** @return array{field: string, code: string, message: string} */
    public function toArray(): array
    {
        return ['field' => $this->field, 'code' => $this->code, 'message' => $this->message];
    }
}
