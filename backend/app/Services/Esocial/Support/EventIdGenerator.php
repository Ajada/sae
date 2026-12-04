<?php

namespace App\Services\Esocial\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Identificador do evento (atributo Id de evtXXXX).
 *
 * Manual de Orientação do Desenvolvedor eSocial v1.16 (ago/2026), seção 8.3:
 *   "ID" (2) + tipo de inscrição (1) + nº de inscrição com zeros à direita até 14 posições (14)
 *   + data/hora de geração AAAAMMDDhhmmss (14) + sequencial (5) = 36 posições.
 * XSD (tipos.xsd, TS_Id): length 36, pattern ID\d{1}[A-Z0-9]{12}\d{21}.
 *
 * O sequencial é de "livre preenchimento do empregador". A unicidade definitiva entre
 * eventos deve ser garantida pela camada de persistência/transmissão (PR futuro).
 */
final class EventIdGenerator
{
    public const PATTERN = '/^ID\d[A-Z0-9]{12}\d{21}$/';

    public function __construct(private readonly string $timezone = 'America/Sao_Paulo')
    {
    }

    public function generate(Empregador $empregador, ?DateTimeInterface $generatedAt = null, ?int $sequence = null): string
    {
        $sequence ??= random_int(1, 99999);
        if ($sequence < 1 || $sequence > 99999) {
            throw new InvalidArgumentException('Sequencial do Id deve estar entre 1 e 99999.');
        }

        $nrInsc = $empregador->nrInsc;
        $validInsc = $empregador->tpInsc === TipoInscricao::Cpf
            ? (bool) preg_match('/^\d{11}$/', $nrInsc)
            : (bool) preg_match('/^([A-Z0-9]{8}|[A-Z0-9]{12}\d{2})$/', $nrInsc);
        if (! $validInsc) {
            throw new InvalidArgumentException('Número de inscrição do empregador incompatível com o tipo de inscrição.');
        }

        $at = DateTimeImmutable::createFromInterface($generatedAt ?? new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone($this->timezone));

        $id = 'ID'
            .$empregador->tpInsc->value
            .str_pad($nrInsc, 14, '0', STR_PAD_RIGHT)
            .$at->format('YmdHis')
            .str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        if (! self::isValid($id)) {
            // Não deve ocorrer com entradas validadas; protege contra regressões.
            throw new InvalidArgumentException('Id de evento gerado fora do padrão oficial.');
        }

        return $id;
    }

    public static function isValid(string $id): bool
    {
        return strlen($id) === 36 && (bool) preg_match(self::PATTERN, $id);
    }
}
