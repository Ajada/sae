# Pacote de Comunicação eSocial (contratos oficiais de lote)

Arquivos copiados **sem alteração** do pacote oficial:

- Fonte: https://www.gov.br/esocial/pt-br/documentacao-tecnica/manuais/pacote-de-comunicacao-esocial-v1-6.zip
  ("Pacote de Comunicação eSocial v.1.6"), baixado em 04/12/2026 da página de documentação técnica.
- SHA-256 do zip: `8f1ed77472df9ee749b489bd981443d89664ea164f1ad24e8beeebd2f1fb5996`

| Arquivo | Uso | SHA-256 |
|---|---|---|
| `v1.6/EnvioLoteEventos-v1_1_1.xsd` | Lote enviado (ns `http://www.esocial.gov.br/schema/lote/eventos/envio/v1_1_1`) | `1996b5ffb14b01cbd961d6c7bb802491475a05a11dec1196bb1174f24e927bd5` |
| `v1.6/RetornoEnvioLoteEventos-v1_1_0.xsd` | Retorno do envio (ns `.../envio/retornoEnvio/v1_1_0`) | `e2ab909dd9549d32ce97d1f1af23129b8a7f8f4d0d6bed4bb5b847b132175b11` |
| `v1.6/ConsultaLoteEventos-v1_0_0.xsd` | Consulta do processamento do lote (PR 6; ns `.../envio/consulta/retornoProcessamento/v1_0_0`) | `97cd72ca14b066950705ce766ebd572f946c1f6a2bc294fecceae425b30a5515` |
| `v1.6/RetornoProcessamentoLote-v1_3_0.xsd` | Retorno do processamento do lote (PR 6; ns `.../envio/retornoProcessamento/v1_3_0`) | `317295b3c74e5bee47d5c9a071cabd52b93b34138a967c3e56278fb832edd1b8` |
| `v1.6/RetornoEvento-v1_3_0.xsd` | Retorno de cada evento: processamento e recibo (PR 6; ns `http://www.esocial.gov.br/schema/evt/retornoEvento/v1_3_0`; pasta `XSD/Eventos/RetornoEvento` do pacote) | `440bc96ebe2f47df33de91c5e73ad0ad731fd800957c2070c30846cec6267ec6` |
| `v1.6/xmldsig-core-schema.xsd` | Importado pelo RetornoEvento (mesma pasta do pacote) | `66393d90addacbbcbc717e6c3a88162a5a0c504e4ab863f16d01814496772b79` |
| `../../wsdl/v1.6/WsEnviarLoteEventos-v1_1_0.wsdl` | Contrato SOAP 1.1 do envio (referência) | `6744ea5ef700b4dc720ce62f38c5945b4ddb4bd5e21118b1bed01d884e93f6ee` |
| `../../wsdl/v1.6/WsConsultarLoteEventos-v1_1_0.wsdl` | Contrato SOAP 1.1 da consulta (referência) | `03862fb66c525695815e053ce7ccbcf4f14da3008b59de94d33f18e8c819a7f8` |

Conferido por `tests/Unit/Esocial/Transmission/OfficialCommunicationContractsTest.php`.
