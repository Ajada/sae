<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Support\Facades\DB;

/** Conta ativa (tenant) e permissão de gestão de credenciais. */
trait ResolvesAccountAccess
{
    protected function tenant(): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)
            ->where('user_id', auth()->id())->exists(), 403);

        return $id;
    }

    protected function canManageCredentials(): bool
    {
        $membership = DB::table('company_user')->where('company_id', $this->tenant())
            ->where('user_id', auth()->id())->first(['role', 'is_owner']);

        return $membership && ((bool) $membership->is_owner
            || in_array((string) $membership->role, (array) config('certificates.manager_roles', ['owner', 'admin']), true));
    }

    protected function ensureCredentialManager(): void
    {
        abort_unless($this->canManageCredentials(), 403, 'Somente responsáveis pela conta podem gerenciar certificados e autorizações.');
    }
}
