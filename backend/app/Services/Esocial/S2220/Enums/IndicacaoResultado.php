<?php

namespace App\Services\Esocial\S2220\Enums;

/** exame/indResult */
enum IndicacaoResultado: int
{
    case Normal = 1;
    case Alterado = 2;
    case Estavel = 3;
    case Agravamento = 4;
}
