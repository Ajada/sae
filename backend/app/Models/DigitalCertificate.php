<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Certificado digital A1 de uma conta assinante. O material criptográfico NUNCA é serializado:
 * use toPublicArray() para respostas da API.
 */
class DigitalCertificate extends Model
{
    public const ACTIVE = 'active';
    public const REPLACED = 'replaced';
    public const REVOKED = 'revoked';

    protected $fillable = [
        'company_id', 'label', 'certificate_type', 'holder_type', 'holder_document', 'holder_name',
        'subject_cn', 'issuer_cn', 'issuer_organization', 'icp_brasil_hint', 'serial_number', 'thumbprint_sha256',
        'valid_from', 'valid_until', 'storage_path', 'wrapped_key', 'key_id', 'encrypted_password', 'ciphertext_sha256',
        'status', 'replaced_by_id', 'replaced_at', 'revoked_at', 'revoked_by', 'revocation_reason', 'created_by', 'last_used_at',
    ];

    /** Defesa em profundidade: mesmo que alguém serialize o model, os segredos não saem. */
    protected $hidden = ['id', 'company_id', 'storage_path', 'wrapped_key', 'key_id', 'encrypted_password',
        'ciphertext_sha256', 'replaced_by_id', 'revoked_by', 'created_by'];

    protected $casts = [
        'icp_brasil_hint' => 'boolean', 'valid_from' => 'datetime', 'valid_until' => 'datetime',
        'replaced_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $c) => $c->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function replacedBy() { return $this->belongsTo(self::class, 'replaced_by_id'); }
    public function authorizations() { return $this->hasMany(TransmissionAuthorization::class); }

    public function isExpired(?Carbon $now = null): bool { return $this->valid_until->lt($now ?? now()); }
    public function isNotYetValid(?Carbon $now = null): bool { return $this->valid_from->gt($now ?? now()); }
    public function hasKeyMaterial(): bool { return $this->storage_path !== null && $this->wrapped_key !== null && $this->encrypted_password !== null; }

    /** Situação efetiva para exibição: revoked | replaced | expired | not_yet_valid | expiring | valid. */
    public function effectiveStatus(?Carbon $now = null): string
    {
        $now ??= now();
        if ($this->status !== self::ACTIVE) {
            return $this->status;
        }
        if ($this->isExpired($now)) {
            return 'expired';
        }
        if ($this->isNotYetValid($now)) {
            return 'not_yet_valid';
        }

        return $this->valid_until->lte($now->copy()->addDays((int) config('certificates.expiring_soon_days', 30))) ? 'expiring' : 'valid';
    }

    /** Somente metadados públicos (sem caminho de arquivo, chaves ou senha). */
    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'label' => $this->label,
            'certificate_type' => $this->certificate_type,
            'holder_type' => $this->holder_type,
            'holder_document' => $this->holder_document,
            'holder_name' => $this->holder_name,
            'issuer_cn' => $this->issuer_cn,
            'issuer_organization' => $this->issuer_organization,
            'icp_brasil_hint' => $this->icp_brasil_hint,
            'chain_verified' => false,
            'serial_number' => $this->serial_number,
            'thumbprint_sha256' => $this->thumbprint_sha256,
            'valid_from' => $this->valid_from?->toIso8601String(),
            'valid_until' => $this->valid_until?->toIso8601String(),
            'days_to_expire' => (int) floor(now()->diffInDays($this->valid_until, false)),
            'status' => $this->status,
            'effective_status' => $this->effectiveStatus(),
            'has_key_material' => $this->hasKeyMaterial(),
            'replaced_by' => $this->replacedBy?->uuid,
            'replaced_at' => $this->replaced_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revocation_reason' => $this->revocation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
