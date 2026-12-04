<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 7 — cancelamento LÓGICO de ASO (SoftDeletes com a coluna cancelled_at). Não altera nenhum ASO existente:
 * só acrescenta colunas anuláveis. Nunca há exclusão física nem cascata.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('asos', function (Blueprint $table) {
            $table->dateTime('cancelled_at')->nullable()->after('created_by');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')
                ->constrained('users', 'id', 'fk_asos_cancelled_by')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable()->after('cancelled_by');
            $table->json('cancellation_snapshot')->nullable()->after('cancellation_reason'); // situação anterior e eventos
            $table->index(['company_id', 'cancelled_at'], 'idx_asos_tenant_cancelled');
        });
    }

    public function down(): void
    {
        Schema::table('asos', function (Blueprint $table) {
            $table->dropForeign('fk_asos_cancelled_by');
            $table->dropIndex('idx_asos_tenant_cancelled');
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_snapshot']);
        });
    }
};
