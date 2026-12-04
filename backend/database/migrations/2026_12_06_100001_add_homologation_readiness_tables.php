<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 8 — preparação para homologação. Aditiva (não altera dados existentes):
 *  - esocial_status_queries.return_trust: confiança no signatário do retorno (separada da integridade);
 *  - esocial_homologation_declarations: DECLARAÇÕES de que o empregador (S-1000) e o vínculo (S-2200/S-2300)
 *    existem na produção restrita. São afirmações de um usuário, NUNCA verificação no eSocial.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('esocial_status_queries', function (Blueprint $table) {
            $table->string('return_trust', 40)->nullable()->after('return_signature');
        });

        Schema::create('esocial_homologation_declarations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_es_hdecl_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_es_hdecl_company')->restrictOnDelete();
            $table->foreignId('managed_company_id')->constrained('managed_companies', 'id', 'fk_es_hdecl_managed')->restrictOnDelete();
            $table->foreignId('employment_link_id')->nullable()->constrained('employment_links', 'id', 'fk_es_hdecl_link')->restrictOnDelete();
            $table->string('kind', 30);                         // employer_registered | link_registered
            $table->unsignedTinyInteger('environment')->default(2);
            $table->string('note', 255)->nullable();
            $table->foreignId('declared_by')->nullable()->constrained('users', 'id', 'fk_es_hdecl_user')->nullOnDelete();
            $table->dateTime('declared_at');
            $table->dateTime('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users', 'id', 'fk_es_hdecl_wuser')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'managed_company_id', 'kind'], 'idx_es_hdecl_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esocial_homologation_declarations');
        Schema::table('esocial_status_queries', function (Blueprint $table) {
            $table->dropColumn('return_trust');
        });
    }
};
