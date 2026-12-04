<?php

namespace App\Services\Esocial\Transmission;

/** Retorno estruturado do envio do lote (RetornoEnvioLoteEventos v1_1_0). Sem dados pessoais. */
final readonly class EnvioLoteResponse
{
    /** @param list<array{codigo: string, descricao: string, tipo: string, localizacao: ?string}> $occurrences */
    public function __construct(
        public string $code,
        public string $description,
        public ?string $protocol,
        public ?string $receivedAt,
        public array $occurrences,
    ) {
    }

    /** 201 recebido; 202 recebido com advertências; 203 já recebido e ainda na fila. */
    public function isReceived(): bool
    {
        return in_array($this->code, ['201', '202', '203'], true);
    }

    /** 301 erro do servidor eSocial: lote não recebido, pode tentar de novo com o MESMO XML. */
    public function isServerError(): bool
    {
        return $this->code === '301';
    }

    /** 401..407: lote incorreto/rejeitado (não processado). */
    public function isRejected(): bool
    {
        return in_array($this->code, ['401', '402', '403', '404', '405', '406', '407'], true);
    }
}
