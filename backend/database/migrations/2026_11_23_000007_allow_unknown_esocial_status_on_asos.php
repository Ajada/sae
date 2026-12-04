<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // NULL significa status do envio desconhecido; diferente de false (não transmitido).
        if (DB::getDriverName() === 'mysql') {
            // Mantido idêntico ao comando já aplicado nos bancos MySQL existentes.
            DB::statement('ALTER TABLE asos MODIFY esocial_submitted TINYINT(1) NULL DEFAULT NULL');
            return;
        }

        // Outros drivers (SQLite dos testes): mesmo efeito via Schema Builder.
        Schema::table('asos', function (Blueprint $table) {
            $table->boolean('esocial_submitted')->nullable()->default(null)->change();
        });
    }
    public function down(): void
    {
        // Sem reversão automática: poderia apagar a distinção de registros desconhecidos.
    }
};
