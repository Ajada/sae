<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Evento eSocial preparado pelo S.A.E. NÃO confundir com asos.esocial_submitted (declaração manual).
 * O XML assinado fica cifrado em disco; nunca é serializado (ver toPublicArray()).
 */
class EsocialEvent extends Model
{
    // Preparação
    public const PREPARED = 'prepared';         // XML assinado e guardado; nunca enviado
    // Envio
    public const SENDING = 'sending';           // tentativa em andamento (reivindicada sob trava)
    public const SEND_FAILED = 'send_failed';   // falhou ANTES de o lote poder ter sido recebido: pode tentar de novo (mesmo XML)
    // Recepção / processamento (retorno oficial)
    public const RECEIVED = 'received';         // lote recebido (cdResposta 201/202/203) com protocolo
    public const PROCESSING = 'processing';     // consulta indica processamento em andamento (PR futuro)
    public const ACCEPTED = 'accepted';         // recibo oficial (PR futuro); nunca sobrescrito
    public const REJECTED = 'rejected';         // rejeição oficial do lote/evento
    // Indeterminado
    public const UNKNOWN = 'unknown';           // pode ter sido recebido (timeout, resposta ilegível): SEM reenvio automático
    // Substituição (PR 6): preparação NÃO enviada trocada por outra, de forma explícita e auditada
    public const SUPERSEDED = 'superseded';
    // PR 7: preparação invalidada porque o ASO foi cancelado (XML, Id e histórico preservados)
    public const INVALIDATED = 'invalidated';

    /** Situações finais: nenhum retorno posterior (antigo ou duplicado) as altera. */
    public const TERMINAL = [self::ACCEPTED, self::REJECTED, self::SUPERSEDED, self::INVALIDATED];

    /** Situações que impedem o cancelamento simples do ASO (o evento pode existir no eSocial). */
    public const BLOCKS_ASO_CANCELLATION = [self::SENDING, self::RECEIVED, self::PROCESSING, self::ACCEPTED, self::UNKNOWN];

    /** Ainda não enviadas (nada chegou ao eSocial): a preparação pode ser substituída. */
    public const REPLACEABLE = [self::PREPARED, self::SEND_FAILED];

    public const RECONCILIATION_NEEDS_INTERVENTION = 'needs_intervention';
    public const RECONCILIATION_RESOLVED = 'resolved';

    public const STATUSES = [self::PREPARED, self::SENDING, self::SEND_FAILED, self::RECEIVED, self::PROCESSING,
        self::ACCEPTED, self::REJECTED, self::UNKNOWN, self::SUPERSEDED, self::INVALIDATED];

    /** Situações a partir das quais um envio pode ser iniciado (sempre com o mesmo XML). */
    public const SENDABLE = [self::PREPARED, self::SEND_FAILED];

    protected $fillable = [
        'company_id', 'managed_company_id', 'aso_id', 'event_type', 'event_id', 'dedupe_key', 'environment',
        'indicator_retification', 'rectifies_event_id', 'employer_tp_insc', 'employer_nr_insc', 'transmitter_tp_insc',
        'transmitter_nr_insc', 'digital_certificate_id', 'transmission_authorization_id', 'usage_type', 'local_check',
        'xml_path', 'xml_wrapped_key', 'xml_key_id', 'xml_sha256', 'xml_ciphertext_sha256', 'xml_size', 'status',
        'attempts_count', 'last_protocol', 'last_response_code', 'receipt_number', 'received_at', 'accepted_at',
        'rejected_at', 'status_changed_at', 'prepared_by',
        'content_fingerprint', 'result_source', 'processed_at', 'result_recorded_at', 'last_event_response_code',
        'duplicate_receipt', 'queries_count', 'last_queried_at', 'reconciliation_status', 'reconciliation_reason',
        'superseded_by_event_id', 'superseded_at', 'next_query_at', 'invalidated_at', 'invalidation_reason',
    ];

    protected $hidden = ['id', 'company_id', 'managed_company_id', 'aso_id', 'xml_path', 'xml_wrapped_key', 'xml_key_id',
        'xml_ciphertext_sha256', 'digital_certificate_id', 'transmission_authorization_id', 'rectifies_event_id', 'prepared_by',
        'content_fingerprint', 'superseded_by_event_id'];

    protected $casts = ['received_at' => 'datetime', 'accepted_at' => 'datetime', 'rejected_at' => 'datetime',
        'status_changed_at' => 'datetime', 'environment' => 'integer', 'attempts_count' => 'integer',
        'content_fingerprint' => 'array', 'processed_at' => 'datetime', 'result_recorded_at' => 'datetime',
        'last_queried_at' => 'datetime', 'superseded_at' => 'datetime', 'duplicate_receipt' => 'boolean',
        'queries_count' => 'integer', 'next_query_at' => 'datetime', 'invalidated_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $e) => $e->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function aso() { return $this->belongsTo(Aso::class); }
    public function managedCompany() { return $this->belongsTo(ManagedCompany::class); }
    public function certificate() { return $this->belongsTo(DigitalCertificate::class, 'digital_certificate_id'); }
    public function authorization() { return $this->belongsTo(TransmissionAuthorization::class, 'transmission_authorization_id'); }
    public function attempts() { return $this->hasMany(EsocialTransmissionAttempt::class)->orderBy('attempt_number'); }
    public function queries() { return $this->hasMany(EsocialStatusQuery::class)->orderBy('query_number'); }
    public function supersededBy() { return $this->belongsTo(self::class, 'superseded_by_event_id'); }

    public static function dedupeKeyFor(string $eventType, int $asoId): string
    {
        return $eventType.':aso:'.$asoId;
    }

    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'event_type' => $this->event_type,
            'event_id' => $this->event_id,
            'environment' => $this->environment,
            'status' => $this->status,
            'attempts_count' => $this->attempts_count,
            'last_protocol' => $this->last_protocol,
            'last_response_code' => $this->last_response_code,
            'receipt_number' => $this->receipt_number,
            'xml_sha256' => $this->xml_sha256,
            'xml_size' => $this->xml_size,
            'usage_type' => $this->usage_type,
            'local_check' => $this->local_check,
            'certificate' => $this->certificate ? ['uuid' => $this->certificate->uuid, 'label' => $this->certificate->label] : null,
            'transmitter_nr_insc' => $this->transmitter_nr_insc,
            'prepared_at' => $this->created_at?->toIso8601String(),
            'status_changed_at' => $this->status_changed_at?->toIso8601String(),
            // Resultado oficial: só existe quando veio de consulta REAL ao eSocial (result_source=official).
            'official_validation' => match (true) {
                $this->status === self::ACCEPTED && $this->result_source === 'official' => 'accepted',
                $this->status === self::REJECTED && $this->result_source === 'official' => 'rejected',
                default => 'not_performed',
            },
            'result_source' => $this->result_source,
            'processed_at' => $this->processed_at?->toIso8601String(),
            'result_recorded_at' => $this->result_recorded_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'received_at' => $this->received_at?->toIso8601String(),
            'last_event_response_code' => $this->last_event_response_code,
            'duplicate_receipt' => (bool) $this->duplicate_receipt,
            'queries_count' => (int) $this->queries_count,
            'last_queried_at' => $this->last_queried_at?->toIso8601String(),
            'reconciliation_status' => $this->reconciliation_status,
            'reconciliation_reason' => $this->reconciliation_reason,
            'superseded_at' => $this->superseded_at?->toIso8601String(),
            'invalidated_at' => $this->invalidated_at?->toIso8601String(),
            'invalidation_reason' => $this->invalidation_reason,
            'next_query_at' => $this->next_query_at?->toIso8601String(),
            'superseded_by' => $this->relationLoaded('supersededBy') ? $this->supersededBy?->event_id : null,
            'attempts' => $this->relationLoaded('attempts') ? $this->attempts->map->toPublicArray()->values() : [],
            'queries' => $this->relationLoaded('queries') ? $this->queries->map->toPublicArray()->values() : [],
        ];
    }
}
