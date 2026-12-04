<?php

/*
|--------------------------------------------------------------------------
| eSocial — configuração do gerador de eventos (S.A.E)
|--------------------------------------------------------------------------
| PR 1: apenas geração e validação XSD do S-2220. Não há assinatura nem
| transmissão. Os XSDs em resources/esocial/xsd são cópias fiéis dos oficiais.
*/

return [
    // Leiaute e pacote de esquemas efetivamente usados (ver resources/esocial/xsd/README.md).
    'layout_version' => 'S-1.3',
    'schema_package' => '2026-12-01',
    'xsd_path' => resource_path('esocial/xsd/S-1.3/2026-12-01'),

    // ideEvento/verProc: versão do aplicativo emissor (1 a 20 caracteres).
    'ver_proc' => env('ESOCIAL_VER_PROC', 'SAE-0.1.0'),

    // Fuso usado no identificador do evento (data/hora de geração).
    'timezone' => 'America/Sao_Paulo',

    // ideEvento/tpAmb usado na avaliação de prontidão: 2 = produção restrita.
    // Fixo de propósito: produção (1) somente após aprovação expressa do responsável.
    'environment' => 2,

    /*
    | PR 5 — Infraestrutura de transmissão. TUDO DESLIGADO POR PADRÃO.
    | - enabled=false: nenhuma tentativa de envio é executada (nem simulada pelo fluxo real).
    | - driver: 'simulated' (nada sai da máquina) ou 'curl' (rede real; exige também restricted_enabled).
    | - restricted_enabled=false: produção restrita bloqueada nesta entrega.
    | - Produção (tpAmb 1) é bloqueada NO CÓDIGO (TransmissionGate), sem chave de configuração.
    | - Não existe opção para desabilitar a verificação TLS do servidor.
    */
    'transmission' => [
        'enabled' => (bool) env('ESOCIAL_TRANSMISSION_ENABLED', false),
        'driver' => env('ESOCIAL_TRANSMISSION_DRIVER', 'simulated'),
        'restricted_enabled' => (bool) env('ESOCIAL_RESTRICTED_ENABLED', false),
        // Endpoints oficiais (Manual do Desenvolvedor v1.16, seção 7.5.7). Não são acessados nesta entrega.
        'endpoints' => [
            2 => 'https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc',
            1 => 'https://webservices.envio.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc',
        ],
        // Consulta ao resultado do processamento (Manual v1.16, seção 7.6.7). Não acessados nesta entrega.
        'query_endpoints' => [
            2 => 'https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc',
            1 => 'https://webservices.consulta.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc',
        ],
        // O resultado do lote fica disponível por 30 dias após o processamento (Manual 7.6.13, retorno 605).
        'result_retention_days' => 30,
        // Cadeia do SERVIDOR HTTPS do eSocial (arquivo PEM). Obrigatório para o driver 'curl'. PR 9A: conforme comunicado
        // oficial (11/12/2025, atualizado em 08/06/2026), Sectigo Public Server Authentication Root R4 + CA OV R36 desde
        // 12/01/2026 na produção restrita. NÃO é a mesma cadeia do signatário dos retornos nem do certificado A1 do transmissor.
        'ca_bundle' => env('ESOCIAL_CA_BUNDLE'),
        'connect_timeout' => 15,
        'timeout' => 60,
        // Tentativas presas em "sending" por mais de N minutos viram "unknown" (sem reenvio automático).
        'stuck_after_minutes' => 15,
    ],

    // Contratos oficiais do Pacote de Comunicação v1.6 (resources/esocial/xsd/comunicacao/README.md).
    'communication' => [
        'package' => 'Pacote de Comunicação eSocial v1.6',
        'lote_namespace' => 'http://www.esocial.gov.br/schema/lote/eventos/envio/v1_1_1',
        'lote_xsd' => resource_path('esocial/xsd/comunicacao/v1.6/EnvioLoteEventos-v1_1_1.xsd'),
        'retorno_namespace' => 'http://www.esocial.gov.br/schema/lote/eventos/envio/retornoEnvio/v1_1_0',
        'retorno_xsd' => resource_path('esocial/xsd/comunicacao/v1.6/RetornoEnvioLoteEventos-v1_1_0.xsd'),
        'service_namespace' => 'http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/v1_1_0',
        'soap_action' => 'http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/v1_1_0/ServicoEnviarLoteEventos/EnviarLoteEventos',

        // PR 6 — consulta ao resultado do processamento (WsConsultarLoteEventos-v1_1_0.wsdl).
        'query_namespace' => 'http://www.esocial.gov.br/schema/lote/eventos/envio/consulta/retornoProcessamento/v1_0_0',
        'query_xsd' => resource_path('esocial/xsd/comunicacao/v1.6/ConsultaLoteEventos-v1_0_0.xsd'),
        'processing_namespace' => 'http://www.esocial.gov.br/schema/lote/eventos/envio/retornoProcessamento/v1_3_0',
        'processing_xsd' => resource_path('esocial/xsd/comunicacao/v1.6/RetornoProcessamentoLote-v1_3_0.xsd'),
        'event_return_namespace' => 'http://www.esocial.gov.br/schema/evt/retornoEvento/v1_3_0',
        'event_return_xsd' => resource_path('esocial/xsd/comunicacao/v1.6/RetornoEvento-v1_3_0.xsd'),
        'query_service_namespace' => 'http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/consulta/retornoProcessamento/v1_1_0',
        'query_soap_action' => 'http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/consulta/retornoProcessamento/v1_1_0/ServicoConsultarLoteEventos/ConsultarLoteEventos',
    ],

    // Permissões por papel na conta (company_user.role; o dono da conta segue o papel 'owner').
    // 'transmit' e 'query_official' ficam VAZIOS: ninguém transmite nem consulta o eSocial nesta versão.
    'permissions' => [
        'prepare' => ['owner', 'admin', 'member'],
        'transmit' => [],
        'query_official' => [],
        // PR 7: cancelamento lógico de ASO (responsáveis pela conta).
        'cancel_aso' => ['owner', 'admin'],
        // PR 7: processos internos autorizados por NOME (OperationContext::system). Vazio = nenhum.
        // Ex. futuro, após autorização: 'query_official' => ['scheduler:processing-poll'].
        'system' => [
            'transmit' => [],
            'query_official' => [],
        ],
    ],

    // PR 7: impressões de integridade do conteúdo preparado. Chaves PRÓPRIAS e versionadas (não usam a
    // APP_KEY). Formato: "k2:base64,k1:base64"; a primeira é a atual. Sem configuração, deriva-se uma chave
    // da KEK dos certificados (versão "kek-<id>"). Uma versão retirada é recalculada a partir do XML guardado.
    'fingerprint' => [
        'keys' => env('ESOCIAL_FINGERPRINT_KEYS', ''),
    ],

    // PR 7: consultas periódicas do processamento (bloqueadas pelo gate e pelas permissões nesta versão).
    'polling' => [
        'initial_delay_seconds' => 120,   // após a recepção do lote
        'min_interval_seconds' => 60,     // nunca consultar o mesmo evento em intervalo menor
        'max_interval_seconds' => 3600,   // teto do backoff
        'max_queries_per_event' => 20,    // depois disso: intervenção
        'batch_size' => 50,               // eventos por execução
    ],

    // PR 8: confiança nos retornos oficiais (Manual v1.16, 8.6 e 9.10). NÃO há opção para dispensar a conferência:
    // aqui só se informa o MATERIAL de confiança. Sem ele, nenhum aceite vindo da rede é tratado como oficial.
    //  - trust_bundle: PEM com as âncoras do SIGNATÁRIO XML dos retornos, de fonte oficial (não presumir que é a cadeia HTTPS);
    //  - signer_cnpjs: CNPJ(s) do titular do certificado que assina os retornos, confirmados em fonte oficial
    //    (o Manual não os informa).
    'returns' => [
        'trust_bundle' => env('ESOCIAL_RETURN_TRUST_BUNDLE'),
        'signer_cnpjs' => env('ESOCIAL_RETURN_SIGNER_CNPJS', ''),
    ],

    // PR 8: quem pode ver o diagnóstico de homologação e registrar declarações de S-1000/S-2200.
    'homologation_admin_roles' => ['owner', 'admin'],
];
