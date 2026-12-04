<?php

namespace App\Services\Esocial;

use App\Models\Aso;
use App\Models\EsocialEvent;
use App\Models\EsocialHomologationDeclaration;
use App\Models\ManagedCompany;
use App\Services\Credentials\TransmissionCredentialResolver;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use App\Services\Esocial\Support\Documents;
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
    /** Comunicado oficial do eSocial (gov.br, publicado em 11/12/2025, atualizado em 08/06/2026). */
    public const SECTIGO_ROOT = 'Sectigo Public Server Authentication Root R4';
    public const SECTIGO_CA = 'Sectigo Public Server Authentication CA OV R36';

    public const SOURCES = [
        ['title' => 'Atualização de certificado do eSocial para um novo padrão de segurança (comunicado)',
            'url' => 'https://www.gov.br/esocial/pt-br/noticias/atualizacao-de-certificado-do-esocial-para-um-novo-padrao-de-seguranca',
            'dates' => 'Publicado em 11/12/2025; atualizado em 08/06/2026; consultado em 04/12/2026'],
        ['title' => 'Manual de Orientação do Desenvolvedor v1.16 (seções 6.7, 6.8, 8.6, 9.10)',
            'url' => 'https://www.gov.br/esocial/pt-br/documentacao-tecnica/documentacao-tecnica', 'dates' => 'Versão de ago/2026; baixado em 04/12/2026'],
        ['title' => 'Orientações sobre assinatura digital e procuração eletrônica',
            'url' => 'https://www.gov.br/esocial/pt-br/acesso-ao-sistema/orientacoes-assinatura-digital-e-procuracao-eletronica',
            'dates' => 'Publicado em 16/10/2017; atualizado em 25/06/2020; consultado em 04/12/2026'],
        ['title' => 'Ambiente de Produção Restrita', 'url' => 'https://www.gov.br/esocial/pt-br/acesso-ao-sistema/ambiente-de-producao-restrita',
            'dates' => 'Sem data na página; consultado em 04/12/2026'],
    ];

    public function __construct(
        private readonly TransmissionCredentialResolver $resolver,
        private readonly SignedEventStorage $storage,
        private readonly EventSignatureVerifier $verifier,
        private readonly EventContentIntegrity $integrity,
        private readonly EsocialPermissions $permissions,
        private readonly AsoS2220ReadinessService $asoReadiness,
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
            $add('credential', 'certificate', $cert->certificate_type === 'A1' ? 'ok' : 'pending', 'Certificado A1 do transmissor (mTLS e assinatura do evento)',
                "{$cert->label} · válido até {$cert->valid_until->toDateString()} ({$days} dias) · autorização ".($resolution['authorization']->usage_type === 'own' ? 'de uso próprio' : 'por representação').'.');
            $add('credential', 'certificate_issuer', $cert->icp_brasil_hint ? 'not_verified' : 'pending', 'Emissor ICP-Brasil',
                $cert->icp_brasil_hint ? 'O nome do emissor indica ICP-Brasil (indício local; a cadeia do certificado do cliente não é validada pelo S.A.E).'
                    : 'O emissor não parece ICP-Brasil: o eSocial recusa certificados fora da ICP-Brasil.');
            if ($resolution['authorization']->usage_type !== 'own') {
                $add('credential', 'power_of_attorney', 'not_verified', 'Procuração eletrônica (representação)',
                    'O transmissor age em nome do empregador: a procuração eletrônica no e-CAC não é verificada pelo S.A.E (o eSocial rejeita o evento sem ela).');
            }
            if ($days < 30) {
                $add('credential', 'certificate_expiry', 'pending', 'Validade do certificado', 'Certificado vence em menos de 30 dias.');
            }
        } else {
            $add('credential', 'certificate', 'pending', 'Certificado A1 do transmissor (mTLS e assinatura do evento)',
                $resolution['reasons'][0]['message'] ?? 'Sem certificado autorizado para esta empresa.');
        }

        // 2) PR 9A — TRÊS materiais distintos, nunca presumidos equivalentes:
        //    a) certificado A1 do transmissor (mTLS + assinatura do evento): grupo "credential", acima;
        //    b) cadeia do SERVIDOR HTTPS do eSocial (ESOCIAL_CA_BUNDLE);
        //    c) âncoras e identidade do SIGNATÁRIO XML dos retornos (ESOCIAL_RETURN_TRUST_BUNDLE / _SIGNER_CNPJS).
        $tls = (string) config('esocial.transmission.ca_bundle');
        $tlsNames = $this->subjects($tls);
        $hasSectigoRoot = in_array(self::SECTIGO_ROOT, $tlsNames, true);
        $hasSectigoCa = in_array(self::SECTIGO_CA, $tlsNames, true);
        $add('tls_server', 'tls_chain', $hasSectigoRoot ? 'ok' : 'pending', 'Cadeia do servidor HTTPS do eSocial (ESOCIAL_CA_BUNDLE)', match (true) {
            $tlsNames === [] => 'Não configurada. Conforme comunicado oficial do eSocial (publicado em 11/12/2025, atualizado em 08/06/2026), os serviços usam certificados Sectigo desde 12/01/2026 na produção restrita: "'.self::SECTIGO_ROOT.'" e "'.self::SECTIGO_CA.'". Obtenha-os em fonte oficial.',
            ! $hasSectigoRoot => 'O arquivo não contém a raiz "'.self::SECTIGO_ROOT.'". A cadeia ICP-Brasil/SERPRO SSL do Manual v1.16 (seção 9.10) não corresponde ao comunicado de 11/12/2025 sobre HTTPS.',
            default => 'Raiz Sectigo presente'.($hasSectigoCa ? ' e AC intermediária "'.self::SECTIGO_CA.'" presente.' : '; AC intermediária "'.self::SECTIGO_CA.'" ausente (normalmente enviada pelo servidor).').' Validação de cadeia e de nome do servidor permanecem obrigatórias.',
        });

        $returns = (string) config('esocial.returns.trust_bundle');
        $signers = trim((string) config('esocial.returns.signer_cnpjs'));
        $add('return_signer', 'return_trust_bundle', $this->subjects($returns) !== [] ? 'ok' : 'pending', 'Âncoras do signatário dos retornos (ESOCIAL_RETURN_TRUST_BUNDLE)',
            $this->subjects($returns) !== [] ? 'Arquivo configurado com '.count($this->subjects($returns)).' certificado(s).'
                : 'Não configurado. Sem âncoras, nenhum aceite vindo da rede é tratado como oficial.');
        $add('return_signer', 'return_signer_identity', $signers === '' ? 'pending' : 'declared', 'Identidade (CNPJ) do signatário dos retornos', $signers === ''
            ? 'Pendente: nenhuma fonte oficial consultada identifica o titular do certificado que assina os retornos (Manual v1.16 seções 8.6/9.10; comunicado de 11/12/2025; páginas "Orientações sobre assinatura digital" e "Produção Restrita"). Confirmar com o eSocial antes de configurar.'
            : 'Configurado pelo responsável ('.$signers.'); a origem oficial dessa informação deve estar registrada.');
        if ($tls !== '' && $returns !== '' && is_readable($tls) && is_readable($returns)
            && (realpath($tls) === realpath($returns) || hash_file('sha256', $tls) === hash_file('sha256', $returns))) {
            $add('return_signer', 'chains_not_equivalent', 'pending', 'Cadeias distintas',
                'ESOCIAL_CA_BUNDLE (servidor HTTPS) e ESOCIAL_RETURN_TRUST_BUNDLE (signatário XML) apontam para o mesmo conteúdo. Não presuma que as cadeias são equivalentes: confirme cada uma em fonte oficial.');
        }
        $add('return_signer', 'return_revocation', 'not_verified', 'Revogação do certificado signatário (LCR/OCSP)',
            'Não verificada: exige obter LCR/OCSP pela rede (não autorizado) e uma ferramenta capaz de processar LCR (o OpenSSL do PHP não processa). Só integridade, cadeia, validade, tipo e CNPJ são conferidos localmente.');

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

        // 4) PR 9A — dados do teste: empresa, ASO e evento
        $cnpj = preg_replace('/\D/', '', (string) $company->cnpj);
        $add('operation', 'employer_cnpj', Documents::isValidCnpj($cnpj) ? 'ok' : 'pending', 'Empresa gerenciada e CNPJ',
            Documents::isValidCnpj($cnpj) ? 'CNPJ válido (dígitos verificadores). Existência na produção restrita: ver S-1000.' : 'CNPJ inválido ou ausente no cadastro da empresa.');
        if ($aso) {
            $ready = $this->asoReadiness->evaluate($aso)['status'] === AsoS2220ReadinessService::READY;
            $add('operation', 'aso_data', $ready ? 'ok' : 'pending', 'ASO de teste e dados do S-2220',
                $ready ? 'Dados completos e válidos localmente (leiaute e XSD).' : 'Dados do S-2220 incompletos ou bloqueados.');
        }

        // 4.1) Evento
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
            'sources' => self::SOURCES,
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
        $root = substr(preg_replace('/\D/', '', (string) $aso->managedCompany?->cnpj), 0, 8);
        $add('event', 'event_employer', $event->employer_nr_insc === $root ? 'ok' : 'pending', 'Empregador do evento',
            $event->employer_nr_insc === $root ? 'ideEmpregador do evento corresponde ao CNPJ da empresa.' : 'ideEmpregador do evento não corresponde ao CNPJ atual da empresa.');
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

    /** CNs dos certificados de um PEM (somente leitura; certificados públicos). @return list<string> */
    private function subjects(string $path): array
    {
        if ($path === '' || ! is_readable($path)) {
            return [];
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', (string) file_get_contents($path), $m);

        return array_values(array_filter(array_map(fn ($pem) => (string) (openssl_x509_parse($pem)['subject']['CN'] ?? ''), $m[0])));
    }
}
