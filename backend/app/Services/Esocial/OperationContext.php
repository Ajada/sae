<?php

namespace App\Services\Esocial;

use InvalidArgumentException;

/**
 * Quem inicia uma operação eSocial (PR 7). Substitui o antigo "userId = null", que NÃO pode significar
 * autorização. Há só dois tipos, ambos explícitos:
 *  - user(id): operação iniciada por um usuário; vale a permissão do papel dele na conta;
 *  - system(processo): rotina interna nomeada (ex.: 'scheduler:processing-poll'). Só é autorizada se o
 *    processo estiver listado em esocial.permissions.system.<ação> (listas VAZIAS por padrão) e é sempre
 *    auditada com o nome do processo. Um comando CLI não ganha permissão por ser CLI.
 */
final readonly class OperationContext
{
    private function __construct(public ?int $userId, public ?string $process)
    {
    }

    public static function user(int $userId): self
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Usuário inválido.');
        }

        return new self($userId, null);
    }

    public static function system(string $process): self
    {
        if (! preg_match('/^[a-z0-9][a-z0-9:._-]{2,59}$/', $process)) {
            throw new InvalidArgumentException('Nome de processo interno inválido.');
        }

        return new self(null, $process);
    }

    public function isSystem(): bool { return $this->process !== null; }

    /** Rótulo de auditoria, sem dados pessoais. */
    public function actor(): string
    {
        return $this->isSystem() ? 'system:'.$this->process : 'user:'.$this->userId;
    }
}
