<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Consulta ao resultado do processamento de um lote (PR 6), real ou simulada. Somente retorno estruturado;
 * ocorrências cifradas (podem citar valores do evento). Recibo de consulta SIMULADA nunca é oficial e
 * nunca é copiado para esocial_events.
 */
class EsocialStatusQuery extends Model
{
    public const OUTCOMES = [
        'processing',         // 101: lote aguardando processamento
        'accepted',           // evento 201/202 com recibo
        'event_rejected',     // evento 4xx
        'lote_rejected',      // lote 401..405
        'request_rejected',   // 501..505: consulta incorreta (protocolo inválido, etc.) — nada se conclui do evento
        'lote_not_found',     // ocorrência 605/662: lote não localizado ou fora do prazo de 30 dias
        'event_missing',      // lote processado, mas o Id do evento não consta no retorno
        'event_server_error', // evento 301: reconsultar depois
        'server_error',       // lote 301 / HTTP 5xx legível
        'unavailable',        // falha de conexão ou timeout: nada se conclui
        'invalid_response',   // resposta malformada ou fora do XSD: nada se conclui
        'mismatch',           // retorno de outro protocolo/empregador/transmissor: descartado
        'blocked',            // política bloqueou (nada saiu)
        'credential_unavailable', // sem certificado do transmissor para a consulta
    ];

    protected $fillable = [
        'company_id', 'esocial_event_id', 'query_number', 'simulated', 'dry_run', 'transport', 'environment', 'endpoint_host',
        'protocol', 'protocol_fictitious', 'outcome', 'http_status', 'lote_response_code', 'lote_response_description',
        'estimated_seconds', 'event_response_code', 'event_response_description', 'receipt_number', 'duplicate_receipt',
        'processed_at', 'occurrences', 'error_code', 'applied', 'event_status_after', 'duration_ms', 'started_at',
        'finished_at', 'requested_by', 'system_process', 'return_signature', 'return_trust',
    ];

    protected $hidden = ['id', 'company_id', 'esocial_event_id', 'requested_by', 'occurrences'];

    protected $casts = ['simulated' => 'boolean', 'dry_run' => 'boolean', 'protocol_fictitious' => 'boolean',
        'duplicate_receipt' => 'boolean', 'applied' => 'boolean', 'occurrences' => 'encrypted:array',
        'processed_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $q) => $q->uuid ??= (string) Str::uuid());
    }

    public function event() { return $this->belongsTo(EsocialEvent::class, 'esocial_event_id'); }

    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'query_number' => $this->query_number,
            'source' => $this->simulated ? 'simulation' : 'official',
            'origin' => $origin = \App\Services\Esocial\Transmission\OperationOrigin::of((bool) $this->simulated, $this->outcome, $this->http_status, $this->error_code, (bool) $this->dry_run),
            'origin_label' => \App\Services\Esocial\Transmission\OperationOrigin::LABELS[$origin] ?? 'Em andamento',
            'initiated_by' => $this->system_process ? 'system' : ($this->requested_by ? 'user' : null),
            'system_process' => $this->system_process,
            'return_signature' => $this->return_signature,
            'return_trust' => $this->return_trust,
            'simulated' => $this->simulated,
            'dry_run' => $this->dry_run,
            'protocol' => $this->protocol,
            'protocol_fictitious' => $this->protocol_fictitious,
            'outcome' => $this->outcome,
            'http_status' => $this->http_status,
            'lote_response_code' => $this->lote_response_code,
            'lote_response_description' => $this->lote_response_description,
            'estimated_seconds' => $this->estimated_seconds,
            'event_response_code' => $this->event_response_code,
            'event_response_description' => $this->event_response_description,
            // Recibo de simulação é rotulado e nunca tratado como oficial.
            'receipt_number' => $this->receipt_number,
            // Recibo oficial: rede real, retorno do eSocial, aceito e com assinatura do retorno conferida.
            'receipt_official' => ! $this->simulated && $this->receipt_number !== null && $this->outcome === 'accepted'
                && $this->http_status !== null && $this->return_signature === 'valid' && $this->return_trust === 'trusted',
            'duplicate_receipt' => $this->duplicate_receipt,
            'processed_at' => $this->processed_at?->toIso8601String(),
            'occurrences' => $this->occurrences ?? [],
            'error_code' => $this->error_code,
            'applied' => $this->applied,
            'event_status_after' => $this->event_status_after,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
