<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relação "transmissor (titular do certificado) -> empregador representado (empresa gerenciada)".
 *  - usage_type: own (empregador transmite com certificado próprio) | representation (procuração);
 *  - verification_status: not_verified | declared | validated (validação HUMANA documentada; não é
 *    confirmação do eSocial, que só ocorre no processamento de um envio real);
 *  - employer_document/transmitter_document: retrato dos documentos no momento do cadastro.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('transmission_authorizations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_tx_auth_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_tx_auth_company')->restrictOnDelete();
            $table->foreignId('managed_company_id')->constrained('managed_companies', 'id', 'fk_tx_auth_managed')->restrictOnDelete();
            $table->foreignId('digital_certificate_id')->constrained('digital_certificates', 'id', 'fk_tx_auth_cert')->restrictOnDelete();

            $table->string('usage_type', 16);                          // own | representation
            $table->string('employer_document', 14);
            $table->string('transmitter_document', 14);
            $table->string('authorization_kind', 40)->nullable();      // procuracao_ecac | procuracao_esocial | outro
            $table->string('authorization_reference', 120)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();

            $table->string('verification_status', 16)->default('not_verified');
            $table->foreignId('declared_by')->nullable()->constrained('users', 'id', 'fk_tx_auth_declared_by')->nullOnDelete();
            $table->dateTime('declared_at')->nullable();
            $table->foreignId('validated_by')->nullable()->constrained('users', 'id', 'fk_tx_auth_validated_by')->nullOnDelete();
            $table->dateTime('validated_at')->nullable();
            $table->string('validation_method', 255)->nullable();

            $table->string('status', 10)->default('active');           // active | revoked
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users', 'id', 'fk_tx_auth_revoked_by')->nullOnDelete();
            $table->string('revocation_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_tx_auth_created_by')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'managed_company_id', 'status'], 'idx_tx_auth_scope');
            $table->index(['digital_certificate_id', 'status'], 'idx_tx_auth_cert');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transmission_authorizations');
    }
};
