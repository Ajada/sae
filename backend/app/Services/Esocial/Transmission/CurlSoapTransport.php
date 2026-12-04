<?php

namespace App\Services\Esocial\Transmission;

use App\Services\Credentials\DigitalCertificateVault;
use App\Services\Credentials\Exceptions\CredentialException;

/**
 * Transporte REAL (HTTPS + mTLS) via libcurl. NÃO é usado nesta entrega: o TransmissionGate bloqueia
 * (transmissão desabilitada, produção restrita não autorizada, produção bloqueada no código) e o próprio
 * transporte confere o gate de novo antes de qualquer conexão.
 *
 * Segurança:
 *  - certificado do cliente direto da memória: CURLOPT_SSLCERT_BLOB (tipo P12) + CURLOPT_KEYPASSWD, com o
 *    material entregue pelo DigitalCertificateVault::withPkcs12 (libcurl 8.4.0 + OpenSSL 3.0.11 verificados);
 *    nenhum PEM/chave em arquivo temporário;
 *  - servidor SEMPRE verificado: VERIFYPEER=true, VERIFYHOST=2, cadeia do servidor HTTPS (esocial.transmission.ca_bundle; Sectigo desde 12/01/2026),
 *    TLS 1.2 ou superior, só HTTPS, sem redirecionamentos. Não existe opção para desligar essas verificações;
 *  - somente os endpoints oficiais configurados.
 */
final class CurlSoapTransport implements EsocialTransport
{
    /** Erros do libcurl em que a requisição certamente NÃO chegou ao servidor (antes do HTTP). */
    private const NOT_SENT = [6, 7, 35, 51, 53, 54, 58, 59, 60, 77, 83, 90, 91];

    public function __construct(private readonly DigitalCertificateVault $vault, private readonly TransmissionGate $gate)
    {
    }

    public function name(): string { return 'curl'; }

    public function isExternal(): bool { return true; }

    public function send(TransportRequest $request): TransportResponse
    {
        $this->gate->assertAllowed($request->environment, $this); // defesa em profundidade
        $official = array_merge(array_values((array) config('esocial.transmission.endpoints')),
            array_values((array) config('esocial.transmission.query_endpoints')));
        if (! in_array($request->endpoint, $official, true)) {
            throw new TransportException(TransportException::BLOCKED, 'Endpoint não oficial recusado.', 'endpoint_not_allowed');
        }

        try {
            return $this->vault->withPkcs12($request->certificate, function (string $p12, string $password) use ($request) {
                $ch = curl_init();
                curl_setopt_array($ch, $this->options($request, $p12, $password));
                $started = hrtime(true);
                $body = curl_exec($ch);
                $ms = (int) ((hrtime(true) - $started) / 1_000_000);
                $errno = curl_errno($ch);
                $uploaded = (float) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);

                if ($errno !== 0) {
                    // Antes do HTTP (DNS, conexão, handshake TLS) => não recebido. Depois de enviar => desconhecido.
                    $kind = in_array($errno, self::NOT_SENT, true) || ($errno === 28 && $uploaded <= 0)
                        ? TransportException::CONNECTION_FAILED : TransportException::TIMEOUT_UNKNOWN;
                    throw new TransportException($kind, 'Falha de comunicação com o eSocial.', 'curl_'.$errno);
                }

                return new TransportResponse($status, (string) $body, $ms);
            });
        } catch (CredentialException $e) {
            throw new TransportException(TransportException::CONNECTION_FAILED, 'Certificado indisponível para a conexão.', $e->errorCode);
        }
    }

    /** Opções do libcurl (públicas para inspeção em teste, sem rede). */
    public function options(TransportRequest $request, string $p12, string $password): array
    {
        $ca = (string) config('esocial.transmission.ca_bundle');
        if ($ca === '' || ! is_readable($ca)) {
            throw new TransportException(TransportException::BLOCKED, 'Cadeia do servidor HTTPS do eSocial (esocial.transmission.ca_bundle) não configurada.', 'ca_bundle_missing');
        }

        return [
            CURLOPT_URL => $request->endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request->envelope,
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "'.$request->soapAction.'"'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CAINFO => $ca,
            CURLOPT_SSLCERTTYPE => 'P12',
            CURLOPT_SSLCERT_BLOB => $p12,
            CURLOPT_KEYPASSWD => $password,
            CURLOPT_CONNECTTIMEOUT => (int) config('esocial.transmission.connect_timeout', 15),
            CURLOPT_TIMEOUT => (int) config('esocial.transmission.timeout', 60),
        ];
    }
}
