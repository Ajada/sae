<?php

namespace Tests\Unit\Esocial\Transmission;

use Tests\TestCase;

/** Contratos do Pacote de Comunicação v1.6 versionados sem alteração e coerentes com a configuração. */
class OfficialCommunicationContractsTest extends TestCase
{
    public function test_official_files_are_unchanged(): void
    {
        $base = base_path('resources/esocial');
        $expected = [
            'xsd/comunicacao/v1.6/EnvioLoteEventos-v1_1_1.xsd' => '1996b5ffb14b01cbd961d6c7bb802491475a05a11dec1196bb1174f24e927bd5',
            'xsd/comunicacao/v1.6/RetornoEnvioLoteEventos-v1_1_0.xsd' => 'e2ab909dd9549d32ce97d1f1af23129b8a7f8f4d0d6bed4bb5b847b132175b11',
            'xsd/comunicacao/v1.6/ConsultaLoteEventos-v1_0_0.xsd' => '97cd72ca14b066950705ce766ebd572f946c1f6a2bc294fecceae425b30a5515',
            'xsd/comunicacao/v1.6/RetornoProcessamentoLote-v1_3_0.xsd' => '317295b3c74e5bee47d5c9a071cabd52b93b34138a967c3e56278fb832edd1b8',
            'xsd/comunicacao/v1.6/RetornoEvento-v1_3_0.xsd' => '440bc96ebe2f47df33de91c5e73ad0ad731fd800957c2070c30846cec6267ec6',
            'xsd/comunicacao/v1.6/xmldsig-core-schema.xsd' => '66393d90addacbbcbc717e6c3a88162a5a0c504e4ab863f16d01814496772b79',
            'wsdl/v1.6/WsEnviarLoteEventos-v1_1_0.wsdl' => '6744ea5ef700b4dc720ce62f38c5945b4ddb4bd5e21118b1bed01d884e93f6ee',
            'wsdl/v1.6/WsConsultarLoteEventos-v1_1_0.wsdl' => '03862fb66c525695815e053ce7ccbcf4f14da3008b59de94d33f18e8c819a7f8',
        ];
        foreach ($expected as $file => $sha) {
            $this->assertSame($sha, hash_file('sha256', "$base/$file"), "$file difere do oficial.");
        }
    }

    public function test_configuration_matches_wsdl_and_xsd(): void
    {
        $wsdl = file_get_contents(base_path('resources/esocial/wsdl/v1.6/WsEnviarLoteEventos-v1_1_0.wsdl'));
        $lote = file_get_contents(config('esocial.communication.lote_xsd'));
        $retorno = file_get_contents(config('esocial.communication.retorno_xsd'));

        $this->assertStringContainsString('soapAction="'.config('esocial.communication.soap_action').'"', $wsdl);
        $this->assertStringContainsString('targetNamespace="'.config('esocial.communication.service_namespace').'"', $wsdl);
        $this->assertStringContainsString('xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"', $wsdl, 'Binding SOAP 1.1');
        $this->assertStringContainsString('<soap:binding transport="http://schemas.xmlsoap.org/soap/http"/>', $wsdl);
        $this->assertStringContainsString('RequireClientCertificate="true"', $wsdl, 'mTLS exigido pela política do serviço');
        $this->assertStringContainsString('targetNamespace="'.config('esocial.communication.lote_namespace').'"', $lote);
        $this->assertStringContainsString('targetNamespace="'.config('esocial.communication.retorno_namespace').'"', $retorno);
    }

    public function test_endpoints_are_the_official_ones_and_transmission_is_off_by_default(): void
    {
        $this->assertSame('https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc',
            config('esocial.transmission.endpoints')[2]);
        $this->assertSame('https://webservices.envio.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc',
            config('esocial.transmission.endpoints')[1]);
        $this->assertFalse(config('esocial.transmission.enabled'), 'Transmissão deve iniciar desabilitada.');
        $this->assertFalse(config('esocial.transmission.restricted_enabled'), 'Produção restrita deve iniciar bloqueada.');
        $this->assertSame('simulated', config('esocial.transmission.driver'));
    }

    public function test_query_configuration_matches_official_consulta_contracts(): void
    {
        $wsdl = file_get_contents(base_path('resources/esocial/wsdl/v1.6/WsConsultarLoteEventos-v1_1_0.wsdl'));
        $this->assertStringContainsString('soapAction="'.config('esocial.communication.query_soap_action').'"', $wsdl);
        $this->assertStringContainsString('targetNamespace="'.config('esocial.communication.query_service_namespace').'"', $wsdl);
        $this->assertStringContainsString('<xs:element name="ConsultarLoteEventos"><xs:complexType><xs:sequence><xs:element minOccurs="0" maxOccurs="1" name="consulta">', $wsdl);
        $this->assertStringContainsString('RequireClientCertificate="true"', $wsdl);
        foreach (['query_xsd' => 'query_namespace', 'processing_xsd' => 'processing_namespace', 'event_return_xsd' => 'event_return_namespace'] as $xsd => $ns) {
            $this->assertStringContainsString('targetNamespace="'.config('esocial.communication.'.$ns).'"', file_get_contents(config('esocial.communication.'.$xsd)));
        }
        $this->assertSame('https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc',
            config('esocial.transmission.query_endpoints')[2]);
        $this->assertSame('https://webservices.consulta.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc',
            config('esocial.transmission.query_endpoints')[1]);
        $this->assertSame([], config('esocial.permissions.transmit'));
        $this->assertSame([], config('esocial.permissions.query_official'));
    }
}
