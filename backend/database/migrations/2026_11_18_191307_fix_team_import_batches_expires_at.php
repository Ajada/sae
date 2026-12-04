<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Correção específica do MySQL (TIMESTAMP -> DATETIME). Em SQLite (testes em
        // memória) a coluna criada pela migration original já é não nula e sem
        // atualização automática, portanto não há o que corrigir.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("
            ALTER TABLE team_import_batches
            MODIFY COLUMN expires_at DATETIME NOT NULL
        ");
    }

    public function down(): void
    {
        // Sem reversão automática para evitar
        // reintroduzir o comportamento anterior.
    }
};
