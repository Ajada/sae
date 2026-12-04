<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tabela 01 do eSocial (referência global, somente leitura pela aplicação). */
class EsocialWorkerCategory extends Model
{
    protected $fillable = ['code', 'group_name', 'description', 'valid_from', 'valid_until', 'source_version'];

    protected $casts = ['valid_from' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d'];
}
