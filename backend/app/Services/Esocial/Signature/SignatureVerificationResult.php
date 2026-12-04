<?php

namespace App\Services\Esocial\Signature;

/**
 * Resultado da verificação LOCAL de um evento assinado.
 * `valid` = assinatura criptograficamente íntegra + estrutura/XSD corretos.
 * NÃO significa certificado confiável na ICP-Brasil nem evento aceito pelo eSocial (ver `trust`).
 */
final readonly class SignatureVerificationResult
{
    /**
     * @param array<string, array{ok: bool, message: string}> $checks
     * @param array<string, mixed>|null $certificate metadados públicos do certificado embutido
     */
    public function __construct(
        public bool $valid,
        public array $checks,
        public ?string $eventId,
        public ?array $certificate,
    ) {
    }

    /** O que esta verificação NÃO cobre. */
    public function trust(): array
    {
        return [
            'icp_brasil_chain' => 'not_verified',      // cadeia/LCR ICP-Brasil não validada localmente
            'government_acceptance' => 'not_verified', // somente o processamento pelo eSocial confirma
        ];
    }

    public function failedChecks(): array
    {
        return array_keys(array_filter($this->checks, fn (array $c) => ! $c['ok']));
    }

    public function toArray(): array
    {
        return [
            'valid' => $this->valid,
            'event_id' => $this->eventId,
            'checks' => $this->checks,
            'certificate' => $this->certificate,
            'trust' => $this->trust(),
        ];
    }
}
