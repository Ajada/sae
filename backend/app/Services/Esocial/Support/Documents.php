<?php

namespace App\Services\Esocial\Support;

/** Verificação de dígitos de CPF e CNPJ (numérico ou alfanumérico). */
final class Documents
{
    public static function isValidCpf(string $cpf): bool
    {
        if (! preg_match('/^\d{11}$/', $cpf) || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($length = 9; $length < 11; $length++) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += ((int) $cpf[$i]) * ($length + 1 - $i);
            }
            $digit = ($sum * 10) % 11;
            if ($digit === 10) {
                $digit = 0;
            }
            if ($digit !== (int) $cpf[$length]) {
                return false;
            }
        }

        return true;
    }

    /**
     * CNPJ com 14 posições: 12 alfanuméricas + 2 dígitos verificadores.
     * Cada caractere vale (código ASCII - 48), o que mantém o cálculo tradicional
     * para CNPJs numéricos e cobre o CNPJ alfanumérico aceito pelo tipo TS_cnpj.
     */
    public static function isValidCnpj(string $cnpj): bool
    {
        if (! preg_match('/^[A-Z0-9]{12}\d{2}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $weights = $length === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (ord($cnpj[$i]) - 48) * $weights[$i];
            }
            $rest = $sum % 11;
            $digit = $rest < 2 ? 0 : 11 - $rest;
            if ($digit !== (int) $cnpj[$length]) {
                return false;
            }
        }

        return true;
    }
}
