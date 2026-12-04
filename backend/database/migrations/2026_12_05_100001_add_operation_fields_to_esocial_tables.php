<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 7 — operação controlada: agenda de consultas, invalidação de preparação (ASO cancelado), processo
 * interno que iniciou cada operação e situação da assinatura do retorno oficial. Só colunas novas e anuláveis.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('esocial_events', function (Blueprint $table) {
            $table->dateTime('next_query_at')->nullable()->after('last_queried_at');
            $table->dateTime('invalidated_at')->nullable()->after('superseded_at');
            $table->string('invalidation_reason', 40)->nullable()->after('invalidated_at');
            $table->index(['status', 'next_query_at'], 'idx_es_events_poll');
        });
        Schema::table('esocial_transmission_attempts', function (Blueprint $table) {
            $table->string('system_process', 60)->nullable()->after('requested_by');
        });
        Schema::table('esocial_status_queries', function (Blueprint $table) {
            $table->string('system_process', 60)->nullable()->after('requested_by');
            $table->string('return_signature', 30)->nullable()->after('receipt_number');
        });
    }

    public function down(): void
    {
        Schema::table('esocial_status_queries', function (Blueprint $table) {
            $table->dropColumn(['system_process', 'return_signature']);
        });
        Schema::table('esocial_transmission_attempts', function (Blueprint $table) {
            $table->dropColumn('system_process');
        });
        Schema::table('esocial_events', function (Blueprint $table) {
            $table->dropIndex('idx_es_events_poll');
            $table->dropColumn(['next_query_at', 'invalidated_at', 'invalidation_reason']);
        });
    }
};
