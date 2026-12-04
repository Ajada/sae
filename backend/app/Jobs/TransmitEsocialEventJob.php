<?php

namespace App\Jobs;

use App\Models\EsocialEvent;
use App\Services\Esocial\OperationContext;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Envio de um evento pela fila (preparação para o PR de transmissão real). Nesta entrega NÃO é despachado
 * por nenhuma tela; o fluxo continua bloqueado pelo TransmissionGate.
 *
 * - ShouldBeUnique por evento: no máximo um job por evento na fila;
 * - tries=1: sem reenvio automático (um timeout pode significar recepção); falhas recuperáveis ficam como
 *   SEND_FAILED e a decisão de tentar de novo é explícita.
 */
class TransmitEsocialEventJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $uniqueFor = 900;

    public const PROCESS = 'queue:transmit';

    /** Sem usuário, o job roda como processo interno nomeado (sem autorização nesta versão). */
    public function __construct(public readonly int $eventId, public readonly ?int $userId = null)
    {
    }

    public function uniqueId(): string
    {
        return 'esocial-event-'.$this->eventId;
    }

    public function handle(S2220TransmissionService $service): void
    {
        $event = EsocialEvent::find($this->eventId);
        if (! $event) {
            return;
        }
        try {
            $service->transmit($event, $this->userId ? OperationContext::user($this->userId) : OperationContext::system(self::PROCESS));
        } catch (TransmissionRefusedException) {
            // sem permissão, ASO cancelado, conteúdo desatualizado ou situação que não permite envio: nada a fazer
        }
    }
}
