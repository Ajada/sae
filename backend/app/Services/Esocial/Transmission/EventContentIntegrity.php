<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\Esocial\S2220\AsoS2220InputBuilder;
use App\Services\Esocial\S2220\AsoS2220ReadinessService;
use App\Services\Esocial\S2220\S2220XmlGenerator;
use DOMDocument;
use DOMXPath;
use Throwable;

/**
 * Integridade entre o evento PREPARADO e os dados ATUAIS do ASO (PR 6).
 *
 * Na preparação guardamos uma impressão por seção do conteúdo assinado (HMAC-SHA256 com chave PRÓPRIA e
 * versionada — FingerprintKeyring, PR 7; não usa a APP_KEY. Não permite reconstruir CPF/CRM por força bruta
 * e não contém dados legíveis). Para comparar, o
 * S-2220 é gerado de novo com os dados atuais (mesmo gerador e XSD) e as impressões são confrontadas seção a
 * seção. O Id do evento e verProc (versão do aplicativo) não entram na comparação.
 */
final class EventContentIntegrity
{
    public const IN_SYNC = 'in_sync';
    public const DIVERGED = 'diverged';
    public const CURRENT_INCOMPLETE = 'current_incomplete';
    public const UNVERIFIABLE = 'unverifiable';
    public const NOT_APPLICABLE = 'not_applicable';

    /** Seção => caminhos relativos a evtMonit. */
    private const SECTIONS = [
        'event' => ['ideEvento/*[local-name()!="verProc"]'],
        'employer' => ['ideEmpregador'],
        'employment' => ['ideVinculo'],
        'exam' => ['exMedOcup/tpExameOcup', 'exMedOcup/aso/dtAso', 'exMedOcup/aso/resAso'],
        'procedures' => ['exMedOcup/aso/exame'],
        'physician' => ['exMedOcup/aso/medico'],
        'monitoring' => ['exMedOcup/respMonit'],
    ];

    public const SECTION_LABELS = [
        'event' => 'Identificação do evento (ambiente/retificação)',
        'employer' => 'Empresa (empregador)',
        'employment' => 'Vínculo / trabalhador',
        'exam' => 'Tipo, data e resultado do ASO',
        'procedures' => 'Exames / procedimentos',
        'physician' => 'Médico emitente',
        'monitoring' => 'Médico responsável pelo PCMSO',
    ];

    public function __construct(
        private readonly AsoS2220ReadinessService $readiness,
        private readonly AsoS2220InputBuilder $builder,
        private readonly S2220XmlGenerator $generator,
        private readonly SignedEventStorage $storage,
        private readonly FingerprintKeyring $keyring,
        private readonly \App\Services\ActivityLogger $logger,
    ) {
    }

    /**
     * Impressão versionada: {"v": versão da chave, "sections": {seção: HMAC}}.
     * @return array{v:string, sections:array<string,string>}
     */
    public function fingerprint(string $eventXml, ?string $version = null): array
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($eventXml, LIBXML_NONET)) {
            throw new \RuntimeException('XML do evento inválido.');
        }
        $xp = new DOMXPath($doc);
        $evt = $xp->query('//*[local-name()="evtMonit"]')->item(0);
        if (! $evt) {
            throw new \RuntimeException('XML sem evtMonit.');
        }
        $version ??= $this->keyring->currentVersion();
        $key = $this->keyring->key($version) ?? throw new \RuntimeException('Versão de chave de impressão indisponível.');
        $out = [];
        foreach (self::SECTIONS as $section => $paths) {
            $canonical = '';
            foreach ($paths as $path) {
                $steps = array_map(fn ($s) => str_contains($s, '[') ? $s : '*[local-name()="'.$s.'"]', explode('/', $path));
                foreach ($xp->query(implode('/', $steps), $evt) as $node) {
                    $canonical .= $node->C14N()."\n";
                }
            }
            $out[$section] = hash_hmac('sha256', $section."\n".$canonical, $key);
        }

        return ['v' => $version, 'sections' => $out];
    }

    /**
     * Impressão preparada utilizável com o chaveiro atual. Formato legado (PR 6, chave derivada da APP_KEY) ou
     * versão retirada: recalcula a partir do XML assinado guardado (conferido por hash) e regrava. O conteúdo
     * de referência é sempre o XML assinado, portanto a troca de chave não cria divergência.
     *
     * @return array{v:string, sections:array<string,string>}
     */
    public function preparedFingerprint(EsocialEvent $event): array
    {
        $stored = $event->content_fingerprint;
        if (is_array($stored) && isset($stored['v'], $stored['sections']) && $this->keyring->key((string) $stored['v']) !== null) {
            return $stored;
        }
        $fresh = $this->fingerprint($this->storage->read($event));
        $event->forceFill(['content_fingerprint' => $fresh])->saveQuietly();
        $this->logger->log('esocial_event.fingerprint_rehashed', $event, newValues: ['event' => $event->uuid,
            'from' => is_array($stored) && isset($stored['v']) ? (string) $stored['v'] : 'legacy', 'to' => $fresh['v']], companyId: $event->company_id);

        return $fresh;
    }

    /** Migração segura para a chave atual (comando). Retorna true se regravou. */
    public function rehash(EsocialEvent $event): bool
    {
        $stored = $event->content_fingerprint;
        if (is_array($stored) && ($stored['v'] ?? null) === $this->keyring->currentVersion()) {
            return false;
        }
        $fresh = $this->fingerprint($this->storage->read($event));
        $event->forceFill(['content_fingerprint' => $fresh])->saveQuietly();
        $this->logger->log('esocial_event.fingerprint_rehashed', $event, newValues: ['event' => $event->uuid,
            'from' => is_array($stored) && isset($stored['v']) ? (string) $stored['v'] : 'legacy', 'to' => $fresh['v']], companyId: $event->company_id);

        return true;
    }

    /**
     * @return array{status:string, sections:list<string>, labels:list<string>, readiness:?string}
     */
    public function check(EsocialEvent $event): array
    {
        $result = fn (string $status, array $sections = [], ?string $readiness = null) => ['status' => $status,
            'sections' => $sections, 'labels' => array_map(fn ($s) => self::SECTION_LABELS[$s] ?? $s, $sections), 'readiness' => $readiness];

        if (in_array($event->status, [EsocialEvent::SUPERSEDED, EsocialEvent::INVALIDATED], true)) {
            return $result(self::NOT_APPLICABLE);
        }
        $aso = $event->aso()->first();
        if (! $aso) {
            return $result(self::UNVERIFIABLE);
        }

        try {
            $preparedFp = $this->preparedFingerprint($event);
            $prepared = $preparedFp['sections'];

            $readiness = $this->readiness->evaluate($aso);
            if ($readiness['status'] !== AsoS2220ReadinessService::READY) {
                return $result(self::CURRENT_INCOMPLETE, [], $readiness['status']);
            }
            // Mesma versão de chave da impressão preparada.
            $current = $this->fingerprint($this->generator->generate($this->builder->build($aso)->input)->xml, $preparedFp['v'])['sections'];
        } catch (Throwable) {
            return $result(self::UNVERIFIABLE);
        }

        $diff = array_values(array_keys(array_filter(self::SECTIONS, fn ($v, $k) => ($prepared[$k] ?? null) !== ($current[$k] ?? null), ARRAY_FILTER_USE_BOTH)));

        return $diff === [] ? $result(self::IN_SYNC, [], AsoS2220ReadinessService::READY) : $result(self::DIVERGED, $diff, AsoS2220ReadinessService::READY);
    }

    /** Envio só com conteúdo idêntico ao atual. */
    public function isSendable(EsocialEvent $event): bool
    {
        return $this->check($event)['status'] === self::IN_SYNC;
    }
}
