<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ideVinculo/codCateg (Tabela 01): usado somente quando o vínculo não tem matrícula
 * (TSVE sem matrícula no S-2300). Matrículas existentes NÃO são alteradas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('employment_links', function (Blueprint $table) {
            $table->char('worker_category_code', 3)->nullable()->after('registration');
        });
    }

    public function down(): void
    {
        Schema::table('employment_links', function (Blueprint $table) {
            $table->dropColumn('worker_category_code');
        });
    }
};
