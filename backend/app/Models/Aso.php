<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Aso extends Model
{
    /**
     * PR 7: cancelamento LÓGICO. SoftDeletes usando a coluna cancelled_at: listagens, monitoramento, vencimentos,
     * importação, prontidão e rotas ignoram ASOs cancelados por padrão. Nunca chamar forceDelete(); o
     * cancelamento é feito somente por AsoCancellationService (auditado, com justificativa).
     */
    use SoftDeletes;

    public const DELETED_AT = 'cancelled_at';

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
        'esocial_submitted' => 'boolean', 'esocial_submitted_at' => 'datetime', 'aso_result' => 'integer',
        'cancellation_snapshot' => 'array'];

    /** Dados do cancelamento nunca saem pelas listagens comuns. */
    protected $hidden = ['cancelled_by', 'cancellation_reason', 'cancellation_snapshot'];

    protected static function booted(): void
    {
        static::creating(fn (self $aso) => $aso->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function employmentLink() { return $this->belongsTo(EmploymentLink::class); }
    public function managedCompany() { return $this->belongsTo(ManagedCompany::class); }
    public function cancelledBy() { return $this->belongsTo(User::class, 'cancelled_by'); }
    public function esocialEvents() { return $this->hasMany(EsocialEvent::class); }

    public function isCancelled(): bool { return $this->cancelled_at !== null; }

    /** Exames ativos do ASO, em ordem estável (data, inclusão). */
    public function exams() { return $this->hasMany(AsoExam::class)->orderBy('exam_date')->orderBy('id'); }
}
