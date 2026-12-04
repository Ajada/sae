<?php

namespace App\Services\Credentials;

use App\Models\DigitalCertificate;
use App\Models\ManagedCompany;
use App\Models\TransmissionAuthorization;
use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Support\Carbon;

/**
 * Seleciona a credencial autorizada para transmitir eventos de um empregador (uso FUTURO pela
 * transmissão). Não assina e não transmite. Não abre o material criptográfico.
 *
 * Uma autorização é utilizável somente se TODAS as condições valem:
 *  - autorização ativa, da mesma conta e da mesma empresa, dentro da vigência informada;
 *  - documentos retratados ainda coincidem (CNPJ da empresa e titular do certificado);
 *  - uso próprio: CNPJ base do titular = empregador;  representação: situação "validated";
 *  - certificado ativo, com material, dentro da validade.
 */
final class TransmissionCredentialResolver
{
    /** @return array{usable: bool, certificate: ?DigitalCertificate, authorization: ?TransmissionAuthorization, reasons: list<array{code: string, message: string, authorization: ?string}>} */
    public function resolve(ManagedCompany $company, ?Carbon $now = null): array
    {
        $now ??= now();
        $candidates = TransmissionAuthorization::with('certificate')
            ->where('company_id', $company->company_id)
            ->where('managed_company_id', $company->id)
            ->orderByRaw("CASE verification_status WHEN 'validated' THEN 0 WHEN 'declared' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->get();

        $reasons = [];
        if ($candidates->isEmpty()) {
            $reasons[] = ['code' => 'no_authorization', 'message' => 'Nenhuma autorização de transmissão cadastrada para esta empresa.', 'authorization' => null];
        }

        foreach ($candidates as $authorization) {
            $problems = $this->problems($company, $authorization, $now);
            if ($problems === []) {
                return ['usable' => true, 'certificate' => $authorization->certificate, 'authorization' => $authorization, 'reasons' => []];
            }
            foreach ($problems as [$code, $message]) {
                $reasons[] = ['code' => $code, 'message' => $message, 'authorization' => $authorization->uuid];
            }
        }

        return ['usable' => false, 'certificate' => null, 'authorization' => null, 'reasons' => $reasons];
    }

    /** Para a transmissão futura: lança exceção com o primeiro motivo se não houver credencial utilizável. */
    public function requireFor(ManagedCompany $company): array
    {
        $result = $this->resolve($company);
        if (! $result['usable']) {
            $first = $result['reasons'][0] ?? ['code' => 'no_authorization', 'message' => 'Sem credencial autorizada.'];
            throw new CredentialException($first['code'], $first['message']);
        }

        return $result;
    }

    /** @return list<array{0: string, 1: string}> */
    private function problems(ManagedCompany $company, TransmissionAuthorization $a, Carbon $now): array
    {
        $p = [];
        $cert = $a->certificate;
        if ($a->status !== 'active') {
            return [['authorization_revoked', 'Autorização revogada.']];
        }
        if ($a->valid_from && $a->valid_from->gt($now->copy()->startOfDay())) {
            $p[] = ['authorization_not_started', 'Autorização ainda não vigente.'];
        }
        if ($a->valid_until && $a->valid_until->lt($now->copy()->startOfDay())) {
            $p[] = ['authorization_expired', 'Autorização (procuração) vencida.'];
        }
        if ($a->employer_document !== (string) $company->cnpj) {
            $p[] = ['employer_changed', 'O CNPJ da empresa mudou desde o cadastro da autorização.'];
        }
        if (! $cert || $cert->company_id !== $company->company_id) {
            return [...$p, ['certificate_unavailable', 'Certificado não disponível para esta conta.']];
        }
        if ($cert->status === DigitalCertificate::REVOKED) {
            $p[] = ['certificate_revoked', 'Certificado revogado.'];
        } elseif ($cert->status === DigitalCertificate::REPLACED) {
            $p[] = ['certificate_replaced', 'Certificado substituído; atualize a autorização.'];
        } elseif (! $cert->hasKeyMaterial()) {
            $p[] = ['certificate_unavailable', 'Material do certificado indisponível.'];
        }
        if ($cert->isExpired($now)) {
            $p[] = ['certificate_expired', 'Certificado vencido.'];
        } elseif ($cert->isNotYetValid($now)) {
            $p[] = ['certificate_not_yet_valid', 'Certificado ainda não válido.'];
        }
        if ($a->transmitter_document !== $cert->holder_document) {
            $p[] = ['transmitter_mismatch', 'O titular do certificado não corresponde ao transmissor autorizado.'];
        }
        if ($a->usage_type === TransmissionAuthorization::OWN) {
            if ($cert->holder_type !== 'cnpj' || TransmissionAuthorizationService::cnpjBase($cert->holder_document) !== TransmissionAuthorizationService::cnpjBase((string) $company->cnpj)) {
                $p[] = ['incompatible_holder', 'Uso próprio exige certificado do próprio empregador.'];
            }
        } elseif ($a->verification_status !== TransmissionAuthorization::VALIDATED) {
            $p[] = ['authorization_not_validated', $a->verification_status === TransmissionAuthorization::DECLARED
                ? 'Procuração apenas declarada; um gestor precisa validá-la antes do uso.'
                : 'Procuração não verificada; declare e valide antes do uso.'];
        }

        return $p;
    }
}
