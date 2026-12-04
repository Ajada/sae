<?php

namespace App\Services\Esocial\S2220;

/** Resultado da transformação de um ASO persistido para a entrada do gerador S-2220. */
final readonly class AsoS2220Input
{
    /**
     * @param array $input entrada no formato do S2220InputMapper (somente dados existentes)
     * @param list<array> $issues pendências detectadas pelo S.A.E (antes do mapper)
     * @param list<array{code: string, message: string}> $blockers impedimentos que não são de preenchimento
     * @param array<int, string> $examUuids índice do exame na entrada => uuid do exame no S.A.E
     */
    public function __construct(
        public array $input,
        public array $issues,
        public array $blockers,
        public array $examUuids,
    ) {
    }
}
