<?php

namespace App\Services\Esocial\S2220\Data;

use App\Services\Esocial\S2220\Enums\ResultadoAso;
use DateTimeImmutable;

/** exMedOcup/aso */
final readonly class Aso
{
    /** @param list<Exame> $exames 1 a 99 itens */
    public function __construct(
        public DateTimeImmutable $dtAso,
        public array $exames,
        public Medico $medico,
        public ?ResultadoAso $resAso = null,
    ) {
    }
}
