<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 6 — histórico de consultas ao resultado do processamento do lote (reais ou simuladas).
 * Guarda somente o retorno estruturado. As ocorrências (cujo texto pode citar valores do evento) ficam
 * CIFRADAS (cast encrypted). O XML de retorno não é guardado.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('esocial_status_queries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_es_queries_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_es_queries_company')->restrictOnDelete();
            $table->foreignId('esocial_event_id')->constrained('esocial_events', 'id', 'fk_es_queries_event')->restrictOnDelete();
            $table->unsignedSmallInteger('query_number');
            $table->boolean('simulated')->default(false);
            $table->boolean('dry_run')->default(false);                // não altera o evento
            $table->string('transport', 20);
            $table->unsignedTinyInteger('environment');
            $table->string('endpoint_host', 120)->nullable();
            $table->string('protocol', 60)->nullable();
            $table->boolean('protocol_fictitious')->default(false);    // simulação sem protocolo real
            $table->string('outcome', 30)->nullable();                 // ver EsocialStatusQuery::OUTCOMES
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('lote_response_code', 10)->nullable();
            $table->string('lote_response_description', 500)->nullable();
            $table->unsignedInteger('estimated_seconds')->nullable();  // tempoEstimadoConclusao
            $table->string('event_response_code', 10)->nullable();
            $table->string('event_response_description', 500)->nullable();
            $table->string('receipt_number', 60)->nullable();
            $table->boolean('duplicate_receipt')->default(false);
            $table->dateTime('processed_at')->nullable();
            $table->text('occurrences')->nullable();                   // cifrado
            $table->string('error_code', 60)->nullable();
            $table->boolean('applied')->default(false);                // alterou o evento?
            $table->string('event_status_after', 20)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users', 'id', 'fk_es_queries_user')->nullOnDelete();
            $table->timestamps();

            $table->unique(['esocial_event_id', 'query_number'], 'uq_es_queries_number');
            $table->index(['company_id', 'esocial_event_id'], 'idx_es_queries_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esocial_status_queries');
    }
};
