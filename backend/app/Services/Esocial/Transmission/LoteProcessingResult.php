<?php

namespace App\Services\Esocial\Transmission;

/**
 * Retorno do processamento do lote (RetornoProcessamentoLote v1_3_0), já validado nos XSDs oficiais.
 * Códigos do lote (Manual v1.16, 7.6.10): 101 aguardando; 201/202 processado; 301 erro servidor;
 * 401..405 lote incorreto; 501..505 solicitação de consulta incorreta.
 *
 * @phpstan-type EventResult array{id:string, duplicate:bool, code:?string, description:?string, receipt:?string,
 *     processedAt:?string, occurrences:list<array<string,?string>>}
 */
final readonly class LoteProcessingResult
{
    /**
     * @param list<array<string,?string>> $occurrences
     * @param array<string, array{id:string, duplicate:bool, code:?string, description:?string, receipt:?string, processedAt:?string, occurrences:list<array<string,?string>>}> $events  indexado pelo Id
     */
    public function __construct(
        public string $code,
        public string $description,
        public ?int $estimatedSeconds,
        public ?string $protocol,
        public ?string $employerNrInsc,
        public ?string $transmitterNrInsc,
        public array $occurrences,
        public array $events,
    ) {
    }

    public function isAwaiting(): bool { return $this->code === '101'; }
    public function isProcessed(): bool { return in_array($this->code, ['201', '202'], true); }
    public function isServerError(): bool { return $this->code === '301'; }
    public function isLoteRejected(): bool { return in_array($this->code, ['401', '402', '403', '404', '405'], true); }
    public function isRequestRejected(): bool { return (int) $this->code >= 501 && (int) $this->code <= 505; }

    /** Ocorrência 605 (lote não localizado / fora dos 30 dias) ou 662 (ainda não entregue ao Ambiente Nacional). */
    public function occurrenceCodes(): array
    {
        return array_values(array_map(fn ($o) => (string) $o['codigo'], $this->occurrences));
    }
}
