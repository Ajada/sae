# PR 6 — Consulta de processamento, recibos e conciliação (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp`. Sem commit, push, merge ou deploy.

**Nenhuma comunicação com o eSocial foi feita**: nem transmissão, nem consulta, nem acesso aos endpoints de serviço.
- Consulta e transmissão reais continuam **bloqueadas**:
  - `esocial.transmission.enabled=false`;
  - produção restrita desligada;
  - **produção bloqueada no código**;
  - as permissões `transmit` e `query_official` estão vazias, então nenhum usuário pode usá-las.
- Testes só com transportes simulados e certificados fictícios.
- Inclui o complemento de UX: accordion dos exames (seção 6.2).

## 1. Arquitetura

```
UI (painel único do ASO)
  └─ EsocialEventController: index | prepare | replace | simulate | simulate-query   (sem rota de envio/consulta real)
       ├─ S2220EventPreparer ── prepare() (grava impressão do conteúdo) · replace() (substituição auditada)
       ├─ EventContentIntegrity ── compara o evento preparado com os dados ATUAIS (por seção)
       ├─ S2220TransmissionService (PR 5) ── + recusa XML desatualizado (stale_content) e exige permissão "transmit"
       ├─ S2220ProcessingQueryService ── query() REAL (gate + permissão "query_official") · simulate() dry-run
       │     ├─ ProcessingQueryEnvelope ── mensagem ConsultaLoteEventos, SOAP 1.1, parse + XSD do lote e do evento
       │     ├─ TransmissionGate (PR 5) ── mesmo bloqueio do envio
       │     └─ EsocialTransport ── SimulatedQueryTransport | CurlSoapTransport (mTLS em memória, endpoints oficiais)
       └─ EsocialReconciliationService ── plano de conciliação + comando sae:esocial-reconcile (nunca reenvia)
```

- **Mesmo transporte do PR 5.** O cliente de consulta reaproveita `EsocialTransport`/`CurlSoapTransport`, com:
  - certificado só em memória;
  - verificação TLS obrigatória;
  - lista fechada de endpoints oficiais, agora com os de consulta.
- **Certificado da consulta.** O Manual (7.6.7) exige o mesmo número de inscrição do transmissor. A consulta usa o certificado gravado no evento. Se ele não puder mais ser usado (revogado, expirado ou sem material), usa outro certificado **ativo da mesma conta com o mesmo CNPJ/CPF**. Sem nenhum dos dois, o resultado é `credential_unavailable` e nada é consultado.

## 2. Contratos oficiais utilizados

**Fontes**
- **Manual de Orientação do Desenvolvedor v1.16** (cópia baixada no PR 5):
  - 7.6 Consulta ao resultado do processamento: 7.6.7 a 7.6.13;
  - 7.7 Identificadores dos eventos;
  - 7.8 Download;
  - 8.6 Retorno do evento.
- **Pacote de Comunicação v1.6** (mesmo zip do PR 5). Arquivos **novos** versionados sem alteração, com hash conferido em teste:

| Arquivo | Uso | SHA-256 |
|---|---|---|
| `xsd/comunicacao/v1.6/RetornoEvento-v1_3_0.xsd` | Retorno de cada evento (processamento e recibo) | `440bc96e…7ec6` |
| `xsd/comunicacao/v1.6/xmldsig-core-schema.xsd` | Importado pelo RetornoEvento | `66393d90…2b79` |

**Contrato da consulta** (já versionados no PR 5 e agora usados)

| Item | Valor oficial |
|---|---|
| WSDL | `WsConsultarLoteEventos-v1_1_0.wsdl`, SOAP 1.1 document/literal, `RequireClientCertificate="true"` |
| Operação / SOAPAction | `ConsultarLoteEventos` / `http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/consulta/retornoProcessamento/v1_1_0/ServicoConsultarLoteEventos/ConsultarLoteEventos` |
| Corpo | `tns:ConsultarLoteEventos/tns:consulta/{eSocial}`, tns `…/envio/consulta/retornoProcessamento/v1_1_0` |
| Mensagem | `ConsultaLoteEventos-v1_0_0.xsd`: `eSocial/consultaLoteEventos/protocoloEnvio` (ns `…/consulta/retornoProcessamento/v1_0_0`) |
| Retorno do lote | `RetornoProcessamentoLote-v1_3_0.xsd`: `status` (cdResposta, descResposta, tempoEstimadoConclusao, ocorrências), `dadosRecepcaoLote`, `retornoEventos/evento@Id` (+ `@evtDupl`) / `retornoEvento` / any |
| Retorno do evento | `RetornoEvento-v1_3_0.xsd`: `retornoEvento@Id`, `recepcao`, `processamento` (cdResposta, dhProcessamento, ocorrências), `recibo/nrRecibo` |
| Produção restrita | `https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc` |
| Produção | `https://webservices.consulta.esocial.gov.br/servicos/empregador/consultarloteeventos/WsConsultarLoteEventos.svc` |
| Códigos do lote | 101 aguardando · 201/202 processado · 301 erro servidor · 401–405 lote incorreto · 501–505 consulta incorreta |
| Códigos do evento | 201/202 sucesso (recibo) · 301 erro servidor · 401–411 erro do evento |
| Validações da consulta | 604 (acesso só de quem enviou) · 605 (lote não localizado ou fora dos **30 dias**) · 606 (estrutura) · 662 (lote ainda não entregue ao Ambiente Nacional) |

**Observações**
- A correspondência exata entre `cdResposta` 501–505 e as ocorrências 604, 605, 606 e 662 não está tabelada no Manual. A simulação usa 501 com 605 ou 606. Isso deve ser conferido no primeiro uso real.
- O grupo `recibo/contrato` do RetornoEvento pode trazer dados pessoais (CPF, nome, salário). Ele **não é extraído nem guardado**: guardamos só `nrRecibo`.

## 3. Migrations e modelos

| Migration | Conteúdo |
|---|---|
| `2026_12_04_300001_add_processing_fields_to_esocial_events_table` | Só colunas **novas e anuláveis** em `esocial_events`, listadas abaixo. `down()` remove só essas colunas |
| `2026_12_04_300002_create_esocial_status_queries_table` | Histórico de consultas. As ocorrências ficam **cifradas** (`text` + cast `encrypted:array`); o XML de retorno não é guardado |

**Colunas novas em `esocial_events`**
- `content_fingerprint`: HMAC por seção;
- `result_source`, `processed_at`, `result_recorded_at`;
- `last_event_response_code`, `duplicate_receipt`;
- `queries_count`, `last_queried_at`;
- `reconciliation_status`, `reconciliation_reason`;
- `superseded_by_event_id` (FK `fk_es_events_superseded_by`), `superseded_at`.

**Colunas de `esocial_status_queries`**
- número (único por evento), `simulated`, `dry_run`, transporte, ambiente, host;
- protocolo (`protocol_fictitious`), resultado;
- códigos do lote e do evento, `tempoEstimadoConclusao`;
- recibo, `evtDupl`, `dhProcessamento`, ocorrências;
- `applied`, `event_status_after`, duração, datas e quem pediu.

**Rollback** testado no banco isolado `sae_testing`:
- `migrate:rollback --step=2`, depois `migrate`.

**Modelos**
- **`EsocialEvent`:**
  - nova situação `superseded`;
  - `TERMINAL = [accepted, rejected, superseded]`;
  - `REPLACEABLE = [prepared, send_failed]`;
  - relações `queries` e `supersededBy`.
  - `toPublicArray()` traz:
    - a origem do resultado;
    - `official_validation`, que só é `accepted` quando o resultado é oficial;
    - datas, recibo e conciliação.
- **`EsocialStatusQuery`:** `source` (simulação ou oficial) e `receipt_official`, que é sempre falso em simulação.
- `EsocialTransmissionAttempt`: novo resultado `stale_content`.
- `asos.esocial_submitted` **não é tocado** (testado).

## 4. Serviços de consulta

**`ProcessingQueryEnvelope`**
- Monta a mensagem validada no XSD oficial. Recusa protocolo fora do formato `A.B.[AAAAMM.]N(19)`.
- Envolve no envelope SOAP 1.1.
- Interpreta o retorno: SOAP Fault, estrutura, **XSD do lote e XSD de cada evento**, Id do retorno igual ao do lote, sem Ids duplicados.

**`S2220ProcessingQueryService::query()`** (fluxo real, bloqueado)

Antes da rede:
- permissão `query_official` (ninguém tem);
- situação consultável (`received`, `processing` ou `unknown`);
- protocolo conhecido;
- gate;
- certificado do mesmo transmissor.

Depois da rede, o retorno é conferido (**protocolo, empregador e transmissor** iguais aos do evento; senão `mismatch`) e aplicado:

| Retorno | Resultado | Evento |
|---|---|---|
| 101 | `processing` | `received`/`unknown` → `processing` |
| 201/202 + evento 201/202 **com** `nrRecibo` | `accepted` | `accepted`, recibo, `processed_at`, `result_source=official`, `duplicate_receipt` (evtDupl) |
| 201/202 + evento 201/202 **sem** recibo | `invalid_response` | inalterado; intervenção |
| 201/202 + evento 4xx | `event_rejected` | `rejected` (libera nova preparação) |
| 201/202 sem o Id do evento | `event_missing` | inalterado; intervenção |
| Evento 301 / lote 301 / HTTP 5xx | `event_server_error` / `server_error` | inalterado (reconsultar) |
| 401–405 | `lote_rejected` | `rejected` |
| 501–505 com 605 | `lote_not_found` | inalterado; intervenção (`lote_not_found`) |
| 501–505 (outros) | `request_rejected` | inalterado |
| Falha de conexão ou timeout | `unavailable` | inalterado |
| Malformado ou fora do XSD | `invalid_response` | inalterado |

**Regras da aplicação do resultado**
- **HTTP 200 nunca é aceitação.** Só aceita o evento com código 201/202 **e** recibo.
- **Idempotência:** a aplicação ocorre numa transação com `lockForUpdate`.
  - A situação só avança: recebido/desconhecido → processando → final.
  - **Situação final nunca muda**, nem com retorno antigo, duplicado ou concorrente (testado com uma consulta que conclui durante outra).
  - Evento aceito não é mais consultado (`not_queryable`).
- **Origem e data:** ficam registradas em `result_source`, `processed_at` (do eSocial) e `result_recorded_at` (do S.A.E), além do histórico por consulta.

**`simulate()`** (dry-run)
- Mesmo fluxo com `SimulatedQueryTransport`. Nada sai da máquina e **o evento não muda**.
- Protocolo usado, nesta ordem:
  1. o real, se houver;
  2. o da última tentativa simulada;
  3. um protocolo fictício, sinalizado como tal.
- Recibos simulados começam com `SIMULADO` e **nunca** vão para `esocial_events`.

**Cenários simulados**
- em processamento;
- aceito, e aceito com `evtDupl`;
- evento rejeitado com ocorrência;
- lote rejeitado;
- protocolo inválido;
- lote não localizado;
- erro do servidor;
- indisponível;
- timeout;
- malformado;
- fora do XSD.

## 5. Estratégia de conciliação

**Mecanismos oficiais levantados no Manual v1.16**
1. **Consulta por protocolo (7.6).** É a única ligada a um envio específico. Funciona por **lote**: não localiza um evento só pelo `Id`. O resultado fica disponível por **30 dias** (605).
2. **Identificadores dos eventos do trabalhador (7.7.11) e download por Id (7.8.9).** Exigem CPF e período. Restrições:
   - não funcionam do dia 1 ao 7 de cada mês;
   - **máximo de 10 acessos por dia** por empregador, somando os dois serviços;
   - sem paralelismo;
   - dados até uma hora antes da consulta.
   **Não implementado.** Depende de autorização e de controle de cota.
3. **Reenvio do mesmo XML assinado (mesmo Id).** Pelo Manual 7.6.13, o eSocial "identificará que se trata de um evento já existente e retornará o seu recibo original" (`evtDupl`). É uma **transmissão**, então só por decisão humana explícita, nunca automática.

**Implementação**
- `EsocialReconciliationService::assess()` aparece na API e na interface: necessidade de intervenção, protocolo conhecido ou não, prazo de 30 dias, opções e **`automatic_resend: false`**.
- **`sae:esocial-reconcile`:**
  - evento `unknown` **com** protocolo: tenta a consulta pelo fluxo configurado, que o gate bloqueia nesta versão;
  - evento `unknown` **sem** protocolo: marca `reconciliation_status=needs_intervention` (`no_protocol`).
  - Nunca reenvia.
- **O que permanece:**
  - `unknown` continua `unknown`;
  - o reenvio segue recusado (`requires_reconciliation`, PR 5);
  - nenhum recibo é inventado;
  - nenhuma rejeição é declarada sem retorno oficial.
- **Consulta de evento `unknown` com protocolo:** se comprovar a recepção, o resultado é aplicado normalmente e a conciliação vira `resolved`.

## 6. Integração Vue

### 6.1 Acompanhamento do evento (`AsoS2220Panel.vue`, seção "Evento S-2220 e acompanhamento")

**Aviso fixo:** transmissão e consulta reais desabilitadas; simulações não alteram o evento.

**Estados exibidos**
- **Dados:** completos ou pendentes. Também continuam visíveis a seção de prontidão e a conferência da assinatura.
- **Evento:** preparado, envio em andamento, lote recebido (com protocolo e data), em processamento, aceito com **recibo oficial** (e aviso de recibo original quando `evtDupl`), rejeitado, **resultado desconhecido** e preparação substituída.
- **Origem do resultado**, em selos:
  - "Retorno oficial do eSocial" ou "Nenhum retorno oficial";
  - "Simulação" ou "Retorno oficial" em cada linha do histórico;
  - "Origem: conferência local" na seção de assinatura.
- **Divergência com os dados atuais:**
  - quais seções mudaram (empresa, vínculo, exames, médico etc.);
  - se o evento não foi enviado, o botão **"Substituir preparação"** abre o `ConfirmDialog` (com Esc e foco do PR 4);
  - se já foi enviado, a mensagem diz que será necessária retificação (etapa futura).
- **Conciliação:** quadro de intervenção necessária, com as opções oficiais e "nenhum reenvio automático".

**Ações e histórico**
- **Simular envio (local)** e **Simular consulta (local)**, cada uma com cenários.
- Histórico unificado de **envios e consultas**: origem, resultado, códigos, recibo ("oficial" ou "fictício (simulação)"), protocolo fictício e ocorrências recolhíveis.
- "Preparações anteriores", com Id, data da substituição e hash.
- **Não há botão de transmissão nem de consulta real.**

Lógica de apresentação em `src/modules/managed-companies/utils/s2220Tracking.js`, coberta por `npm run test:unit`.

### 6.2 Complemento — accordion dos exames realizados

**Comportamento implementado**
1. **Cabeçalho compacto:** data em formato brasileiro, código do procedimento, nome da Tabela 27 (truncado, com o texto completo no `title`), selo "novo", alerta de pendência e ícone de expandir.
2. **Exames salvos começam recolhidos**, inclusive depois de salvar (resumo atualizado).
3. Clicar no cabeçalho expande o exame. **Só um fica expandido.**
4. **"Adicionar exame"** cria o formulário, abre o novo, recolhe os demais e **põe o foco na data** do novo exame.
5. **Erro 422** expande automaticamente o primeiro exame com erro (`exams.N.*`) e mostra as mensagens nos campos. Os dados digitados ficam.
6. **Recolher não altera nada:** usa `v-show` e o estado é o mesmo modelo reativo. Não salva nem descarta.
7. Preservados:
   - indicador global "Alterações não salvas";
   - barra fixa de salvamento;
   - confirmação e exclusão lógica de exames salvos.
8. **Acessibilidade e visual:**
   - o cabeçalho é um `<button>` com `aria-expanded`/`aria-controls`;
   - o painel tem `role="region"` com `aria-labelledby`;
   - foco visível (`focus-visible`);
   - remover fica num botão separado, sem botão dentro de botão;
   - tokens light/dark do S.A.E;
   - sem biblioteca nova.
9. **Escopo:** sem mudança na API, nas migrations, nas regras do S-2220, na Tabela 27, nas validações, na seção de assinatura ou na lógica de transmissão.

**Arquivos:** `AsoS2220Panel.vue`, `utils/s2220Tracking.js` (chave estável, primeiro exame com erro, resumo, alternância) e `tests/unit/s2220Tracking.test.mjs`.

## 7. Testes e resultados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite em memória) | **OK — 256 testes, 1.419 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 256 testes, 1.419 asserções** |
| `migrate:rollback --step=2` + `migrate` (só `sae_testing`) | OK |
| `npm run test:unit` | **OK — 8 testes** (4 da pilha de overlays + 4 novos) |
| `npx vite build` (saída na pasta temporária) | OK |

**Testes novos do backend (24)**
- `S2220ProcessingQueryTest` (17);
- `S2220PreparedContentIntegrityTest` (6);
- contrato da consulta em `OfficialCommunicationContractsTest` (+1, que também confere os hashes dos novos XSDs).

| Cenário pedido | Cobertura |
|---|---|
| XSDs oficiais da consulta | Mensagem válida no `ConsultaLoteEventos`; **todos** os retornos simulados passam no XSD do lote e no do evento; malformado e fora do XSD são recusados; config igual ao WSDL e aos namespaces |
| Estados e idempotência | recebido → processando → aceito; aceito não é mais consultado; numeração de consultas única e sequencial; `esocial_submitted` intocado |
| Concorrência | Consulta que conclui depois de outra já ter aceitado: `applied=false`, o aceito e o recibo permanecem |
| Recibos e ocorrências | Recibo oficial só via retorno oficial; rejeição com ocorrência **cifrada no banco** e ausente da auditoria; nova preparação liberada após rejeição |
| Retornos inconclusivos | Protocolo inválido, 301, indisponível, timeout, malformado e fora do XSD **não alteram** o evento; lote não localizado pede intervenção sem declarar rejeição; retorno de outro empregador → `mismatch`; Id ausente → `event_missing` |
| Bloqueios | Consulta real bloqueada por padrão, com produção restrita desligada e produção bloqueada; transporte externo espião **nunca chamado** |
| Certificado | Original do transmissor; original revogado → `credential_unavailable`; outro ativo do mesmo CNPJ é aceito |
| Permissões | `transmit` e `query_official` recusados a qualquer usuário (inclusive o dono); `prepare` restrito → 403 em preparar e substituir |
| Conciliação sem protocolo | `unknown` sem protocolo: consulta recusada (`no_protocol`), comando marca intervenção, **nada reenviado**, reenvio recusado. Com protocolo: a consulta concilia |
| Eventos desatualizados | Impressão sem dados legíveis; divergência por seção (médico, vínculo); dados incompletos; envio real recusado (`stale_content`, transporte não chamado); simulação marcada `stale_content` |
| Substituição | Exige divergência e `confirm`; antigo preservado (Id, hash, XML cifrado, `superseded_by`) e auditado sem dados; novo Id; recebido nunca é substituído |
| Simulação pela API | Não altera o evento; recibo `SIMULADO`, `receipt_official=false`, protocolo fictício sinalizado; sem XML, CPF ou chave na resposta |
| Multi-tenant | Simular consulta e substituir com outra conta → 404, inclusive cruzando rotas |
| CORS | Origem arbitrária não é refletida; `http://localhost:5173` permitido em teste |

Testes do frontend: histórico unificado, origem, accordion (chave estável, um aberto por vez, erro 422) e resumo do cabeçalho.

**Limitação:** não há teste de componente Vue montado (faltam `@vue/test-utils`/`jsdom`). As interações visuais estão no checklist da seção 8.

## 8. Checklist de validação manual

Pré-requisitos: migrations aplicadas (seção 9), `.env` com transmissão desligada, certificado de teste autorizado e ASO com dados completos.

**Acompanhamento**
- [ ] Seção "Evento S-2220 e acompanhamento" com o aviso de transmissão e consulta desabilitadas.
- [ ] Preparar evento → "Evento preparado… — não enviado", selo "Nenhum retorno oficial" e "confere com os dados atuais".
- [ ] Alterar o CRM do médico e salvar → quadro "Os dados do ASO mudaram…" com "Médico emitente".
- [ ] "Substituir preparação" → diálogo; Esc fecha só o diálogo. Confirmar → novo Id. Em "Preparações anteriores", o Id antigo aparece com o hash.
- [ ] "Simular consulta" com "Evento aceito com recibo" → histórico com selo "Simulação", "Recibo fictício (simulação): SIMULADO…" e "Protocolo fictício". A situação do evento **não muda**.
- [ ] Repetir com "rejeitado com ocorrência" (expandir as ocorrências), "protocolo inválido", "indisponível" e "malformado".
- [ ] "Simular envio" com os dados divergentes → "Dados mudaram após a preparação".
- [ ] Não existe botão "Transmitir" nem "Consultar no eSocial".
- [ ] Na aba Rede: nada vai para `*.esocial.gov.br`; as respostas não têm XML, CPF nem certificado.

**Exames (accordion)**
- [ ] Abrir um ASO com vários exames: todos recolhidos, com data dd/mm/aaaa, código e nome truncado (texto completo ao passar o mouse).
- [ ] Clicar em um abre só ele; clicar em outro troca. Teclado: Tab até o cabeçalho, Enter ou Espaço alterna; leitor de tela anuncia expandido ou recolhido.
- [ ] "Adicionar exame": o novo abre, os outros recolhem e o foco vai para a data.
- [ ] Editar, recolher e reabrir: o valor continua e "Alterações não salvas" continua visível.
- [ ] Forçar erro (data vazia num exame recolhido) e salvar: o exame com erro abre, com as mensagens nos campos.
- [ ] Salvar com sucesso: os exames voltam recolhidos com o resumo atualizado.
- [ ] Remover exame salvo: a confirmação aparece.
- [ ] Temas light e dark; celular (cabeçalho sem quebrar o layout, barra fixa visível, tabela do histórico com rolagem horizontal).

## 9. Comandos no ambiente de desenvolvimento

```bash
# Backup do banco de desenvolvimento antes (responsável), depois:
cd backend
php artisan migrate                 # aplica só as 2 migrations do PR 6 (aditivas)
php artisan config:clear            # CORS e config novos
# Opcional:
php artisan sae:esocial-reconcile   # marca 'unknown' sem protocolo; nunca reenvia nem consulta (gate)

# Testes
php vendor/bin/phpunit
php scripts/prepare-mysql-testing-db.php && DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit
cd ../app && npm run test:unit && npx vite build
```

**CORS** (`config/cors.php`)
- **Antes:** `allowed_origins` tinha `'*'` junto com `supports_credentials=true`, ou seja, qualquer origem era aceita.
- **Agora**, sem curinga, as origens permitidas são:
  - `FRONTEND_URL`;
  - a lista explícita `CORS_ALLOWED_ORIGINS` (separada por vírgulas, documentada no `.env.example`);
  - **só** com `APP_ENV` `local` ou `testing`: `http://localhost:5173` e `http://127.0.0.1:5173`.
- **Ação local:** se o front de desenvolvimento usar outra origem, inclua-a em `CORS_ALLOWED_ORIGINS` e rode `php artisan config:clear`.
- O `.env` local tem `FRONTEND_URL` definido; o valor não foi lido nem exibido.

## 10. Pendências para habilitar a produção restrita

1. **Autorização explícita** para comunicação com a produção restrita: envio **e** consulta.
2. **Liberar papéis** em `esocial.permissions.transmit` e `query_official` (hoje vazios), mais as flags `ESOCIAL_TRANSMISSION_ENABLED`, `ESOCIAL_TRANSMISSION_DRIVER=curl` e `ESOCIAL_RESTRICTED_ENABLED`. Produção continua bloqueada no código.
3. **Cadeia ICP-Brasil** (`ESOCIAL_CA_BUNDLE`) e certificado A1 válido do transmissor.
4. **Empregador e vínculo na produção restrita** (S-1000 e S-2200/S-2300).
5. **Interface controlada** de envio e de consulta oficial (ações explícitas, com confirmação, restritas às permissões) e **agendamento da consulta** respeitando `tempoEstimadoConclusao`, para não caracterizar uso indevido.
6. **Conciliação avançada:** decidir sobre a consulta de identificadores e download (cota de 10 por dia, dias 1 a 7) ou o reenvio manual do mesmo XML (`evtDupl`).
7. **Conferir na produção restrita** os pares `cdResposta`/ocorrência (501 + 605/606) e o formato real do protocolo.
8. **Assinatura do retorno:** o eSocial assina o `retornoEvento` aceito, e essa assinatura **não é verificada** (só XSD). Avaliar antes da produção.
9. **Retificação** (S-2220 com `indRetif=2` e `nrRecibo`) para eventos aceitos com dados divergentes: estrutura preparada (`rectifies_event_id`), não implementada.
10. Teste manual no navegador (seção 8) e ESLint (`vue-eslint-parser`), pendente desde o PR 3.1.

## 11. Diff para revisão

Os PRs 4 e 5 continuam **sem commit**. Os zips na raiz (`backend-PR5.zip`, `src-front-PR5.zip`) não foram tocados.

**Exclusivos do PR 6**
- **Backend — novos:**
  - `app/Services/Esocial/Transmission/{ProcessingQueryEnvelope,LoteProcessingResult,SimulatedQueryTransport,S2220ProcessingQueryService,EsocialReconciliationService,EventContentIntegrity}.php`;
  - `app/Services/Esocial/EsocialPermissions.php`, `app/Models/EsocialStatusQuery.php`, `app/Console/Commands/ReconcileEsocialEventsCommand.php`;
  - 2 migrations `2026_12_04_30000{1,2}_*`;
  - `resources/esocial/xsd/comunicacao/v1.6/{RetornoEvento-v1_3_0,xmldsig-core-schema}.xsd`;
  - testes `tests/Feature/Esocial/Transmission/{S2220ProcessingQueryTest,S2220PreparedContentIntegrityTest}.php`.
- **Backend — alterados:**
  - `config/esocial.php` (endpoints de consulta, contratos e permissões), `config/cors.php`, `.env.example`, `routes/api.php` (`replace`, `simulate-query`);
  - `EsocialEventController.php`;
  - `EsocialEvent.php`, `EsocialTransmissionAttempt.php`;
  - `S2220EventPreparer.php` (impressão e `replace()`), `S2220TransmissionService.php` (`stale_content`, permissão `transmit`), `CurlSoapTransport.php` (lista de endpoints);
  - `resources/esocial/xsd/comunicacao/README.md`, `OfficialCommunicationContractsTest.php`.
- **Frontend:**
  - `components/AsoS2220Panel.vue` (acompanhamento e accordion);
  - `services/asoOperations.service.js` (`simulateQuery`, `replaceEvent`);
  - novos `utils/s2220Tracking.js` e `tests/unit/s2220Tracking.test.mjs`.

```bash
git status --short --untracked-files=all
git diff -- backend/config backend/routes backend/app/Models backend/app/Http backend/app/Services app/src/modules/managed-companies
```
