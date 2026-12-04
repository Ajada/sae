<?php

namespace Tests\Concerns;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Dados EXCLUSIVAMENTE FICTÍCIOS para o S-2220.
 * - CNPJ 11.222.333/0001-81 e CPFs 529.982.247-25 / 111.444.777-35 são números de teste
 *   conhecidos (dígitos verificadores válidos), sem relação com pessoas reais.
 * - Códigos de procedimento: apenas formato de 4 dígitos; NÃO foram conferidos com a
 *   Tabela 27 (exceto 0281 e 9999, usados por regras condicionais do XSD).
 * - Nomes e CRMs inventados.
 */
trait S2220Fixtures
{
    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 10:30:15', new DateTimeZone('America/Sao_Paulo'));
    }

    protected function validInput(array $overrides = []): array
    {
        $base = [
            'ideEvento' => ['indRetif' => 1, 'tpAmb' => 2],
            'ideEmpregador' => ['tpInsc' => 1, 'nrInsc' => '11222333'],
            'ideVinculo' => ['cpfTrab' => '52998224725', 'matricula' => 'FICT-0001'],
            'exMedOcup' => [
                'tpExameOcup' => 1,
                'aso' => [
                    'dtAso' => '2026-11-20',
                    'resAso' => 1,
                    'exame' => [
                        ['dtExm' => '2026-11-20', 'procRealizado' => '1234', 'indResult' => 1],
                        ['dtExm' => '2026-11-18', 'procRealizado' => '4321'],
                    ],
                    'medico' => ['nmMed' => 'Medica Ficticia de Teste', 'nrCRM' => '000123', 'ufCRM' => 'SP'],
                ],
                'respMonit' => [
                    'cpfResp' => '11144477735',
                    'nmResp' => 'Coordenador Ficticio PCMSO',
                    'nrCRM' => '000456',
                    'ufCRM' => 'RJ',
                ],
            ],
        ];

        return array_replace_recursive($base, $overrides);
    }

    /** Remove uma chave por caminho "a.b.c". */
    protected function without(array $input, string $path): array
    {
        $keys = explode('.', $path);
        $last = array_pop($keys);
        $ref = &$input;
        foreach ($keys as $key) {
            $ref = &$ref[$key];
        }
        unset($ref[$last]);

        return $input;
    }

    protected function xsdDir(): string
    {
        return base_path('resources/esocial/xsd/S-1.3/2026-12-01');
    }
}
