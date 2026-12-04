<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelas de referência GLOBAIS do eSocial (não pertencem a um assinante):
 * Tabela 27 (procedimentos diagnósticos) e Tabela 01 (categorias de trabalhadores).
 * Carga: EsocialReferenceTablesSeeder (dados oficiais em database/data/esocial).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('esocial_procedures', function (Blueprint $table) {
            $table->id();
            $table->char('code', 4)->unique('uq_esocial_proc_code');
            $table->string('description', 500);
            $table->string('source_version', 60);
            $table->timestamps();
        });

        Schema::create('esocial_worker_categories', function (Blueprint $table) {
            $table->id();
            $table->char('code', 3)->unique('uq_esocial_categ_code');
            $table->string('group_name', 120);
            $table->string('description', 500);
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('source_version', 60);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esocial_worker_categories');
        Schema::dropIfExists('esocial_procedures');
    }
};
