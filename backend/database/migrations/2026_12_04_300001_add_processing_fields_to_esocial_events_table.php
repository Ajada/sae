<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 6 — resultado oficial do processamento, conciliação e integridade do conteúdo preparado.
 * Somente colunas novas e anuláveis (não destrutiva). Rollback remove apenas o que foi adicionado.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('esocial_events', function (Blueprint $table) {
            // Integridade: impressão (HMAC por seção) do conteúdo ocupacional assinado. Sem dados legíveis.
            $table->json('content_fingerprint')->nullable()->after('xml_size');
            // Resultado oficial (somente consulta REAL; simulações nunca escrevem aqui).
            $table->string('result_source', 20)->nullable()->after('receipt_number');   // official
            $table->dateTime('processed_at')->nullable()->after('result_source');       // dhProcessamento do eSocial
            $table->dateTime('result_recorded_at')->nullable()->after('processed_at');  // quando o S.A.E registrou
            $table->string('last_event_response_code', 10)->nullable()->after('last_response_code');
            $table->boolean('duplicate_receipt')->default(false)->after('result_recorded_at'); // evtDupl=true
            $table->unsignedSmallInteger('queries_count')->default(0)->after('attempts_count');
            $table->dateTime('last_queried_at')->nullable()->after('queries_count');
            // Conciliação de resultado desconhecido.
            $table->string('reconciliation_status', 30)->nullable()->after('status');   // needs_intervention | resolved
            $table->string('reconciliation_reason', 60)->nullable()->after('reconciliation_status');
            // Substituição auditada de preparação não enviada (o registro antigo é preservado).
            $table->foreignId('superseded_by_event_id')->nullable()->after('rectifies_event_id')
                ->constrained('esocial_events', 'id', 'fk_es_events_superseded_by')->restrictOnDelete();
            $table->dateTime('superseded_at')->nullable()->after('superseded_by_event_id');
        });
    }

    public function down(): void
    {
        Schema::table('esocial_events', function (Blueprint $table) {
            $table->dropForeign('fk_es_events_superseded_by');
            $table->dropColumn(['content_fingerprint', 'result_source', 'processed_at', 'result_recorded_at',
                'last_event_response_code', 'duplicate_receipt', 'queries_count', 'last_queried_at',
                'reconciliation_status', 'reconciliation_reason', 'superseded_by_event_id', 'superseded_at']);
        });
    }
};
