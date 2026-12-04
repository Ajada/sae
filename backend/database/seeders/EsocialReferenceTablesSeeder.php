<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Carga idempotente das tabelas oficiais do eSocial (Tabela 27 e Tabela 01).
 * Insere ou atualiza pelo código; NUNCA apaga registros. Fonte: database/data/esocial/README.md.
 *
 * Uso: php artisan db:seed --class=EsocialReferenceTablesSeeder
 */
class EsocialReferenceTablesSeeder extends Seeder
{
    public const SOURCE_VERSION = 'S-1.3 cons. NT 08/2026';

    public function run(): void
    {
        $now = now();
        $dir = database_path('data/esocial');

        $procedures = array_map(fn (array $r) => [
            'code' => $r['codigo'], 'description' => $r['descricao'],
            'source_version' => self::SOURCE_VERSION, 'created_at' => $now, 'updated_at' => $now,
        ], $this->read($dir.'/tabela_27_procedimentos.csv', ['codigo', 'descricao'], '/^\d{4}$/'));

        $categories = array_map(fn (array $r) => [
            'code' => $r['codigo'], 'group_name' => $r['grupo'], 'description' => $r['descricao'],
            'valid_from' => $this->date($r['inicio']), 'valid_until' => $this->date($r['termino']),
            'source_version' => self::SOURCE_VERSION, 'created_at' => $now, 'updated_at' => $now,
        ], $this->read($dir.'/tabela_01_categorias.csv', ['codigo', 'grupo', 'descricao', 'inicio', 'termino'], '/^\d{3}$/'));

        DB::transaction(function () use ($procedures, $categories) {
            foreach (array_chunk($procedures, 200) as $chunk) {
                DB::table('esocial_procedures')->upsert($chunk, ['code'], ['description', 'source_version', 'updated_at']);
            }
            DB::table('esocial_worker_categories')->upsert($categories, ['code'],
                ['group_name', 'description', 'valid_from', 'valid_until', 'source_version', 'updated_at']);
        });
    }

    /** @return list<array<string,string>> */
    private function read(string $path, array $header, string $codePattern): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException('Arquivo de referência ausente: '.basename($path));
        }
        $fh = fopen($path, 'r');
        $found = fgetcsv($fh, escape: '\\');
        if ($found !== $header) {
            throw new RuntimeException('Cabeçalho inesperado em '.basename($path));
        }
        $rows = [];
        while (($row = fgetcsv($fh, escape: '\\')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($header) || ! preg_match($codePattern, $row[0])) {
                throw new RuntimeException('Linha inválida em '.basename($path).': código '.($row[0] ?? '?'));
            }
            $rows[] = array_combine($header, $row);
        }
        fclose($fh);

        return $rows;
    }

    private function date(string $value): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!d/m/Y', trim($value));

        return $d ? $d->format('Y-m-d') : null;
    }
}
