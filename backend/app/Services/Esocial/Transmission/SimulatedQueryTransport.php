<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\Esocial\Xml\XsdValidator;

/**
 * Consulta SIMULADA do processamento do lote: nada sai da máquina. Lê o protocolo do envelope de consulta
 * (validado no XSD ConsultaLoteEventos) e devolve respostas SOAP no formato do RetornoProcessamentoLote
 * v1_3_0 + RetornoEvento v1_3_0, conforme o cenário. Textos com "[SIMULADO]" e recibos com prefixo
 * "SIMULADO" — nunca confundíveis com retorno oficial.
 */
final class SimulatedQueryTransport implements EsocialTransport
{
    public const SCENARIOS = [
        'processing' => 'Lote recebido, ainda em processamento (101)',
        'accepted' => 'Evento aceito com recibo (201)',
        'accepted_duplicate' => 'Evento já recebido antes: recibo original (evtDupl)',
        'event_rejected' => 'Evento rejeitado com ocorrência (401)',
        'lote_rejected' => 'Lote rejeitado (402)',
        'invalid_protocol' => 'Protocolo inválido (501)',
        'lote_not_found' => 'Lote não localizado / fora do prazo (605)',
        'server_error' => 'Erro do servidor eSocial (301)',
        'unavailable' => 'Serviço indisponível (falha de conexão)',
        'timeout' => 'Tempo esgotado na consulta',
        'malformed' => 'Resposta malformada',
        'xsd_mismatch' => 'Resposta fora do XSD oficial',
    ];

    public ?TransportRequest $lastRequest = null;
    public int $calls = 0;

    public function __construct(
        private readonly XsdValidator $xsd,
        private readonly string $scenario,
        private readonly EsocialEvent $event,
    ) {
        if (! isset(self::SCENARIOS[$scenario])) {
            throw new \InvalidArgumentException('Cenário de consulta simulada desconhecido.');
        }
    }

    public function name(): string { return 'simulated'; }

    public function isExternal(): bool { return false; }

    public function send(TransportRequest $request): TransportResponse
    {
        $this->calls++;
        $this->lastRequest = $request;
        match ($this->scenario) {
            'unavailable' => throw new TransportException(TransportException::CONNECTION_FAILED, 'Serviço indisponível (simulado).', 'simulated_unavailable'),
            'timeout' => throw new TransportException(TransportException::TIMEOUT_UNKNOWN, 'Tempo esgotado (simulado).', 'simulated_timeout'),
            default => null,
        };
        if ($this->scenario === 'malformed') {
            return new TransportResponse(200, '<html><body>502 Bad Gateway</body></html>', 4);
        }

        $protocol = (new ProcessingQueryEnvelope($this->xsd))->protocolFrom($request->envelope);
        $e = $this->event;
        $id = $e->event_id;
        $now = now()->format('Y-m-d\TH:i:s');
        $receipt = 'SIMULADO.1.'.str_pad((string) random_int(1, PHP_INT_MAX), 19, '0', STR_PAD_LEFT);

        return match ($this->scenario) {
            'processing' => $this->lote('101', 'Lote Aguardando Processamento. [SIMULADO]', $protocol, estimated: 60),
            'accepted' => $this->lote('201', 'Lote Processado com Sucesso. [SIMULADO]', $protocol,
                events: $this->evento($id, '201', 'Sucesso. [SIMULADO]', $now, $protocol, $receipt)),
            'accepted_duplicate' => $this->lote('201', 'Lote Processado com Sucesso. [SIMULADO]', $protocol,
                events: $this->evento($id, '201', 'Sucesso. [SIMULADO]', $now, $protocol, $receipt, duplicate: true)),
            'event_rejected' => $this->lote('201', 'Lote Processado com Sucesso. [SIMULADO]', $protocol,
                events: $this->evento($id, '401', 'Erro no conteúdo do evento. [SIMULADO]', $now, $protocol, null,
                    [[1, 9999, 'Ocorrência fictícia de validação do evento. [SIMULADO]', '/eSocial/evtMonit/exMedOcup']])),
            'lote_rejected' => $this->lote('402', 'Lote Incorreto - Schema Inválido. [SIMULADO]', $protocol,
                occurrences: [[613, 'Erro na estrutura do lote. [SIMULADO]', 1]]),
            'invalid_protocol' => $this->lote('501', 'Solicitação de Consulta Incorreta - Erro Preenchimento. [SIMULADO]', null,
                occurrences: [[606, 'Foi identificado um erro na estrutura da solicitação. [SIMULADO]', 1]], withIds: false),
            'lote_not_found' => $this->lote('501', 'Solicitação de Consulta Incorreta - Erro Preenchimento. [SIMULADO]', null,
                occurrences: [[605, 'O lote não foi localizado ou já não está mais disponível no sistema. [SIMULADO]', 1]], withIds: false),
            'server_error' => $this->lote('301', 'Erro Servidor eSocial. [SIMULADO]', null, withIds: false, http: 500),
            'xsd_mismatch' => $this->soap('<eSocial xmlns="'.config('esocial.communication.processing_namespace').'"><retornoProcessamentoLoteEventos>'
                .'<dadosRecepcaoLote><protocoloEnvio>'.$protocol.'</protocoloEnvio></dadosRecepcaoLote></retornoProcessamentoLoteEventos></eSocial>', 200),
        };
    }

    /** @param list<array{0:int,1:string,2:int}> $occurrences */
    private function lote(string $code, string $description, ?string $protocol, string $events = '', array $occurrences = [],
        ?int $estimated = null, bool $withIds = true, int $http = 200): TransportResponse
    {
        $e = $this->event;
        $occ = '';
        foreach ($occurrences as [$c, $d, $t]) {
            $occ .= '<ocorrencia><codigo>'.$c.'</codigo><descricao>'.htmlspecialchars($d, ENT_XML1).'</descricao><tipo>'.$t.'</tipo></ocorrencia>';
        }
        $xml = '<eSocial xmlns="'.config('esocial.communication.processing_namespace').'"><retornoProcessamentoLoteEventos>'
            .($withIds ? '<ideEmpregador><tpInsc>'.$e->employer_tp_insc.'</tpInsc><nrInsc>'.$e->employer_nr_insc.'</nrInsc></ideEmpregador>'
                .'<ideTransmissor><tpInsc>'.$e->transmitter_tp_insc.'</tpInsc><nrInsc>'.$e->transmitter_nr_insc.'</nrInsc></ideTransmissor>' : '')
            .'<status><cdResposta>'.$code.'</cdResposta><descResposta>'.htmlspecialchars($description, ENT_XML1).'</descResposta>'
            .($estimated !== null ? '<tempoEstimadoConclusao>'.$estimated.'</tempoEstimadoConclusao>' : '')
            .($occ !== '' ? '<ocorrencias>'.$occ.'</ocorrencias>' : '').'</status>'
            .($protocol !== null ? '<dadosRecepcaoLote><dhRecepcao>'.now()->subMinute()->format('Y-m-d\TH:i:s').'</dhRecepcao>'
                .'<versaoAplicativoRecepcao>SIMULADO</versaoAplicativoRecepcao><protocoloEnvio>'.$protocol.'</protocoloEnvio></dadosRecepcaoLote>' : '')
            .($events !== '' ? '<dadosProcessamentoLote><versaoAplicativoProcessamentoLote>SIMULADO</versaoAplicativoProcessamentoLote></dadosProcessamentoLote>'
                .'<retornoEventos>'.$events.'</retornoEventos>' : '')
            .'</retornoProcessamentoLoteEventos></eSocial>';

        return $this->soap($xml, $http);
    }

    /** @param list<array{0:int,1:int,2:string,3:?string}> $occurrences [tipo, codigo, descricao, localizacao] */
    private function evento(string $id, string $code, string $description, string $processedAt, string $protocol, ?string $receipt,
        array $occurrences = [], bool $duplicate = false): string
    {
        $e = $this->event;
        $occ = '';
        foreach ($occurrences as [$t, $c, $d, $l]) {
            $occ .= '<ocorrencia><tipo>'.$t.'</tipo><codigo>'.$c.'</codigo><descricao>'.htmlspecialchars($d, ENT_XML1).'</descricao>'
                .($l !== null ? '<localizacao>'.htmlspecialchars($l, ENT_XML1).'</localizacao>' : '').'</ocorrencia>';
        }

        return '<evento Id="'.$id.'"'.($duplicate ? ' evtDupl="true"' : '').'><retornoEvento>'
            .'<eSocial xmlns="'.config('esocial.communication.event_return_namespace').'"><retornoEvento Id="'.$id.'">'
            .'<ideEmpregador><tpInsc>'.$e->employer_tp_insc.'</tpInsc><nrInsc>'.$e->employer_nr_insc.'</nrInsc></ideEmpregador>'
            .'<recepcao><tpAmb>'.$e->environment.'</tpAmb><dhRecepcao>'.now()->subMinute()->format('Y-m-d\TH:i:s').'</dhRecepcao>'
            .'<versaoAppRecepcao>SIMULADO</versaoAppRecepcao><protocoloEnvioLote>'.$protocol.'</protocoloEnvioLote></recepcao>'
            .'<processamento><cdResposta>'.$code.'</cdResposta><descResposta>'.htmlspecialchars($description, ENT_XML1).'</descResposta>'
            .'<versaoAppProcessamento>SIMULADO</versaoAppProcessamento><dhProcessamento>'.$processedAt.'</dhProcessamento>'
            .($occ !== '' ? '<ocorrencias>'.$occ.'</ocorrencias>' : '').'</processamento>'
            .($receipt !== null ? '<recibo><nrRecibo>'.$receipt.'</nrRecibo><hash>'.base64_encode(hash('sha256', $id, true)).'</hash></recibo>' : '')
            .'</retornoEvento></eSocial></retornoEvento></evento>';
    }

    private function soap(string $retorno, int $http): TransportResponse
    {
        $tns = config('esocial.communication.query_service_namespace');
        $body = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="'.SoapEnvelope::SOAP11_NS.'"><s:Body>'
            .'<ConsultarLoteEventosResponse xmlns="'.$tns.'"><ConsultarLoteEventosResult>'.$retorno.'</ConsultarLoteEventosResult>'
            .'</ConsultarLoteEventosResponse></s:Body></s:Envelope>';

        return new TransportResponse($http, $body, 4);
    }
}
