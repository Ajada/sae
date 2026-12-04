<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Declaração de um usuário de que o empregador (S-1000) ou o vínculo (S-2200/S-2300) existem na produção
 * restrita (PR 8). É uma AFIRMAÇÃO, nunca uma verificação: o S.A.E não consulta o eSocial para confirmá-la.
 */
class EsocialHomologationDeclaration extends Model
{
    public const EMPLOYER = 'employer_registered';
    public const LINK = 'link_registered';
    public const KINDS = [self::EMPLOYER, self::LINK];

    protected $fillable = ['company_id', 'managed_company_id', 'employment_link_id', 'kind', 'environment', 'note',
        'declared_by', 'declared_at', 'withdrawn_at', 'withdrawn_by'];

    protected $hidden = ['id', 'company_id', 'managed_company_id', 'employment_link_id', 'declared_by', 'withdrawn_by'];

    protected $casts = ['declared_at' => 'datetime', 'withdrawn_at' => 'datetime', 'environment' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $d) => $d->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string { return 'uuid'; }
    public function declaredBy() { return $this->belongsTo(User::class, 'declared_by'); }
    public function employmentLink() { return $this->belongsTo(EmploymentLink::class); }

    public function toPublicArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'kind' => $this->kind,
            'environment' => $this->environment,
            'employment_link_uuid' => $this->employmentLink?->uuid,
            'note' => $this->note,
            'declared_by' => $this->declaredBy?->name,
            'declared_at' => $this->declared_at?->toIso8601String(),
            'verification' => 'not_verified', // sempre: o S.A.E não confirma no eSocial
        ];
    }
}
