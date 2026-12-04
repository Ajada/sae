<?php

namespace App\Services;

use App\Models\Aso;
use App\Models\EsocialEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cancelamento LÓGICO de ASO (PR 7). Nunca exclui fisicamente nem em cascata; XML cifrado, Ids e histórico
 * dos eventos são preservados.
 *
 * Regras:
 *  1. sem evento (ou só eventos rejeitados/substituídos/invalidados): cancelamento permitido;
 *  2. evento preparado ou com falha antes da recepção (nunca recebido): a preparação é INVALIDADA na mesma
 *     transação (não pode mais ser transmitida) e o ASO é cancelado;
 *  3. evento em envio, recebido, em processamento, ACEITO ou com resultado DESCONHECIDO: bloqueado — o evento
 *     pode existir no eSocial; a exclusão oficial (S-3000) é fluxo próprio, fora desta entrega;
 *  4. ASO declarado como lançado no portal: exige reconhecimento explícito de que a declaração local NÃO prova
 *     que o evento oficial não existe; o reconhecimento fica registrado;
 *  5. idempotente: cancelar de novo devolve o mesmo resultado sem alterar nada.
 * Concorrência: trava o ASO e depois os eventos (mesma ordem da preparação); o envio relê o ASO sob trava.
 */
final class AsoCancellationService
{
    public const REASON_MIN = 10;

    public function __construct(private readonly ActivityLogger $logger)
    {
    }

    /** Avaliação para a interface (somente leitura). */
    public function assess(Aso $aso, ?Collection $events = null): array
    {
        if ($aso->isCancelled()) {
            return ['allowed' => false, 'code' => 'already_cancelled', 'message' => 'ASO já cancelado.', 'requires_portal_acknowledgement' => false];
        }
        $events ??= EsocialEvent::where('aso_id', $aso->id)->get(['id', 'uuid', 'event_id', 'status']);
        $blocking = $events->first(fn ($e) => in_array($e->status, EsocialEvent::BLOCKS_ASO_CANCELLATION, true));
        if ($blocking) {
            [$code, $message] = match ($blocking->status) {
                EsocialEvent::ACCEPTED => ['event_accepted', 'O evento S-2220 deste ASO foi aceito pelo eSocial. O cancelamento só no S.A.E não é permitido; a exclusão oficial exige fluxo próprio (futuro).'],
                EsocialEvent::UNKNOWN => ['event_unknown', 'O resultado do envio do evento é desconhecido: concilie antes de cancelar.'],
                EsocialEvent::SENDING => ['event_sending', 'Há um envio em andamento para este ASO.'],
                default => ['event_received', 'O lote com o evento deste ASO foi recebido pelo eSocial: aguarde o resultado; o cancelamento simples não é permitido.'],
            };

            return ['allowed' => false, 'code' => $code, 'message' => $message, 'requires_portal_acknowledgement' => false];
        }
        $toInvalidate = $events->filter(fn ($e) => in_array($e->status, EsocialEvent::REPLACEABLE, true))->count();

        return [
            'allowed' => true,
            'code' => $aso->esocial_submitted ? 'portal_declaration' : ($toInvalidate > 0 ? 'invalidates_preparation' : 'simple'),
            'message' => $aso->esocial_submitted
                ? 'Este ASO foi declarado como lançado no portal do eSocial. Cancelar aqui NÃO exclui nem comprova a inexistência do evento oficial.'
                : ($toInvalidate > 0 ? 'A preparação do evento (nunca enviada) será invalidada e preservada no histórico.' : 'Cancelamento lógico: o registro é preservado no histórico.'),
            'requires_portal_acknowledgement' => (bool) $aso->esocial_submitted,
        ];
    }

    /**
     * @return array{aso: Aso, already: bool, invalidated: list<string>}
     * @throws AsoCancellationRefused
     */
    public function cancel(Aso $aso, int $userId, string $reason, bool $acknowledgePortal = false): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::REASON_MIN) {
            throw new AsoCancellationRefused('reason_required', 'Informe a justificativa do cancelamento (mínimo de '.self::REASON_MIN.' caracteres).');
        }

        $result = DB::transaction(function () use ($aso, $userId, $reason, $acknowledgePortal) {
            $locked = Aso::withTrashed()->whereKey($aso->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                return ['aso' => $locked, 'already' => true, 'invalidated' => []];
            }
            $events = EsocialEvent::where('aso_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $assessment = $this->assess($locked, $events);
            if (! $assessment['allowed']) {
                throw new AsoCancellationRefused($assessment['code'], $assessment['message']);
            }
            if ($assessment['requires_portal_acknowledgement'] && ! $acknowledgePortal) {
                throw new AsoCancellationRefused('portal_acknowledgement_required',
                    'Confirme que entende que o cancelamento no S.A.E não exclui nem comprova a inexistência do evento lançado no portal.');
            }

            $eventsSnapshot = [];
            $invalidated = [];
            foreach ($events as $event) {
                $before = $event->status;
                if (in_array($before, EsocialEvent::REPLACEABLE, true)) {
                    $event->forceFill(['status' => EsocialEvent::INVALIDATED, 'status_changed_at' => now(), 'invalidated_at' => now(),
                        'invalidation_reason' => 'aso_cancelled', 'dedupe_key' => null, 'next_query_at' => null])->save();
                    $invalidated[] = $event->uuid;
                }
                $eventsSnapshot[] = ['uuid' => $event->uuid, 'event_id' => $event->event_id, 'status_before' => $before, 'status_after' => $event->status];
            }

            $locked->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancellation_reason' => mb_substr($reason, 0, 500),
                'cancellation_snapshot' => [
                    'previous' => ['exam_type' => $locked->exam_type, 'performed_at' => $locked->getRawOriginal('performed_at'),
                        'next_due_at' => $locked->getRawOriginal('next_due_at'), 'esocial_submitted' => (bool) $locked->esocial_submitted,
                        'esocial_submitted_at' => $locked->getRawOriginal('esocial_submitted_at'), 'receipt_number' => $locked->receipt_number],
                    'events' => $eventsSnapshot,
                    'portal_declaration_acknowledged' => $assessment['requires_portal_acknowledgement'] ? true : null,
                    'rule' => $assessment['code'],
                ],
            ])->save();

            return ['aso' => $locked, 'already' => false, 'invalidated' => $invalidated, 'events' => $eventsSnapshot, 'rule' => $assessment['code']];
        });

        if (! $result['already']) {
            // Auditoria sem a justificativa (texto livre pode conter dado clínico) e sem dados pessoais.
            $this->logger->log('aso.cancelled', $result['aso'], newValues: ['aso' => $result['aso']->uuid, 'rule' => $result['rule'],
                'invalidated_events' => $result['invalidated'], 'events' => array_column($result['events'], 'uuid')],
                companyId: $result['aso']->company_id, userId: $userId);
        }

        return ['aso' => $result['aso'], 'already' => $result['already'], 'invalidated' => $result['invalidated']];
    }
}
