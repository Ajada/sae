<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eventos eSocial preparados pelo S.A.E (PR 5). Independente de asos.esocial_submitted, que continua
 * sendo apenas a DECLARAÇÃO manual do operador.
 *
 * - event_id: Id oficial do evento (36 posições), único globalmente.
 * - dedupe_key: impede dois eventos "vivos" para o mesmo ASO/tipo (índice único; NULL libera nova
 *   preparação somente após rejeição). Evento aceito mantém a chave (não é sobrescrito); retificação
 *   futura usa outra chave e referencia o original (rectifies_event_id).
 * - XML assinado: CIFRADO em disco privado (envelope DEK/KEK); aqui ficam só caminho, chave embrulhada e hashes.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('esocial_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_es_events_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_es_events_company')->restrictOnDelete();
            $table->foreignId('managed_company_id')->constrained('managed_companies', 'id', 'fk_es_events_managed')->restrictOnDelete();
            $table->foreignId('aso_id')->nullable()->constrained('asos', 'id', 'fk_es_events_aso')->restrictOnDelete();
            $table->string('event_type', 10);                         // S-2220
            $table->char('event_id', 36)->unique('uq_es_events_event_id');
            $table->string('dedupe_key', 120)->nullable()->unique('uq_es_events_dedupe');
            $table->unsignedTinyInteger('environment');               // tpAmb (2 = produção restrita)
            $table->unsignedTinyInteger('indicator_retification')->default(1);
            $table->foreignId('rectifies_event_id')->nullable()->constrained('esocial_events', 'id', 'fk_es_events_rectifies')->restrictOnDelete();

            // Identificação usada no lote (retrato no momento da preparação).
            $table->unsignedTinyInteger('employer_tp_insc');
            $table->string('employer_nr_insc', 14);
            $table->unsignedTinyInteger('transmitter_tp_insc');
            $table->string('transmitter_nr_insc', 14);
            $table->foreignId('digital_certificate_id')->constrained('digital_certificates', 'id', 'fk_es_events_cert')->restrictOnDelete();
            $table->foreignId('transmission_authorization_id')->constrained('transmission_authorizations', 'id', 'fk_es_events_auth')->restrictOnDelete();
            $table->string('usage_type', 16);
            $table->string('local_check', 40);

            // XML assinado protegido em repouso.
            $table->string('xml_path', 255)->nullable();
            $table->text('xml_wrapped_key')->nullable();
            $table->string('xml_key_id', 20)->nullable();
            $table->char('xml_sha256', 64);                           // hash do XML assinado (texto claro)
            $table->char('xml_ciphertext_sha256', 64)->nullable();
            $table->unsignedInteger('xml_size');

            // Ciclo de vida (EsocialEvent::STATUSES) e retorno oficial.
            $table->string('status', 20)->default('prepared');
            $table->unsignedSmallInteger('attempts_count')->default(0);
            $table->string('last_protocol', 60)->nullable();          // protocoloEnvio
            $table->string('last_response_code', 10)->nullable();     // cdResposta
            $table->string('receipt_number', 40)->nullable();         // nrRecibo (futuro: consulta do lote)
            $table->dateTime('received_at')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('rejected_at')->nullable();
            $table->dateTime('status_changed_at')->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users', 'id', 'fk_es_events_prepared_by')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'aso_id'], 'idx_es_events_tenant_aso');
            $table->index(['status', 'status_changed_at'], 'idx_es_events_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esocial_events');
    }
};
