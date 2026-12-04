<?php

namespace App\Services\Esocial\S2220\Data;

/** exMedOcup/respMonit — médico responsável/coordenador do PCMSO (grupo opcional). */
final readonly class ResponsavelMonitoramento
{
    public function __construct(
        public string $nmResp,
        public string $nrCRM,
        public string $ufCRM,
        public ?string $cpfResp = null,
    ) {
    }
}
