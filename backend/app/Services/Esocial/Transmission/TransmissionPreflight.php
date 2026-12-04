<?php

namespace App\Services\Esocial\Transmission;

use App\Models\Aso;
use App\Models\EsocialEvent;
use App\Services\Credentials\TransmissionCredentialResolver;
use App\Services\Esocial\EsocialPermissions;
use App\Services\Esocial\OperationContext;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use Throwable;

/**
 * Conferência ANTES de qualquer envio (PR 7). Somente leitura: não altera o evento e não acessa a rede.
 * Cada item tem código, situação e mensagem compreensível. O envio só seria possível com TODOS os itens OK
 * — e, nesta versão, o item "release" é sempre bloqueante: não há transmissão real.
 */
final class TransmissionPreflight
{
    /** Trava desta versão: liberar exige alteração de código revisada (não há chave de configuração). */
    public const REAL_TRANSMISSION_RELEASED = false;

    public function __construct(
        private readonly EsocialPermissions $permissions,
        private readonly TransmissionCredentialResolver $resolver,
        private readonly AsoS2220ReadinessService $readiness,
        private readonly SignedEventStorage $storage,
        private readonly EventSignatureVerifier $verifier,
        private readonly EventContentIntegrity $integrity,
    ) {
    }

    /** @return array{ready: bool, checks: list<array{code:string, ok:bool, label:string, message:string}>, summary: array} */
    public function evaluate(EsocialEvent $event, OperationContext $context): array
    {
        $checks = [];
        $add = function (string $code, bool $ok, string $label, string $message) use (&$checks) {
            $checks[] = compact('code', 'ok', 'label', 'message');
        };

        $add('permission', $this->permissions->allowsContext($context, $event->company_id, EsocialPermissions::TRANSMIT), 'Permissão de transmissão',
            'Somente usuários com a permissão específica de transmissão podem enviar. Nesta versão, nenhum usuário a possui.');

        $aso = Aso::withTrashed()->find($event->aso_id);
        $add('tenant', $aso !== null && $aso->company_id === $event->company_id && $aso->managed_company_id === $event->managed_company_id,
            'Conta e empresa empregadora', 'O evento, o ASO e a empresa empregadora pertencem à mesma conta.');
        $add('aso_active', $aso !== null && ! $aso->isCancelled(), 'ASO ativo', 'ASO cancelado não pode ter evento transmitido.');

        $resolution = $event->managedCompany ? $this->resolver->resolve($event->managedCompany) : ['usable' => false, 'reasons' => []];
        $sameCredential = $resolution['usable'] && $resolution['certificate']->id === $event->digital_certificate_id
            && $resolution['authorization']->id === $event->transmission_authorization_id;
        $add('credential', $sameCredential, 'Autorização e certificado', $sameCredential
            ? 'A autorização e o certificado usados na assinatura continuam ativos e válidos.'
            : ($resolution['reasons'][0]['message'] ?? 'A credencial autorizada mudou desde a preparação: substitua a preparação.'));

        $ready = $aso && ! $aso->isCancelled() && $this->readiness->evaluate($aso)['status'] === AsoS2220ReadinessService::READY;
        $add('readiness', $ready, 'Dados do S-2220', $ready ? 'Dados completos e válidos localmente.' : 'Dados do S-2220 incompletos ou bloqueados.');

        $xml = null;
        try {
            $xml = $this->storage->read($event);
            $add('storage', true, 'XML armazenado', 'XML assinado íntegro (hashes conferidos).');
        } catch (Throwable) {
            $add('storage', false, 'XML armazenado', 'O XML assinado guardado não pôde ser lido ou foi alterado.');
        }
        $signatureOk = false;
        if ($xml !== null) {
            $signatureOk = $this->verifier->verify($xml, (string) config('esocial.xsd_path').DIRECTORY_SEPARATOR.S2220XmlGenerator::XSD_FILE,
                $event->event_id, $event->certificate?->thumbprint_sha256)->valid;
        }
        $add('signature', $signatureOk, 'Assinatura digital', $signatureOk ? 'Assinatura e XSD estrito verificados localmente.' : 'Assinatura não verificada.');

        $integrity = $this->integrity->check($event);
        $add('content', $integrity['status'] === EventContentIntegrity::IN_SYNC, 'Conteúdo atualizado',
            $integrity['status'] === EventContentIntegrity::IN_SYNC ? 'O evento confere com os dados atuais do ASO.'
                : 'O evento não confere com os dados atuais do ASO (ou eles estão incompletos).');

        [$stateOk, $stateMessage] = match ($event->status) {
            EsocialEvent::PREPARED => [true, 'Evento preparado e nunca enviado.'],
            EsocialEvent::SEND_FAILED => [true, 'Falha anterior antes da recepção: o mesmo XML pode ser enviado de novo.'],
            EsocialEvent::UNKNOWN => [false, 'Resultado de envio anterior desconhecido: conciliar antes de qualquer novo envio.'],
            EsocialEvent::SENDING => [false, 'Já existe um envio em andamento.'],
            default => [false, 'O evento já foi recebido, processado, substituído ou invalidado: não é reenviado.'],
        };
        $add('state', $stateOk, 'Situação do evento', $stateMessage);

        $envOk = $event->environment === TransmissionGate::RESTRICTED;
        $add('environment', $envOk, 'Ambiente de destino', $envOk ? 'Produção restrita (tpAmb 2).' : 'Produção está bloqueada nesta versão.');

        $configOk = (bool) config('esocial.transmission.enabled') && (bool) config('esocial.transmission.restricted_enabled')
            && config('esocial.transmission.driver') === 'curl' && (string) config('esocial.transmission.ca_bundle') !== '';
        $add('configuration', $configOk, 'Comunicação habilitada', 'Transmissão, produção restrita, driver de rede e cadeia do servidor HTTPS precisam estar configurados.');

        $add('release', self::REAL_TRANSMISSION_RELEASED, 'Liberação desta versão', 'A transmissão real não está disponível nesta versão do S.A.E.');

        $certificate = $event->certificate;

        return [
            'ready' => ! in_array(false, array_column($checks, 'ok'), true),
            'checks' => $checks,
            'summary' => [
                'event_uuid' => $event->uuid,
                'event_id' => $event->event_id,
                'status' => $event->status,
                'destination' => $envOk ? 'Produção restrita (tpAmb 2)' : 'Produção (bloqueada)',
                'endpoint_host' => parse_url((string) (config('esocial.transmission.endpoints')[$event->environment] ?? ''), PHP_URL_HOST),
                'credential' => $certificate ? ['label' => $certificate->label, 'subject_cn' => $certificate->subject_cn,
                    'valid_until' => $certificate->valid_until?->toDateString(), 'usage_type' => $event->usage_type] : null,
                'attempts_count' => $event->attempts_count,
            ],
        ];
    }
}
