<?php

namespace App\Services\Esocial\Support;

/**
 * ideEvento/tpAmb. Os valores 7, 8 e 9 do leiaute são de uso interno do eSocial
 * e não são aceitos pelo S.A.E.
 */
enum Ambiente: int
{
    case Producao = 1;
    case ProducaoRestrita = 2;
}
