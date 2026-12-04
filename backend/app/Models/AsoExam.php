<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/** Exame/avaliação realizado no ASO (S-2220, grupo exame). */
class AsoExam extends Model
{
    use SoftDeletes;

    protected $fillable = ['company_id', 'aso_id', 'exam_date', 'procedure_code', 'observation',
        'exam_order', 'result_indication', 'created_by'];

    protected $casts = ['exam_date' => 'date:Y-m-d', 'exam_order' => 'integer', 'result_indication' => 'integer'];

    protected $hidden = ['id', 'company_id', 'aso_id', 'deleted_at'];

    protected static function booted(): void
    {
        static::creating(fn (self $exam) => $exam->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function aso() { return $this->belongsTo(Aso::class); }
}
