<?php

namespace App\Services\Credentials;

use App\Models\DigitalCertificate;
use App\Models\ManagedCompany;
use App\Models\TransmissionAuthorization;
use App\Services\ActivityLogger;
use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Support\Facades\DB;

/**
 * Registra a relação transmissor -> empregador.
 *
 * Situações de verificação (nenhuma equivale a confirmação do eSocial):
 *  - not_verified: cadastrada sem declaração;
 *  - declared: o operador declara que a procuração existe e informa a referência;
 *  - validated: um gestor conferiu na fonte oficial e registrou COMO conferiu (validation_method).
 *    Uso próprio é validado automaticamente pela titularidade (CNPJ base do certificado = empregador).
 */
final class TransmissionAuthorizationService
{
    public function __construct(private readonly ActivityLogger $logger)
    {
    }

    public static function cnpjBase(string $document): string
    {
        return substr($document, 0, 8);
    }

    public function create(ManagedCompany $company, DigitalCertificate $certificate, array $data, ?int $userId): TransmissionAuthorization
    {
        if ($company->company_id !== $certificate->company_id) {
            throw new CredentialException('tenant_mismatch', 'Certificado e empresa pertencem a contas diferentes.', 404);
        }
        if ($certificate->status !== DigitalCertificate::ACTIVE || ! $certificate->hasKeyMaterial()) {
            throw new CredentialException('certificate_unavailable', 'Selecione um certificado ativo.');
        }
        if ($certificate->isExpired()) {
            throw new CredentialException('certificate_expired', 'O certificado selecionado está vencido.');
        }

        $sameHolder = $certificate->holder_type === 'cnpj'
            && self::cnpjBase($certificate->holder_document) === self::cnpjBase((string) $company->cnpj);
        $usage = $data['usage_type'];

        if ($usage === TransmissionAuthorization::OWN && ! $sameHolder) {
            throw new CredentialException('incompatible_holder',
                'O titular do certificado não é este empregador. Para transmitir por terceiros, use "Representação" com a procuração.');
        }
        if ($usage === TransmissionAuthorization::REPRESENTATION && $sameHolder) {
            throw new CredentialException('incompatible_holder', 'O certificado é do próprio empregador. Use "Uso próprio".');
        }

        $duplicate = TransmissionAuthorization::where('managed_company_id', $company->id)
            ->where('digital_certificate_id', $certificate->id)->where('status', 'active')->exists();
        if ($duplicate) {
            throw new CredentialException('duplicate', 'Já existe autorização ativa deste certificado para esta empresa.');
        }

        $values = [
            'company_id' => $company->company_id,
            'managed_company_id' => $company->id,
            'digital_certificate_id' => $certificate->id,
            'usage_type' => $usage,
            'employer_document' => (string) $company->cnpj,
            'transmitter_document' => $certificate->holder_document,
            'valid_from' => $data['valid_from'] ?? null,
            'valid_until' => $data['valid_until'] ?? null,
            'created_by' => $userId,
            'status' => 'active',
        ];
        if ($usage === TransmissionAuthorization::OWN) {
            $values += ['verification_status' => TransmissionAuthorization::VALIDATED, 'validated_by' => $userId, 'validated_at' => now(),
                'validation_method' => 'Titularidade conferida localmente pelo S.A.E: CNPJ base do certificado igual ao do empregador. Não é validação do eSocial.'];
        } else {
            $declared = (bool) ($data['declared'] ?? false);
            $values += [
                'authorization_kind' => $data['authorization_kind'],
                'authorization_reference' => $data['authorization_reference'],
                'verification_status' => $declared ? TransmissionAuthorization::DECLARED : TransmissionAuthorization::NOT_VERIFIED,
                'declared_by' => $declared ? $userId : null,
                'declared_at' => $declared ? now() : null,
            ];
        }

        $authorization = TransmissionAuthorization::create($values);
        $this->logger->log('transmission_authorization.created', $authorization, newValues: $this->auditView($authorization),
            companyId: $company->company_id, userId: $userId);

        return $authorization;
    }

    public function validate(TransmissionAuthorization $authorization, string $method, ?int $userId): TransmissionAuthorization
    {
        if ($authorization->status !== 'active') {
            throw new CredentialException('not_active', 'Autorização revogada não pode ser validada.');
        }
        if ($authorization->usage_type !== TransmissionAuthorization::REPRESENTATION) {
            throw new CredentialException('not_applicable', 'Uso próprio é validado pela titularidade do certificado.');
        }
        if ($authorization->verification_status === TransmissionAuthorization::VALIDATED) {
            throw new CredentialException('already_validated', 'Autorização já validada.');
        }
        $authorization->forceFill(['verification_status' => TransmissionAuthorization::VALIDATED, 'validated_by' => $userId,
            'validated_at' => now(), 'validation_method' => mb_substr($method, 0, 255)])->save();
        $this->logger->log('transmission_authorization.validated', $authorization, newValues: $this->auditView($authorization),
            companyId: $authorization->company_id, userId: $userId);

        return $authorization;
    }

    public function revoke(TransmissionAuthorization $authorization, string $reason, ?int $userId): TransmissionAuthorization
    {
        if ($authorization->status === 'revoked') {
            throw new CredentialException('already_revoked', 'Autorização já revogada.');
        }
        DB::transaction(fn () => $authorization->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $userId,
            'revocation_reason' => mb_substr($reason, 0, 255)])->save());
        $this->logger->log('transmission_authorization.revoked', $authorization, newValues: ['uuid' => $authorization->uuid,
            'reason' => mb_substr($reason, 0, 255)], companyId: $authorization->company_id, userId: $userId);

        return $authorization;
    }

    private function auditView(TransmissionAuthorization $a): array
    {
        return ['uuid' => $a->uuid, 'usage_type' => $a->usage_type, 'employer_document' => $a->employer_document,
            'transmitter_document' => $a->transmitter_document, 'authorization_kind' => $a->authorization_kind,
            'authorization_reference' => $a->authorization_reference, 'verification_status' => $a->verification_status];
    }
}
