<?php

namespace App\Services\Esocial;

use Illuminate\Support\Facades\DB;

/**
 * Permissões do fluxo eSocial (config esocial.permissions). NEGAR POR PADRÃO.
 *  - view: qualquer membro da conta (acompanhamento, simulações locais);
 *  - prepare: preparar / substituir preparação (papéis em esocial.permissions.prepare);
 *  - transmit e query_official: comunicação REAL com o eSocial. Listas VAZIAS nesta versão => ninguém,
 *    nem o dono da conta;
 *  - cancel_aso: cancelamento lógico de ASO (papéis em esocial.permissions.cancel_aso);
 *  - processos internos (OperationContext::system) só com o nome listado em esocial.permissions.system.<ação>.
 */
final class EsocialPermissions
{
    public const VIEW = 'view';
    public const PREPARE = 'prepare';
    public const TRANSMIT = 'transmit';
    public const QUERY_OFFICIAL = 'query_official';
    public const CANCEL_ASO = 'cancel_aso';
    public const HOMOLOGATION_ADMIN = 'homologation_admin';

    /** Ações que um processo interno pode, em tese, receber (nunca preparar nem cancelar). */
    private const SYSTEM_ABILITIES = [self::TRANSMIT, self::QUERY_OFFICIAL];

    public function allows(?int $userId, int $companyId, string $ability): bool
    {
        if ($userId === null || $companyId <= 0) {
            return false; // sem usuário não há autorização implícita
        }
        $membership = DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->first(['role', 'is_owner']);
        if (! $membership) {
            return false;
        }
        if ($ability === self::VIEW) {
            return true;
        }
        $roles = $ability === self::HOMOLOGATION_ADMIN
            ? (array) config('esocial.homologation_admin_roles', [])
            : (array) config('esocial.permissions.'.$ability, []);
        if ($roles === []) {
            return false;
        }
        $role = (bool) $membership->is_owner ? 'owner' : (string) $membership->role;

        return in_array($role, $roles, true) || in_array((string) $membership->role, $roles, true);
    }

    public function allowsContext(OperationContext $context, int $companyId, string $ability): bool
    {
        if (! $context->isSystem()) {
            return $this->allows($context->userId, $companyId, $ability);
        }
        if (! in_array($ability, self::SYSTEM_ABILITIES, true)) {
            return false;
        }

        return in_array($context->process, (array) config('esocial.permissions.system.'.$ability, []), true);
    }

    /** Mapa para a interface (o que este usuário pode fazer). */
    public function forUser(?int $userId, int $companyId): array
    {
        return [
            'view' => $this->allows($userId, $companyId, self::VIEW),
            'prepare' => $this->allows($userId, $companyId, self::PREPARE),
            'transmit' => $this->allows($userId, $companyId, self::TRANSMIT),
            'query_official' => $this->allows($userId, $companyId, self::QUERY_OFFICIAL),
            'cancel_aso' => $this->allows($userId, $companyId, self::CANCEL_ASO),
            'homologation_admin' => $this->allows($userId, $companyId, self::HOMOLOGATION_ADMIN),
        ];
    }
}
