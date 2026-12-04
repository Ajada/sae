<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Tentativa de transmissão (real ou simulada). Somente metadados e retorno estruturado. */
class EsocialTransmissionAttempt extends Model
{
    public const OUTCOMES = [
        'received',            // cdResposta 201/202/203 com protocolo
        'rejected',            // cdResposta 401..407 (lote rejeitado)
        'server_error',        // cdResposta 301 / HTTP 5xx com resposta legível: não recebido, pode tentar de novo
        'connection_failed',   // falha antes do envio (DNS, conexão recusada, handshake TLS): não recebido
        'timeout_unknown',     // timeout/queda após o envio: resultado DESCONHECIDO
        'invalid_response',    // resposta ilegível/fora do contrato: resultado DESCONHECIDO
        'interrupted',         // processo interrompido durante "sending": resultado DESCONHECIDO
        'blocked',             // bloqueado pela política (nada enviado)
        'integrity_failed',    // XML/assinatura não conferiu antes do envio (nada enviado)
        'credential_changed',  // credencial não é mais a autorizada (nada enviado)
        'stale_content',       // PR 6: dados do ASO mudaram após a preparação (nada enviado)
        'aso_cancelled',       // PR 7: ASO cancelado (nada enviado)
    ];

    protected $fillable = [
        'company_id', 'esocial_event_id', 'attempt_number', 'simulated', 'dry_run', 'transport', 'environment', 'endpoint_host',
        'outcome', 'http_status', 'response_code', 'response_description', 'protocol', 'occurrences', 'error_code',
        'lote_sha256', 'duration_ms', 'started_at', 'finished_at', 'requested_by', 'system_process',
    ];

    protected $hidden = ['id', 'company_id', 'esocial_event_id', 'requested_by'];

    protected $casts = ['simulated' => 'boolean', 'dry_run' => 'boolean', 'occurrences' => 'array',
        'started_at' => 'datetime', 'finished_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $a) => $a->uuid ??= (string) Str::uuid());
    }

    public function event() { return $this->belongsTo(EsocialEvent::class, 'esocial_event_id'); }

    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'attempt_number' => $this->attempt_number,
            'simulated' => $this->simulated,
            'origin' => $origin = \App\Services\Esocial\Transmission\OperationOrigin::of((bool) $this->simulated, $this->outcome, $this->http_status, $this->error_code, (bool) $this->dry_run),
            'origin_label' => \App\Services\Esocial\Transmission\OperationOrigin::LABELS[$origin] ?? 'Em andamento',
            'initiated_by' => $this->system_process ? 'system' : ($this->requested_by ? 'user' : null),
            'system_process' => $this->system_process,
            'dry_run' => $this->dry_run,
            'transport' => $this->transport,
            'environment' => $this->environment,
            'outcome' => $this->outcome,
            'http_status' => $this->http_status,
            'response_code' => $this->response_code,
            'response_description' => $this->response_description,
            'protocol' => $this->protocol,
            'occurrences' => $this->occurrences ?? [],
            'error_code' => $this->error_code,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
