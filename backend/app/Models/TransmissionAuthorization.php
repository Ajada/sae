<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Autorização para transmitir eventos de um empregador (empresa gerenciada) com um certificado. */
class TransmissionAuthorization extends Model
{
    public const OWN = 'own';
    public const REPRESENTATION = 'representation';

    public const NOT_VERIFIED = 'not_verified';
    public const DECLARED = 'declared';
    public const VALIDATED = 'validated';

    /** Modalidades aceitas para representação. Nenhuma é verificada automaticamente neste PR. */
    public const KINDS = ['procuracao_ecac', 'procuracao_esocial', 'outro'];

    protected $fillable = [
        'company_id', 'managed_company_id', 'digital_certificate_id', 'usage_type', 'employer_document',
        'transmitter_document', 'authorization_kind', 'authorization_reference', 'valid_from', 'valid_until',
        'verification_status', 'declared_by', 'declared_at', 'validated_by', 'validated_at', 'validation_method',
        'status', 'revoked_at', 'revoked_by', 'revocation_reason', 'created_by',
    ];

    protected $hidden = ['id', 'company_id', 'managed_company_id', 'digital_certificate_id', 'declared_by', 'validated_by', 'revoked_by', 'created_by'];

    protected $casts = [
        'valid_from' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d',
        'declared_at' => 'datetime', 'validated_at' => 'datetime', 'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $a) => $a->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function certificate() { return $this->belongsTo(DigitalCertificate::class, 'digital_certificate_id'); }
    public function managedCompany() { return $this->belongsTo(ManagedCompany::class); }

    /**
     * titularity_checked_locally: uso próprio, CNPJ do certificado conferido pelo S.A.E;
     * proxy_checked_by_manager:   procuração conferida por gestor (registro humano);
     * proxy_declared:             procuração apenas declarada;
     * proxy_not_verified:         sem declaração nem conferência; revoked: revogada.
     */
    public function localCheck(): string
    {
        if ($this->status === 'revoked') {
            return 'revoked';
        }
        if ($this->usage_type === self::OWN) {
            return 'titularity_checked_locally';
        }

        return match ($this->verification_status) {
            self::VALIDATED => 'proxy_checked_by_manager',
            self::DECLARED => 'proxy_declared',
            default => 'proxy_not_verified',
        };
    }

    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'managed_company' => $this->managedCompany ? [
                'uuid' => $this->managedCompany->uuid,
                'name' => $this->managedCompany->trade_name ?: $this->managedCompany->corporate_name,
                'cnpj' => $this->managedCompany->cnpj,
            ] : null,
            'certificate' => $this->certificate ? [
                'uuid' => $this->certificate->uuid,
                'label' => $this->certificate->label,
                'holder_name' => $this->certificate->holder_name,
                'holder_document' => $this->certificate->holder_document,
                'effective_status' => $this->certificate->effectiveStatus(),
            ] : null,
            'usage_type' => $this->usage_type,
            'employer_document' => $this->employer_document,
            'transmitter_document' => $this->transmitter_document,
            'authorization_kind' => $this->authorization_kind,
            'authorization_reference' => $this->authorization_reference,
            'valid_from' => $this->valid_from?->format('Y-m-d'),
            'valid_until' => $this->valid_until?->format('Y-m-d'),
            'verification_status' => $this->verification_status,
            // PR 3.1: linguagem explícita. Nenhuma verificação local equivale à validação oficial do eSocial.
            'local_check' => $this->localCheck(),
            'official_validation' => 'not_performed',
            'declared_at' => $this->declared_at?->toIso8601String(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'validation_method' => $this->validation_method,
            'status' => $this->status,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revocation_reason' => $this->revocation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
