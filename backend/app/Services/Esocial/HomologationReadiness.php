<?php

namespace App\Services\Esocial;

use App\Models\Aso;
use App\Models\EsocialEvent;
use App\Models\EsocialHomologationDeclaration;
use App\Models\ManagedCompany;
use App\Services\Credentials\TransmissionCredentialResolver;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Signature\EventSignatureVerifier;
use App\Services\Esocial\Transmission\EventContentIntegrity;
use App\Services\Esocial\Transmission\SignedEventStorage;
use App\Services\Esocial\Transmission\TransmissionPreflight;
use Throwable;

/**
 * Diagnóstico ADMINISTRATIVO e SOMENTE LEITURA de prontidão para a homologação na produção restrita (PR 8).
 * Não acessa a rede, não altera dados, não lê nem devolve XML, senha ou chave.
 *
 * Situações de cada item:
 *  - ok: conferido localmente;
 *  - pending: falta algo que o responsável precisa providenciar;
 *  - blocked: bloqueio intencional desta versão/configuração;
 *  - declared: afirmado por um usuário, NÃO verificado no eSocial;
 *  - not_verified: o S.A.E não tem como saber (nunca é presumido a partir do cadastro local).
 */
final class HomologationReadiness
{
    public function __construct(
        private readonly TransmissionCredentialResolver $resolver,
        private readonly SignedEventStorage $storage,
        private readonly EventSignatureVerifier $verifier,
        private readonly EventContentIntegrity $integrity,
        private readonly EsocialPermissions $permissions,
    ) {
    }

    public function evaluate(ManagedCompany $company, ?Aso $aso = null): array
    {
        $items = [];
        $add = function (string $group, string $code, string $status, string $label, string $detail) use (&$items) {
            $items[] = compact('group', 'code', 'status', 'label', 'detail');
        };

        // 1) Credencial
        $resolution = $this->resolver->resolve($company);
        if ($resolution['usable']) {
            $cert = $resolution['certificate'];
            $days = (int) floor(now()->diffInDays($cert->valid_until, false));
            $add('credential', 'certificate', $cert->certificate_type === 'A1' ? 'ok' : 'pending', 'Certificado A1 ativo e autorizado',
                "{$cert->label} · válido até {$cert->valid_until->toDateString()} ({$days} dias) · autorização ".($resolution['authorization']->usage_type === 'own' ? 'de uso próprio' : 'por representação').'.');
            $add('credential', 'certificate_issuer', $cert->icp_brasil_hint ? 'not_verified' : 'pending', 'Emissor ICP-Brasil',
                $cert->icp_brasil_hint ? 'O nome do emissor indica ICP-Brasil (indício local; a cadeia do certificado do cliente não é validada pelo S.A.E).'
                    : 'O emissor não parece ICP-Brasil: o eSocial recusa certificados fora da ICP-Brasil.');
            if ($days < 30) {
                $add('credential', 'certificate_expiry', 'pending', 'Validade do certificado', 'Certificado vence em menos de 30 dias.');
            }
        } else {
            $add('credential', 'certificate', 'pending', 'Certificado A1 ativo e autorizado',
                $resolution['reasons'][0]['message'] ?? 'Sem certificado autorizado para esta empresa.');
        }

        // 2) Material de confiança
        $tls = (string) config('esocial.transmission.ca_bundle');
        $add('trust', 'tls_chain', $this->pemReadable($tls) ? 'ok' : 'pending', 'Cadeia ICP-Brasil para TLS (ESOCIAL_CA_BUNDLE)',
            $this->pemReadable($tls) ? 'Arquivo configurado e legível.' : 'Configure o PEM com a cadeia do Manual 9.10 (Raiz ICP-Brasil v2, AC RFB v3, AC SERPRO RFB SSL), obtida no site oficial do ITI.');
        $returns = (string) config('esocial.returns.trust_bundle');
        $signers = trim((string) config('esocial.returns.signer_cnpjs'));
        $add('trust', 'return_trust', $this->pemReadable($returns) && $signers !== '' ? 'ok' : 'pending', 'Confiança nos retornos assinados',
            $this->pemReadable($returns) && $signers !== '' ? 'Âncoras e CNPJ(s) do signatário configurados.'
                : 'Configure ESOCIAL_RETURN_TRUST_BUNDLE e ESOCIAL_RETURN_SIGNER_CNPJS a partir de fonte oficial. Sem isso, nenhum aceite será tratado como oficial.');

        // 3) Cadastros no eSocial — somente declarados (nunca inferidos do cadastro no S.A.E)
        $employerDecl = $this->declaration($company, EsocialHomologationDeclaration::EMPLOYER, null);
        $add('registration', 'employer', $employerDecl ? 'declared' : 'not_verified', 'Empregador (S-1000) na produção restrita',
            $employerDecl ? "Declarado por {$employerDecl->declaredBy?->name} em {$employerDecl->declared_at->format('d/m/Y H:i')} — não verificado no eSocial."
                : 'Não verificado. O cadastro da empresa no S.A.E não prova que o S-1000 foi aceito na produção restrita.');
        if ($aso) {
            $linkDecl = $this->declaration($company, EsocialHomologationDeclaration::LINK, $aso->employment_link_id);
            $add('registration', 'link', $linkDecl ? 'declared' : 'not_verified', 'Vínculo (S-2200/S-2300) na produção restrita',
                $linkDecl ? "Declarado por {$linkDecl->declaredBy?->name} em {$linkDecl->declared_at->format('d/m/Y H:i')} — não verificado no eSocial."
                    : 'Não verificado. O vínculo cadastrado no S.A.E não prova que o evento de admissão foi aceito.');
        }

        // 4) Evento
        if ($aso) {
            $this->eventItems($aso, $add);
        } else {
            $add('event', 'event', 'pending', 'Evento S-2220', 'Selecione um ASO para conferir o evento preparado.');
        }

        // 5) Comunicação TLS (ambiente de execução)
        $curl = extension_loaded('curl') && defined('CURLOPT_SSLCERT_BLOB') && defined('CURL_SSLVERSION_TLSv1_2');
        $add('tls', 'runtime', $curl ? 'ok' : 'pending', 'mTLS com certificado em memória',
            $curl ? 'libcurl '.(curl_version()['version'] ?? '?').' / '.(curl_version()['ssl_version'] ?? '?').' com P12 em memória e TLS 1.2.' : 'Extensão curl sem suporte a P12 em memória.');
        $add('tls', 'driver', config('esocial.transmission.driver') === 'curl' ? 'ok' : 'blocked', 'Transporte de rede',
            config('esocial.transmission.driver') === 'curl' ? 'Driver curl configurado.' : 'Driver simulado (padrão): nenhuma conexão é feita.');

        // 6) Permissões
        $add('permissions', 'transmit', (array) config('esocial.permissions.transmit') === [] ? 'blocked' : 'ok', 'Permissão de transmissão',
            (array) config('esocial.permissions.transmit') === [] ? 'Nenhum papel autorizado a transmitir.' : 'Papéis: '.implode(', ', (array) config('esocial.permissions.transmit')).'.');
        $add('permissions', 'query_official', (array) config('esocial.permissions.query_official') === [] ? 'blocked' : 'ok', 'Permissão de consulta oficial',
            (array) config('esocial.permissions.query_official') === [] ? 'Nenhum papel autorizado a consultar.' : 'Papéis: '.implode(', ', (array) config('esocial.permissions.query_official')).'.');

        // 7) Bloqueios
        $add('blocks', 'production', 'ok', 'Produção oficial', 'Bloqueada no código (TransmissionGate).');
        $add('blocks', 'enabled', config('esocial.transmission.enabled') ? 'ok' : 'blocked', 'Transmissão habilitada', config('esocial.transmission.enabled') ? 'ESOCIAL_TRANSMISSION_ENABLED=true.' : 'ESOCIAL_TRANSMISSION_ENABLED=false (padrão).');
        $add('blocks', 'restricted', config('esocial.transmission.restricted_enabled') ? 'ok' : 'blocked', 'Produção restrita', config('esocial.transmission.restricted_enabled') ? 'ESOCIAL_RESTRICTED_ENABLED=true.' : 'ESOCIAL_RESTRICTED_ENABLED=false (padrão).');
        $add('blocks', 'release', TransmissionPreflight::REAL_TRANSMISSION_RELEASED ? 'ok' : 'blocked', 'Liberação desta versão',
            'Transmissão real '.(TransmissionPreflight::REAL_TRANSMISSION_RELEASED ? 'liberada no código.' : 'travada no código (REAL_TRANSMISSION_RELEASED=false).'));

        $counts = array_count_values(array_column($items, 'status'));

        return [
            'ready' => ! array_intersect(array_keys($counts), ['pending', 'blocked', 'not_verified']),
            'counts' => $counts,
            'items' => $items,
            'network_accessed' => false,
            'declarations' => EsocialHomologationDeclaration::with(['declaredBy:id,name', 'employmentLink:id,uuid'])
                ->where('company_id', $company->company_id)->where('managed_company_id', $company->id)->whereNull('withdrawn_at')
                ->orderByDesc('declared_at')->limit(20)->get()->map->toPublicArray()->values(),
        ];
    }

    private function eventItems(Aso $aso, callable $add): void
    {
        $event = EsocialEvent::with('certificate')->where('aso_id', $aso->id)
            ->whereNotIn('status', [EsocialEvent::SUPERSEDED, EsocialEvent::INVALIDATED])->orderByDesc('id')->first();
        if (! $event) {
            $add('event', 'event', 'pending', 'Evento S-2220', 'Nenhum evento preparado para este ASO.');

            return;
        }
        $state = match ($event->status) {
            EsocialEvent::PREPARED, EsocialEvent::SEND_FAILED => ['ok', 'Evento '.$event->event_id.' preparado e não recebido pelo eSocial.'],
            EsocialEvent::UNKNOWN => ['blocked', 'Resultado desconhecido: conciliar antes de qualquer envio.'],
            default => ['blocked', 'Evento já enviado/processado (situação '.$event->status.'): prepare um evento de teste novo.'],
        };
        $add('event', 'event_state', $state[0], 'Situação do evento', $state[1]);
        try {
            $xml = $this->storage->read($event);
            $valid = $this->verifier->verify($xml, (string) config('esocial.xsd_path').DIRECTORY_SEPARATOR.S2220XmlGenerator::XSD_FILE,
                $event->event_id, $event->certificate?->thumbprint_sha256)->valid;
            unset($xml);
            $add('event', 'event_xml', $valid ? 'ok' : 'pending', 'XML assinado íntegro', $valid ? 'Hashes, assinatura e XSD estrito conferidos localmente.' : 'Assinatura ou XSD não conferem.');
        } catch (Throwable) {
            $add('event', 'event_xml', 'pending', 'XML assinado íntegro', 'XML guardado ilegível ou alterado.');
        }
        $check = $this->integrity->check($event);
        $add('event', 'event_content', $check['status'] === EventContentIntegrity::IN_SYNC ? 'ok' : 'pending', 'Conteúdo atualizado',
            $check['status'] === EventContentIntegrity::IN_SYNC ? 'O evento confere com os dados atuais do ASO.' : 'O evento não confere com os dados atuais (substitua a preparação).');
    }

    private function declaration(ManagedCompany $company, string $kind, ?int $linkId): ?EsocialHomologationDeclaration
    {
        return EsocialHomologationDeclaration::with('declaredBy:id,name')->where('company_id', $company->company_id)
            ->where('managed_company_id', $company->id)->where('kind', $kind)->where('environment', 2)->whereNull('withdrawn_at')
            ->when($linkId !== null, fn ($q) => $q->where('employment_link_id', $linkId))->orderByDesc('declared_at')->first();
    }

    private function pemReadable(string $path): bool
    {
        return $path !== '' && is_readable($path) && str_contains((string) file_get_contents($path), 'BEGIN CERTIFICATE');
    }
}
