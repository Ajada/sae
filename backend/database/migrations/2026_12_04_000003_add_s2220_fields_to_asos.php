<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dados complementares do S-2220 no ASO. Todas as colunas são anuláveis:
 * ASOs existentes permanecem intactos e passam a constar como "a complementar".
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('asos', function (Blueprint $table) {
            $table->unsignedTinyInteger('aso_result')->nullable()->after('next_due_at');         // resAso: 1 apto, 2 inapto
            $table->string('examining_physician_name', 70)->nullable()->after('aso_result');      // medico/nmMed
            $table->string('examining_physician_crm', 10)->nullable()->after('examining_physician_name'); // medico/nrCRM
            $table->char('examining_physician_uf', 2)->nullable()->after('examining_physician_crm');      // medico/ufCRM
        });
    }

    public function down(): void
    {
        Schema::table('asos', function (Blueprint $table) {
            $table->dropColumn(['aso_result', 'examining_physician_name', 'examining_physician_crm', 'examining_physician_uf']);
        });
    }
};
