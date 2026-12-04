<?php

namespace App\Services\Esocial\Support;

/**
 * ideEmpregador. Para CNPJ, nrInsc deve ser o mesmo informado no S-1000: CNPJ base
 * (8 posições) ou completo (14) apenas para naturezas jurídicas 1015, 1040, 1074 e 1163
 * (Manual do Desenvolvedor v1.16, seção 8.3). A escolha é responsabilidade de quem
 * monta os dados; aqui só se valida o formato.
 */
final readonly class Empregador
{
    public function __construct(
        public TipoInscricao $tpInsc,
        public string $nrInsc,
    ) {
    }
}
