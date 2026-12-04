<?php

namespace App\Services\Esocial\Transmission;

use App\Models\Aso;
use App\Models\DigitalCertificate;
use App\Models\EsocialEvent;
use App\Models\TransmissionAuthorization;
use App\Services\ActivityLogger;
use App\Services\Esocial\Signature\S2220SigningException;
use App\Services\Esocial\Signature\S2220SigningService;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Prepara (assina e guarda cifrado) o S-2220 de um ASO. IDEMPOTENTE:
 *  - se já existe evento "vivo" para o ASO (dedupe_key), devolve o mesmo — nunca gera outro Id nem reassina;
 *  - duas preparações concorrentes: o índice único em dedupe_key garante um só registro; o perdedor
 *    descarta o próprio arquivo e devolve o vencedor.
 * Não transmite e não altera asos.esocial_submitted.
 *
 * Arquivos (PR 7): o XML cifrado é gravado ANTES da transação e só fica no disco se o registro que o
 * referencia for confirmado. Falha dentro da transação => descarte imediato; transação EXTERNA desfeita
 * depois => descarte pelo callback afterRollBack; qualquer sobra => varredura sae:esocial-sweep-orphans.
 */
final class S2220EventPreparer
{
    public const EVENT_TYPE = 'S-2220';

    public function __construct(
        private readonly S2220SigningService $signing,
        private readonly SignedEventStorage $storage,
        private readonly ActivityLogger $logger,
        private readonly EventContentIntegrity $integrity,
    ) {
    }

    /** @return array{event: EsocialEvent, created: bool} @throws S2220SigningException */
    public function prepare(Aso $aso, ?int $userId = null): array
    {
        $key = EsocialEvent::dedupeKeyFor(self::EVENT_TYPE, $aso->id);
        if ($existing = EsocialEvent::where('dedupe_key', $key)->first()) {
            return ['event' => $existing, 'created' => false];
        }
        $material = $this->signAndStore($aso);

        try {
            $event = DB::transaction(function () use ($aso, $key, $material, $userId) {
                $this->lockActiveAso($aso);
                if ($winner = EsocialEvent::where('dedupe_key', $key)->first()) {
                    return $winner;
                }

                return $this->persist($aso, $key, $material, $userId);
            });
        } catch (UniqueConstraintViolationException) {
            $this->storage->discard($material['file']['xml_path']);

            return ['event' => EsocialEvent::where('dedupe_key', $key)->firstOrFail(), 'created' => false];
        } catch (Throwable $e) {
            $this->storage->discard($material['file']['xml_path']);
            throw $e;
        }

        if ($event->xml_path !== $material['file']['xml_path']) {
            $this->storage->discard($material['file']['xml_path']); // outro processo preparou primeiro

            return ['event' => $event, 'created' => false];
        }
        $this->logPrepared($event, $userId);

        return ['event' => $event, 'created' => true];
    }

    /**
     * Substituição EXPLÍCITA e auditada de uma preparação ainda não enviada (PR 6), quando os dados do ASO
     * mudaram depois da preparação. O registro antigo é PRESERVADO (Id, hashes, tentativas, XML) com situação
     * "superseded"; um novo evento (novo Id) é preparado com os dados atuais.
     *
     * PR 7 — consistência: assinatura e gravação do novo XML acontecem FORA da transação; a troca de situação
     * e a criação do novo registro acontecem numa única transação. Qualquer falha => o evento antigo continua
     * exatamente como estava e o novo arquivo é descartado (inclusive se uma transação externa for desfeita).
     *
     * Recebido, em processamento, aceito, rejeitado ou desconhecido: NUNCA substituído.
     *
     * @return array{event: EsocialEvent, replaced: EsocialEvent, sections: list<string>}
     * @throws TransmissionRefusedException|S2220SigningException
     */
    public function replace(EsocialEvent $event, ?int $userId = null): array
    {
        $check = $this->integrity->check($event);
        if (! in_array($event->status, EsocialEvent::REPLACEABLE, true)) {
            throw new TransmissionRefusedException('not_replaceable', 'Somente eventos ainda não enviados podem ter a preparação substituída.');
        }
        if ($check['status'] !== EventContentIntegrity::DIVERGED) {
            throw new TransmissionRefusedException('no_divergence', $check['status'] === EventContentIntegrity::CURRENT_INCOMPLETE
                ? 'Os dados atuais do S-2220 estão incompletos: complete-os antes de substituir a preparação.'
                : 'O evento preparado corresponde aos dados atuais; não há o que substituir.');
        }
        $aso = $event->aso()->first() ?? throw new TransmissionRefusedException('aso_cancelled', 'ASO cancelado: a preparação não pode ser substituída.');
        $material = $this->signAndStore($aso);

        try {
            [$new, $old] = DB::transaction(function () use ($event, $aso, $material, $userId) {
                $this->lockActiveAso($aso);                                    // mesma ordem de travas da preparação
                $old = EsocialEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
                if (! in_array($old->status, EsocialEvent::REPLACEABLE, true)) {
                    throw new TransmissionRefusedException('not_replaceable', 'A situação do evento mudou; a preparação não foi substituída.');
                }
                $old->forceFill(['status' => EsocialEvent::SUPERSEDED, 'status_changed_at' => now(), 'dedupe_key' => null,
                    'superseded_at' => now()])->save();
                $new = $this->persist($aso, EsocialEvent::dedupeKeyFor(self::EVENT_TYPE, $aso->id), $material, $userId);
                $old->forceFill(['superseded_by_event_id' => $new->id])->save();

                return [$new, $old];
            });
        } catch (UniqueConstraintViolationException) {
            $this->storage->discard($material['file']['xml_path']);
            throw new TransmissionRefusedException('replace_conflict', 'Outra preparação ocorreu ao mesmo tempo; tente novamente.');
        } catch (Throwable $e) {
            $this->storage->discard($material['file']['xml_path']); // o evento antigo permanece intacto (rollback)
            throw $e;
        }

        $this->logPrepared($new, $userId);
        $this->logger->log('esocial_event.preparation_replaced', $old, newValues: ['event' => $old->uuid, 'event_id' => $old->event_id,
            'xml_sha256' => $old->xml_sha256, 'replaced_by' => $new->uuid, 'new_event_id' => $new->event_id, 'sections' => $check['sections']],
            companyId: $old->company_id, userId: $userId);

        return ['event' => $new, 'replaced' => $old, 'sections' => $check['sections']];
    }

    /** Assina (dados, credencial e verificação estrita) e grava o XML cifrado. Registra descarte se uma transação externa for desfeita. */
    private function signAndStore(Aso $aso): array
    {
        $signed = $this->signing->sign($aso);
        $certificate = DigitalCertificate::where('uuid', $signed->certificateUuid)->firstOrFail();
        $authorization = TransmissionAuthorization::where('uuid', $signed->authorizationUuid)->firstOrFail();
        [$employerTp, $employerNr] = $this->employer($signed->xml);
        $fingerprint = $this->integrity->fingerprint($signed->xml);
        $file = $this->storage->store($aso->company_id, $signed->xml);

        // Transação externa (se houver) desfeita depois do nosso commit: o registro some, então o arquivo também.
        if (DB::transactionLevel() > 0) {
            $path = $file['xml_path'];
            DB::afterRollBack(fn () => EsocialEvent::where('xml_path', $path)->exists() ? null : $this->storage->discard($path));
        }

        return compact('signed', 'certificate', 'authorization', 'employerTp', 'employerNr', 'fingerprint', 'file');
    }

    private function persist(Aso $aso, string $key, array $m, ?int $userId): EsocialEvent
    {
        return EsocialEvent::create([
            'company_id' => $aso->company_id,
            'managed_company_id' => $aso->managed_company_id,
            'aso_id' => $aso->id,
            'event_type' => self::EVENT_TYPE,
            'event_id' => $m['signed']->eventId,
            'dedupe_key' => $key,
            'environment' => (int) config('esocial.environment', 2),
            'indicator_retification' => 1,
            'employer_tp_insc' => $m['employerTp'],
            'employer_nr_insc' => $m['employerNr'],
            'transmitter_tp_insc' => $m['certificate']->holder_type === 'cnpj' ? 1 : 2,
            'transmitter_nr_insc' => $m['certificate']->holder_document,
            'digital_certificate_id' => $m['certificate']->id,
            'transmission_authorization_id' => $m['authorization']->id,
            'usage_type' => $m['signed']->usageType,
            'local_check' => $m['signed']->localCheck,
            ...$m['file'],
            'content_fingerprint' => $m['fingerprint'],
            'status' => EsocialEvent::PREPARED,
            'status_changed_at' => now(),
            'prepared_by' => $userId,
        ]);
    }

    /** Trava o ASO e confirma que continua ativo (um cancelamento concorrente vence). */
    private function lockActiveAso(Aso $aso): void
    {
        if (! Aso::whereKey($aso->id)->lockForUpdate()->first()) {
            throw new S2220SigningException('aso_cancelled', 'O ASO foi cancelado: o evento não foi preparado.');
        }
    }

    private function logPrepared(EsocialEvent $event, ?int $userId): void
    {
        $this->logger->log('esocial_event.prepared', $event, newValues: ['event' => $event->uuid, 'event_id' => $event->event_id,
            'xml_sha256' => $event->xml_sha256, 'certificate' => $event->certificate?->uuid, 'authorization' => $event->authorization?->uuid],
            companyId: $event->company_id, userId: $userId);
    }

    /** @return array{0:int,1:string} */
    private function employer(string $xml): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $xp = new DOMXPath($doc);
        $tp = (int) $xp->query('//*[local-name()="ideEmpregador"]/*[local-name()="tpInsc"]')->item(0)?->textContent;
        $nr = (string) $xp->query('//*[local-name()="ideEmpregador"]/*[local-name()="nrInsc"]')->item(0)?->textContent;

        return [$tp, $nr];
    }
}
