<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Aso extends Model
{
    /** Tipos aceitos em asos.exam_type (monitoracao_pontual = tpExameOcup 4 do S-2220). */
    public const EXAM_TYPES = ['admissional', 'periodico', 'retorno', 'mudanca_risco', 'demissional', 'monitoracao_pontual'];

    /** Tipos que não geram próximo vencimento periódico obrigatório. */
    public const TYPES_WITHOUT_REQUIRED_DUE = ['demissional', 'monitoracao_pontual'];

    protected $fillable = ['company_id', 'managed_company_id', 'employment_link_id', 'exam_type',
        'performed_at', 'next_due_at', 'esocial_submitted', 'esocial_submitted_at',
        'receipt_number', 'notes', 'created_by',
        // Dados complementares do S-2220 (PR 2)
        'aso_result', 'examining_physician_name', 'examining_physician_crm', 'examining_physician_uf'];

    protected $casts = ['performed_at' => 'date:Y-m-d', 'next_due_at' => 'date:Y-m-d',
        'esocial_submitted' => 'boolean', 'esocial_submitted_at' => 'datetime', 'aso_result' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $aso) => $aso->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function employmentLink() { return $this->belongsTo(EmploymentLink::class); }
    public function managedCompany() { return $this->belongsTo(ManagedCompany::class); }

    /** Exames ativos do ASO, em ordem estável (data, inclusão). */
    public function exams() { return $this->hasMany(AsoExam::class)->orderBy('exam_date')->orderBy('id'); }
}
