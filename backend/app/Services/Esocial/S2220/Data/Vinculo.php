<?php

namespace App\Services\Esocial\S2220\Data;

/** ideVinculo (T_ideVinculo_sst): matrícula OU codCateg, nunca ambos. */
final readonly class Vinculo
{
    public function __construct(
        public string $cpfTrab,
        public ?string $matricula = null,
        public ?string $codCateg = null,
    ) {
    }
}
