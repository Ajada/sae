<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificados digitais A1 (PKCS#12) por CONTA assinante (companies). Não existe certificado global.
 * O arquivo fica cifrado no disco `certificates`; a senha fica cifrada no banco; ambos com uma
 * chave de dados (DEK) própria, que por sua vez é cifrada pela chave mestra (KEK) fora do banco.
 * Os metadados (titular, validade, impressão digital) ficam em claro para consulta e auditoria.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('digital_certificates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('uq_dig_cert_uuid');
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_dig_cert_company')->restrictOnDelete();
            $table->string('label', 120);
            $table->string('certificate_type', 10)->default('A1');

            // Titularidade extraída do certificado (ICP-Brasil: "NOME:DOCUMENTO" no CN).
            $table->string('holder_type', 4);              // cnpj | cpf
            $table->string('holder_document', 14);
            $table->string('holder_name', 255);
            $table->string('subject_cn', 255);
            $table->string('issuer_cn', 255)->nullable();
            $table->string('issuer_organization', 255)->nullable();
            $table->boolean('icp_brasil_hint')->default(false); // indício pelo emissor; cadeia NÃO verificada
            $table->string('serial_number', 100);
            $table->char('thumbprint_sha256', 64);
            $table->dateTime('valid_from');
            $table->dateTime('valid_until');

            // Material protegido (envelope). Nulo após revogação (descarte criptográfico).
            $table->string('storage_path', 255)->nullable();
            $table->text('wrapped_key')->nullable();
            $table->string('key_id', 20)->nullable();
            $table->text('encrypted_password')->nullable();
            $table->char('ciphertext_sha256', 64)->nullable();

            // Ciclo de vida.
            $table->string('status', 12)->default('active');   // active | replaced | revoked
            $table->foreignId('replaced_by_id')->nullable()->constrained('digital_certificates', 'id', 'fk_dig_cert_replaced_by')->nullOnDelete();
            $table->dateTime('replaced_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users', 'id', 'fk_dig_cert_revoked_by')->nullOnDelete();
            $table->string('revocation_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_dig_cert_created_by')->nullOnDelete();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'idx_dig_cert_tenant_status');
            $table->index(['company_id', 'thumbprint_sha256'], 'idx_dig_cert_thumb');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_certificates');
    }
};
