<?php

namespace App\Services\Esocial\Transmission;

use App\Services\Esocial\Xml\XsdValidator;
use DOMXPath;

/**
 * Transporte SIMULADO: nada sai da máquina. Valida o lote recebido no XSD oficial, imita a regra 607
 * (ideTransmissor diferente do certificado da conexão) e devolve respostas SOAP no formato do
 * RetornoEnvioLoteEventos v1_1_0, conforme o cenário escolhido. Protocolos simulados usam o ambiente
 * "8 = Testes" do formato oficial e a descrição começa com "[SIMULADO]".
 */
final class SimulatedTransport implements EsocialTransport
{
    public const SCENARIOS = [
        'received' => 'Lote recebido (201)',
        'received_with_warnings' => 'Recebido com advertências (202)',
        'already_received' => 'Já recebido, na fila (203)',
        'rejected_schema' => 'Lote rejeitado: schema inválido (402)',
        'employer_not_authorized' => 'Lote rejeitado: empregador não autorizado (407)',
        'server_error' => 'Erro do servidor eSocial (301)',
        'connection_failed' => 'Falha de conexão antes do envio',
        'timeout' => 'Timeout após o envio (resultado desconhecido)',
        'invalid_response' => 'Resposta fora do contrato',
    ];

    /** Última requisição recebida (inspeção em testes). */
    public ?TransportRequest $lastRequest = null;
    public int $calls = 0;

    public function __construct(private readonly XsdValidator $xsd, private string $scenario = 'received')
    {
        if (! isset(self::SCENARIOS[$scenario])) {
            throw new \InvalidArgumentException('Cenário de simulação desconhecido.');
        }
    }

    public function name(): string { return 'simulated'; }

    public function isExternal(): bool { return false; }

    public function withScenario(string $scenario): self
    {
        return new self($this->xsd, $scenario);
    }

    public function send(TransportRequest $request): TransportResponse
    {
        $this->calls++;
        $this->lastRequest = $request;

        if ($this->scenario === 'connection_failed') {
            throw new TransportException(TransportException::CONNECTION_FAILED, 'Conexão recusada (simulado).', 'simulated_connection_refused');
        }
        if ($this->scenario === 'timeout') {
            throw new TransportException(TransportException::TIMEOUT_UNKNOWN, 'Tempo esgotado aguardando resposta (simulado).', 'simulated_timeout');
        }
        if ($this->scenario === 'invalid_response') {
            return new TransportResponse(200, '<html>gateway</html>', 5);
        }

        $lote = (new SoapEnvelope($this->xsd))->extractLote($request->envelope);
        $xp = new DOMXPath($lote);
        $xp->registerNamespace('l', (string) config('esocial.communication.lote_namespace'));
        $val = fn (string $p) => trim((string) $xp->query($p)->item(0)?->textContent);
        $employer = [$val('//l:ideEmpregador/l:tpInsc'), $val('//l:ideEmpregador/l:nrInsc')];
        $transmitter = [$val('//l:ideTransmissor/l:tpInsc'), $val('//l:ideTransmissor/l:nrInsc')];

        if (! $this->xsd->validate($lote->saveXML(), (string) config('esocial.communication.lote_xsd'))->valid) {
            return $this->respond(402, 'Lote incorreto - Schema inválido. [SIMULADO]', $employer, $transmitter, [[613, 'Erro na estrutura do lote', 1]]);
        }
        if ($transmitter[1] !== $request->certificate->holder_document) {
            return $this->respond(401, 'Lote incorreto - Erro preenchimento. [SIMULADO]', $employer, $transmitter,
                [[607, 'O número de inscrição do transmissor deverá ser igual ao CNPJ/CPF do certificado', 1]]);
        }

        return match ($this->scenario) {
            'received' => $this->respond(201, 'Lote recebido com sucesso. [SIMULADO]', $employer, $transmitter, [], true),
            'received_with_warnings' => $this->respond(202, 'Lote recebido com advertências. [SIMULADO]', $employer, $transmitter,
                [[999, 'Advertência simulada', 2]], true),
            'already_received' => $this->respond(203, 'Lote já recebido e na fila de processamento. [SIMULADO]', $employer, $transmitter, [], true),
            'rejected_schema' => $this->respond(402, 'Lote incorreto - Schema inválido. [SIMULADO]', $employer, $transmitter, [[613, 'Erro na estrutura do lote (simulado)', 1]]),
            'employer_not_authorized' => $this->respond(407, 'Lote rejeitado - Empregador não autorizado a enviar. [SIMULADO]', $employer, $transmitter, [[407, 'Não autorizado (simulado)', 1]]),
            'server_error' => $this->respond(301, 'Erro servidor eSocial. [SIMULADO]', $employer, $transmitter, [], false, 500),
        };
    }

    /** @param list<array{0:int,1:string,2:int}> $occurrences */
    private function respond(int $code, string $description, array $employer, array $transmitter, array $occurrences,
        bool $received = false, int $httpStatus = 200): TransportResponse
    {
        $occ = '';
        foreach ($occurrences as [$c, $d, $t]) {
            $occ .= '<ocorrencia><codigo>'.$c.'</codigo><descricao>'.htmlspecialchars($d, ENT_XML1).'</descricao><tipo>'.$t.'</tipo></ocorrencia>';
        }
        $data = $received
            ? '<dadosRecepcaoLote><dhRecepcao>'.now()->format('Y-m-d\TH:i:s').'</dhRecepcao><versaoAplicativoRecepcao>SIMULADO</versaoAplicativoRecepcao>'
              .'<protocoloEnvio>1.8.'.now()->format('Ym').'.'.str_pad((string) random_int(1, PHP_INT_MAX), 19, '0', STR_PAD_LEFT).'</protocoloEnvio></dadosRecepcaoLote>'
            : '';
        $retorno = '<eSocial xmlns="'.config('esocial.communication.retorno_namespace').'"><retornoEnvioLoteEventos>'
            .'<ideEmpregador><tpInsc>'.$employer[0].'</tpInsc><nrInsc>'.$employer[1].'</nrInsc></ideEmpregador>'
            .'<ideTransmissor><tpInsc>'.$transmitter[0].'</tpInsc><nrInsc>'.$transmitter[1].'</nrInsc></ideTransmissor>'
            .'<status><cdResposta>'.$code.'</cdResposta><descResposta>'.htmlspecialchars($description, ENT_XML1).'</descResposta>'
            .($occ !== '' ? '<ocorrencias>'.$occ.'</ocorrencias>' : '').'</status>'.$data
            .'</retornoEnvioLoteEventos></eSocial>';
        $tns = config('esocial.communication.service_namespace');
        $body = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="'.SoapEnvelope::SOAP11_NS.'"><s:Body>'
            .'<EnviarLoteEventosResponse xmlns="'.$tns.'"><EnviarLoteEventosResult>'.$retorno.'</EnviarLoteEventosResult>'
            .'</EnviarLoteEventosResponse></s:Body></s:Envelope>';

        return new TransportResponse($httpStatus, $body, 5);
    }
}
