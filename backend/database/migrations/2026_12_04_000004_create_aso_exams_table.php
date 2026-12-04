<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exames/avaliações realizados de cada ASO (S-2220, grupo exame, 1 a 99 por ASO).
 * Exclusão lógica (soft delete): exames removidos pelo operador permanecem no banco.
 * A unicidade (ASO + data + procedimento) entre registros ativos é garantida na aplicação,
 * sob lock do ASO, porque um índice único conflitaria com registros excluídos logicamente.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('aso_exams', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_aso_exams_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_aso_exams_company')->restrictOnDelete();
            $table->foreignId('aso_id')->constrained('asos', 'id', 'fk_aso_exams_aso')->restrictOnDelete();
            $table->date('exam_date');                                   // dtExm
            $table->char('procedure_code', 4);                           // procRealizado (Tabela 27)
            $table->text('observation')->nullable();                     // obsProc (até 999)
            $table->unsignedTinyInteger('exam_order')->nullable();       // ordExame: 1 inicial, 2 sequencial
            $table->unsignedTinyInteger('result_indication')->nullable(); // indResult: 1 a 4
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_aso_exams_creator')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'aso_id'], 'idx_aso_exams_tenant_aso');
            $table->index(['aso_id', 'exam_date', 'procedure_code'], 'idx_aso_exams_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aso_exams');
    }
};
