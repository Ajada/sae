<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identificação do empregador e responsável pelo PCMSO para o S-2220.
 * - legal_nature_code: natureza jurídica (4 dígitos). Define se ideEmpregador/nrInsc usa o
 *   CNPJ completo (1015, 1040, 1074, 1163) ou a base de 8 posições (demais) — Manual do
 *   Desenvolvedor v1.16, seção 8.3.
 * - pcmso_physician_*: exMedOcup/respMonit (grupo opcional).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('managed_companies', function (Blueprint $table) {
            $table->char('legal_nature_code', 4)->nullable()->after('cnpj');
            $table->string('pcmso_physician_name', 70)->nullable()->after('notes');
            $table->string('pcmso_physician_crm', 10)->nullable()->after('pcmso_physician_name');
            $table->char('pcmso_physician_uf', 2)->nullable()->after('pcmso_physician_crm');
            $table->char('pcmso_physician_cpf', 11)->nullable()->after('pcmso_physician_uf');
        });
    }

    public function down(): void
    {
        Schema::table('managed_companies', function (Blueprint $table) {
            $table->dropColumn(['legal_nature_code', 'pcmso_physician_name', 'pcmso_physician_crm', 'pcmso_physician_uf', 'pcmso_physician_cpf']);
        });
    }
};
