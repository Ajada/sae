<?php

namespace App\Services\Esocial\S2220\Data;

/** exMedOcup/aso/medico — médico emitente do ASO. */
final readonly class Medico
{
    public function __construct(
        public string $nmMed,
        public ?string $nrCRM = null,
        public ?string $ufCRM = null,
    ) {
    }
}
