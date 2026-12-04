<?php

namespace App\Services\Esocial\S2220\Data;

use App\Services\Esocial\S2220\Enums\TipoExameOcupacional;
use App\Services\Esocial\Support\Empregador;

/** Dados já validados do evento S-2220 (evtMonit). Construído por S2220InputMapper. */
final readonly class S2220Event
{
    public function __construct(
        public IdeEvento $ideEvento,
        public Empregador $ideEmpregador,
        public Vinculo $ideVinculo,
        public TipoExameOcupacional $tpExameOcup,
        public Aso $aso,
        public ?ResponsavelMonitoramento $respMonit = null,
    ) {
    }
}
