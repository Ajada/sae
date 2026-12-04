<?php

namespace App\Services\Esocial\S2220\Enums;

/** exMedOcup/tpExameOcup — leiaute S-1.3, evento S-2220. */
enum TipoExameOcupacional: int
{
    case Admissional = 0;
    case Periodico = 1;
    case RetornoAoTrabalho = 2;
    case MudancaDeFuncaoOuRisco = 3;
    case MonitoracaoPontual = 4;
    case Demissional = 9;

    /** Converte o tipo usado na tabela `asos` do S.A.E (asos.exam_type). */
    public static function fromSaeExamType(string $examType): ?self
    {
        return match ($examType) {
            'admissional' => self::Admissional,
            'periodico' => self::Periodico,
            'retorno' => self::RetornoAoTrabalho,
            'mudanca_risco' => self::MudancaDeFuncaoOuRisco,
            'monitoracao_pontual' => self::MonitoracaoPontual,
            'demissional' => self::Demissional,
            default => null,
        };
    }
}
