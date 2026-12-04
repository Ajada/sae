<?php

namespace App\Services\Esocial\S2220\Data;

use App\Services\Esocial\Support\Ambiente;
use App\Services\Esocial\Support\IndicadorRetificacao;

/** ideEvento (T_ideEvento_trab). procEmi e verProc são definidos pelo gerador. */
final readonly class IdeEvento
{
    public function __construct(
        public IndicadorRetificacao $indRetif,
        public Ambiente $tpAmb,
        public ?string $nrRecibo = null,
    ) {
    }
}
