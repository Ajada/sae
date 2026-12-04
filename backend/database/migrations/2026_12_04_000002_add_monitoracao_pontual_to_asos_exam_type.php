<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acrescenta 'monitoracao_pontual' (tpExameOcup = 4) ao enum asos.exam_type.
 * Apenas ACRESCENTA um valor ao final da lista; valores existentes são preservados.
 */
return new class extends Migration {
    private const OLD = ['admissional', 'periodico', 'retorno', 'mudanca_risco', 'demissional'];
    private const NEW = ['admissional', 'periodico', 'retorno', 'mudanca_risco', 'demissional', 'monitoracao_pontual'];

    public function up(): void
    {
        $this->setValues(self::NEW);
    }

    public function down(): void
    {
        // Não reverter se houver ASOs com o novo tipo: a reversão destruiria dados.
        if (DB::table('asos')->where('exam_type', 'monitoracao_pontual')->exists()) {
            throw new RuntimeException('Há ASOs de monitoração pontual; reversão bloqueada para preservar os dados.');
        }
        $this->setValues(self::OLD);
    }

    private function setValues(array $values): void
    {
        if (DB::getDriverName() === 'mysql') {
            $list = implode(',', array_map(fn ($v) => "'".$v."'", $values));
            DB::statement("ALTER TABLE asos MODIFY exam_type ENUM($list) NOT NULL");

            return;
        }

        Schema::table('asos', function (Blueprint $table) use ($values) {
            $table->enum('exam_type', $values)->change();
        });
    }
};
