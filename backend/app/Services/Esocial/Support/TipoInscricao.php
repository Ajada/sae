<?php

namespace App\Services\Esocial\Support;

/** ideEmpregador/tpInsc (Tabela 05, valores aceitos pelo tipo TS_tpInsc_1_2). */
enum TipoInscricao: int
{
    case Cnpj = 1;
    case Cpf = 2;
}
