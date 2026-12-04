<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tabela 27 do eSocial (referência global, somente leitura pela aplicação). */
class EsocialProcedure extends Model
{
    protected $fillable = ['code', 'description', 'source_version'];
}
