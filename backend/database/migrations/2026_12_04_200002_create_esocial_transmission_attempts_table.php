<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histórico de tentativas de transmissão de um evento (PR 5). Sempre com o MESMO XML assinado e o mesmo Id.
 * Guarda somente metadados e o retorno estruturado (códigos, protocolo, ocorrências); nunca o XML do
 * evento, certificado ou chave. `simulated` = tentativa feita com transporte simulado (nada saiu da máquina).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('esocial_transmission_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_es_attempts_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_es_attempts_company')->restrictOnDelete();
            $table->foreignId('esocial_event_id')->constrained('esocial_events', 'id', 'fk_es_attempts_event')->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->boolean('simulated')->default(false);
            $table->boolean('dry_run')->default(false);               // não altera a situação do evento
            $table->string('transport', 20);                          // simulated | curl
            $table->unsignedTinyInteger('environment');
            $table->string('endpoint_host', 120)->nullable();
            $table->string('outcome', 30)->nullable();                // ver EsocialTransmissionAttempt::OUTCOMES
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('response_code', 10)->nullable();          // cdResposta
            $table->string('response_description', 500)->nullable();
            $table->string('protocol', 60)->nullable();
            $table->json('occurrences')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->char('lote_sha256', 64)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users', 'id', 'fk_es_attempts_user')->nullOnDelete();
            $table->timestamps();

            $table->unique(['esocial_event_id', 'attempt_number'], 'uq_es_attempts_number');
            $table->index(['company_id', 'esocial_event_id'], 'idx_es_attempts_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esocial_transmission_attempts');
    }
};
