<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\ActivityLogger;
use App\Services\Esocial\OperationContext;
use Illuminate\Support\Facades\DB;

/**
 * Conciliação de eventos com resultado DESCONHECIDO (PR 6).
 *
 * Mecanismos oficiais (Manual do Desenvolvedor v1.16):
 *  1. Consulta do processamento pelo PROTOCOLO (7.6) — só se o protocolo de envio for conhecido. A consulta
 *     é por lote; NÃO localiza um evento apenas pelo Id.
 *  2. Consulta aos identificadores dos eventos do trabalhador (7.7.11) + download por Id (7.8.9) — exige CPF e
 *     período, não funciona do dia 1 ao 7, máx. 10 acessos/dia por empregador, sem paralelismo, dados até 1h
 *     antes. NÃO implementado: depende de autorização e de regras de cota.
 *  3. Nova transmissão do MESMO XML assinado (mesmo Id): o eSocial identifica evento já existente e devolve o
 *     recibo original (evtDupl, 7.6.13). É uma TRANSMISSÃO: só por decisão humana explícita, nunca automática.
 *
 * Sem protocolo (ou com o lote fora do prazo de 30 dias), o evento continua UNKNOWN, é marcado como
 * "necessita intervenção" e o reenvio segue bloqueado (S2220TransmissionService::claim). Nada é presumido:
 * nenhum recibo é inventado e nenhuma rejeição é declarada sem retorno oficial.
 */
final class EsocialReconciliationService
{
    /** Processo interno nomeado (sem autorização de consulta nesta versão: esocial.permissions.system). */
    public const PROCESS = 'cli:esocial-reconcile';

    public function __construct(
        private readonly S2220ProcessingQueryService $queries,
        private readonly ActivityLogger $logger,
    ) {
    }

    /** Plano de conciliação para a interface/relatório (somente leitura). */
    public function assess(EsocialEvent $event): array
    {
        $protocol = $this->queries->protocolOf($event);
        $expired = $event->received_at && $event->received_at->lt(now()->subDays((int) config('esocial.transmission.result_retention_days', 30)));
        $needs = $event->status === EsocialEvent::UNKNOWN
            || $event->reconciliation_status === EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION;

        $options = [];
        if ($protocol !== null && ! $expired) {
            $options[] = ['code' => 'query_by_protocol', 'available_now' => false,
                'description' => 'Consultar o resultado do lote pelo protocolo (consulta oficial ainda não autorizada).'];
        }
        $options[] = ['code' => 'worker_identifiers_download', 'available_now' => false,
            'description' => 'Consultar identificadores de eventos do trabalhador e baixar o recibo por Id (não implementado; cota de 10 acessos/dia, fora dos dias 1 a 7).'];
        $options[] = ['code' => 'manual_resend_same_xml', 'available_now' => false,
            'description' => 'Reenviar o MESMO XML assinado, por decisão explícita: o eSocial devolve o recibo original se o evento já existir.'];

        return [
            'required' => $needs,
            'status' => $event->reconciliation_status,
            'reason' => $event->reconciliation_reason ?? ($event->status === EsocialEvent::UNKNOWN ? ($protocol ? 'awaiting_query' : 'no_protocol') : null),
            'protocol_known' => $protocol !== null,
            'result_window_expired' => (bool) $expired,
            'automatic_resend' => false,
            'options' => $needs ? $options : [],
        ];
    }

    /**
     * Rotina (comando) para eventos UNKNOWN: com protocolo, tenta a consulta pelo fluxo configurado — que o gate
     * bloqueia nesta versão; sem protocolo, marca "necessita intervenção". Nunca reenvia. Retorna contagens.
     */
    public function run(): array
    {
        $counts = ['queried' => 0, 'needs_intervention' => 0, 'blocked' => 0, 'denied' => 0];
        $context = OperationContext::system(self::PROCESS);
        EsocialEvent::where('status', EsocialEvent::UNKNOWN)->orderBy('id')->each(function (EsocialEvent $event) use (&$counts, $context) {
            if ($this->queries->protocolOf($event) !== null) {
                try {
                    $query = $this->queries->query($event, $context);
                    $query->outcome === 'blocked' ? $counts['blocked']++ : $counts['queried']++;
                } catch (TransmissionRefusedException $e) {
                    $counts['denied']++; // o comando NÃO contorna a política de permissões
                }

                return;
            }
            DB::transaction(function () use ($event, &$counts) {
                $locked = EsocialEvent::whereKey($event->id)->lockForUpdate()->first();
                if ($locked?->status !== EsocialEvent::UNKNOWN || $locked->reconciliation_status === EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION) {
                    return;
                }
                $locked->forceFill(['reconciliation_status' => EsocialEvent::RECONCILIATION_NEEDS_INTERVENTION,
                    'reconciliation_reason' => 'no_protocol'])->save();
                $counts['needs_intervention']++;
                $this->logger->log('esocial_event.reconciliation_required', $locked, newValues: ['event' => $locked->uuid, 'reason' => 'no_protocol'],
                    companyId: $locked->company_id);
            });
        });

        return $counts;
    }
}
