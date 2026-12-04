<?php

namespace App\Services\Esocial\Signature;

use App\Models\Aso;
use App\Models\DigitalCertificate;
use App\Services\ActivityLogger;
use App\Services\Credentials\DigitalCertificateVault;
use App\Services\Credentials\Exceptions\CredentialException;
use App\Services\Credentials\TransmissionCredentialResolver;
use App\Services\Esocial\S2220\AsoS2220InputBuilder;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use Throwable;

/**
 * Assina o S-2220 de um ASO com a credencial AUTORIZADA para o empregador. Não transmite.
 *
 * Fluxo: prontidão (dados) -> geração do XML (PR 1) -> TransmissionCredentialResolver (conta, empresa,
 * autorização ativa, uso próprio/representação conferida, certificado ativo e válido, titular = transmissor)
 * -> DigitalCertificateVault::withPkcs12 (material só em memória) -> EventXmlSigner -> EventSignatureVerifier
 * (digest, assinatura, referência, Id, certificado esperado e XSD estrito).
 *
 * "Assinatura verificada localmente" NÃO é: cadeia ICP-Brasil validada, procuração validada pelo governo
 * nem evento aceito pelo eSocial.
 */
final class S2220SigningService
{
    public function __construct(
        private readonly AsoS2220ReadinessService $readiness,
        private readonly AsoS2220InputBuilder $builder,
        private readonly S2220XmlGenerator $generator,
        private readonly TransmissionCredentialResolver $resolver,
        private readonly DigitalCertificateVault $vault,
        private readonly EventXmlSigner $signer,
        private readonly EventSignatureVerifier $verifier,
        private readonly ActivityLogger $logger,
    ) {
    }

    /** Uso interno (base para a transmissão futura). Lança S2220SigningException em qualquer impedimento. */
    public function sign(Aso $aso): SignedS2220Event
    {
        // PR 8: ASO cancelado nunca gera evento (nem conferência de assinatura).
        if ($aso->trashed()) {
            throw new S2220SigningException('aso_cancelled', 'O ASO foi cancelado: nenhum evento pode ser gerado.');
        }
        $aso->loadMissing(['managedCompany', 'employmentLink']);
        $company = $aso->managedCompany;

        // 1) Dados completos e localmente válidos (inclui coerência de tenant e bloqueio de ASO já declarado).
        $readiness = $this->readiness->evaluate($aso);
        if ($readiness['status'] !== AsoS2220ReadinessService::READY) {
            throw new S2220SigningException($readiness['status'] === AsoS2220ReadinessService::BLOCKED ? 'blocked' : 'data_incomplete',
                $readiness['status'] === AsoS2220ReadinessService::BLOCKED ? 'Geração do S-2220 bloqueada para este ASO.' : 'Dados do S-2220 incompletos.',
                ['missing' => $readiness['summary']['missing'], 'invalid' => $readiness['summary']['invalid'],
                    'blockers' => array_column($readiness['blockers'], 'code')]);
        }

        // 2) XML do evento (PR 1), já validado no XSD em modo pré-assinatura.
        $event = $this->generator->generate($this->builder->build($aso)->input);

        // 3) Credencial autorizada para ESTE empregador desta conta.
        $resolution = $this->resolver->resolve($company);
        if (! $resolution['usable']) {
            throw new S2220SigningException('credential_unavailable', $resolution['reasons'][0]['message'] ?? 'Sem credencial autorizada.',
                ['reasons' => array_values(array_unique(array_column($resolution['reasons'], 'code')))]);
        }
        /** @var DigitalCertificate $certificate */
        $certificate = $resolution['certificate'];
        $authorization = $resolution['authorization'];
        if ($certificate->company_id !== $aso->company_id || $authorization->company_id !== $aso->company_id
            || $authorization->managed_company_id !== $company->id) {
            throw new S2220SigningException('tenant_mismatch', 'Credencial não pertence à conta/empresa do ASO.');
        }

        // 4) Assinatura com o material aberto somente em memória.
        try {
            $signed = $this->vault->withPkcs12($certificate, function (string $bytes, string $password) use ($certificate, $event) {
                $store = [];
                if (! @openssl_pkcs12_read($bytes, $store, $password)) {
                    throw new S2220SigningException('certificate_unreadable', 'Não foi possível abrir o certificado armazenado.');
                }
                $certPem = (string) ($store['cert'] ?? '');
                $key = openssl_pkey_get_private((string) ($store['pkey'] ?? ''));
                unset($store);
                if ($certPem === '' || $key === false) {
                    throw new S2220SigningException('certificate_unreadable', 'Certificado armazenado sem chave privada.');
                }
                if (openssl_x509_fingerprint($certPem, 'sha256') !== $certificate->thumbprint_sha256) {
                    throw new S2220SigningException('certificate_mismatch', 'O material armazenado não corresponde ao certificado cadastrado.');
                }

                return $this->signer->sign($event->xml, $certPem, $key);
            });
        } catch (CredentialException $e) {
            throw new S2220SigningException('certificate_unreadable', 'Falha ao ler o certificado: '.$e->getMessage(), ['code' => $e->errorCode]);
        } catch (SignatureException $e) {
            throw new S2220SigningException($e->errorCode, $e->getMessage());
        }

        // 5) Verificação independente, incluindo XSD estrito e certificado esperado.
        $verification = $this->verifier->verify($signed, (string) config('esocial.xsd_path').DIRECTORY_SEPARATOR.S2220XmlGenerator::XSD_FILE,
            $event->eventId, $certificate->thumbprint_sha256);
        if (! $verification->valid) {
            throw new S2220SigningException('signature_invalid', 'A assinatura não passou na verificação local.', ['failed' => $verification->failedChecks()]);
        }

        return new SignedS2220Event($event->eventId, $signed, $certificate->uuid, $authorization->uuid,
            $authorization->usage_type, $authorization->localCheck(), $verification);
    }

    /**
     * Conferência para a interface: devolve SOMENTE metadados (nunca o XML assinado) e registra auditoria.
     * status: blocked | data_incomplete | xml_valid (dados ok, sem credencial apta) | signature_failed | signature_verified_locally
     */
    public function check(Aso $aso, ?int $userId = null): array
    {
        $base = ['official_validation' => 'not_performed', 'transmitted' => false];
        try {
            $signed = $this->sign($aso);
            $result = $base + [
                'status' => 'signature_verified_locally',
                'event_id' => $signed->eventId,
                'certificate' => ['uuid' => $signed->certificateUuid] + ($signed->verification->certificate ?? []),
                'authorization' => ['uuid' => $signed->authorizationUuid, 'usage_type' => $signed->usageType, 'local_check' => $signed->localCheck],
                'checks' => $signed->verification->checks,
                'trust' => $signed->verification->trust(),
            ];
        } catch (S2220SigningException $e) {
            $status = match ($e->errorCode) {
                'data_incomplete' => 'data_incomplete',
                'blocked' => 'blocked',
                'credential_unavailable' => 'xml_valid',
                default => 'signature_failed',
            };
            $result = $base + ['status' => $status, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->context];
        } catch (Throwable $e) {
            report($e);
            $result = $base + ['status' => 'signature_failed', 'code' => 'unexpected', 'message' => 'Falha inesperada na conferência da assinatura.'];
        }

        // Auditoria sem XML, CPF ou material criptográfico.
        $this->logger->log('s2220.signature_checked', $aso, newValues: array_filter([
            'status' => $result['status'], 'code' => $result['code'] ?? null, 'event_id' => $result['event_id'] ?? null,
            'certificate' => $result['certificate']['uuid'] ?? null, 'authorization' => $result['authorization']['uuid'] ?? null,
        ]), companyId: $aso->company_id, userId: $userId);

        return $result;
    }
}
