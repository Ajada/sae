<?php

namespace App\Services\Esocial\S2220\Data;

use App\Services\Esocial\S2220\Enums\IndicacaoResultado;
use App\Services\Esocial\S2220\Enums\OrdemExame;
use DateTimeImmutable;

/** exMedOcup/aso/exame */
final readonly class Exame
{
    public function __construct(
        public DateTimeImmutable $dtExm,
        public string $procRealizado,
        public ?string $obsProc = null,
        public ?OrdemExame $ordExame = null,
        public ?IndicacaoResultado $indResult = null,
    ) {
    }
}
