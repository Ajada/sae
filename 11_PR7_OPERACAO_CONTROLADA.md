# PR 7 — Operação controlada, histórico de operações e cancelamento de ASOs (S.A.E)

Branch: `feat/mvp`. Sem commit, push, merge, deploy, branch, worktree ou checkout.

**Nenhuma comunicação com o eSocial foi feita.**
- **Transmissão e consulta reais continuam bloqueadas:**
  - pelo gate (`enabled=false`, produção restrita desligada, **produção bloqueada no código**);
  - pelas permissões (`transmit` e `query_official` vazias, inclusive para processos internos);
  - por uma **trava de versão no código** (`TransmissionPreflight::REAL_TRANSMISSION_RELEASED = false`).
- Testes só com transportes simulados ou em memória e certificados fictícios.
- Não implementei S-3000, retificação nem restauração de ASO.

## 1. Arquitetura e alterações

```
Interface (painel único do ASO e histórico de ASOs)
 ├─ GET  …/events/{event}/transmission-check ─► TransmissionPreflight (somente leitura, sem rede)
 ├─ POST …/events/{event}/transmit (confirm) ─► TransmissionPreflight ─► 403 / 409 / 423  (nunca chama a transmissão)
 ├─ POST …/asos/{aso}/cancel                 ─► AsoCancellationService (trava ASO → eventos; invalida a preparação)
 └─ GET  …/asos/cancelled                    ─► histórico de cancelados

Serviços (fluxo real, bloqueado)
 S2220TransmissionService::transmit(event, OperationContext)       ─┐  EsocialPermissions::allowsContext
 S2220ProcessingQueryService::query(event, OperationContext)       ─┤  (negar por padrão; processo interno
 ProcessingPollSchedule::runOnce()  [scheduler:processing-poll]    ─┤   só se listado em
 EsocialReconciliationService::run() [cli:esocial-reconcile]       ─┤   esocial.permissions.system.*)
 TransmitEsocialEventJob            [queue:transmit]               ─┘
 ProcessingQueryEnvelope ─► ReturnSignatureVerifier (assinatura do retorno aceito)
 EventContentIntegrity ─► FingerprintKeyring (chaves versionadas, sem APP_KEY)
 S2220EventPreparer (gravação fora da transação + descarte garantido) ─► SignedEventStorage::orphans()
```

## 2. Correções herdadas do PR 6

### 2.1 Permissões de operações sem usuário

**Novo `OperationContext`**, com só duas formas explícitas:
- `user(id)`;
- `system('processo')`.

O antigo `userId = null` **deixou de existir** como autorização.

**Regras**
- **Negar por padrão:** `transmit()` e `query()` **sempre** conferem permissão.
- **Processos internos:** só passam se o nome estiver listado em `esocial.permissions.system.transmit` ou `.query_official`. As listas são **vazias**.
- **Auditoria:** o processo fica registrado em `system_process` na tentativa ou consulta e aparece no histórico ("Iniciado por").
- **Comandos CLI não contornam a política:** `sae:esocial-reconcile` (`cli:esocial-reconcile`) e `sae:esocial-poll-processing` (`scheduler:processing-poll`) relatam "Negados (processo sem autorização)" e não gravam nada.
- **Job sem usuário:** roda como `queue:transmit`, também negado.

**Testado**
- usuário sem papel;
- processos não listados;
- comandos;
- job sem usuário (nada tentado) e com autorização explícita no teste (bloqueado pelo gate, origem "Bloqueio local");
- **flags de transmissão ligadas** (`enabled`, `restricted_enabled`, driver `curl`, cadeia ICP-Brasil): continua `not_permitted`; mesmo com o papel autorizado, a ação de envio retorna **423 `release_locked`** e **nenhuma tentativa é criada**.

### 2.2 Origem verdadeira dos resultados

O `OperationOrigin` é calculado por tentativa e por consulta e vem na API como `origin` e `origin_label`:

| Origem | Quando |
|---|---|
| `simulation` | Simulação pela interface (dry-run) ou transporte simulado |
| `local_block` | Recusado no S.A.E **antes da rede** (gate, integridade, credencial, conteúdo desatualizado, ASO cancelado, sem certificado) |
| `no_response` | Rede tentada sem resposta (conexão, timeout, interrupção) |
| `unrecognized_response` | Resposta HTTP fora do contrato (malformada, fora do XSD, de outro lote, HTTP sem retorno) |
| `esocial_response` | Resposta oficial válida efetivamente recebida |

**Outras correções**
- `result_source` do evento agora distingue `official` (transporte de rede) de `simulated_flow` (fluxo real exercitado com transporte simulado).
- `official_validation` só vale "aceito" ou "rejeitado" com origem oficial.
- `receipt_official` exige, ao mesmo tempo:
  - rede real;
  - resultado "aceito";
  - HTTP recebido;
  - assinatura do retorno conferida.

### 2.3 Substituição da preparação sem arquivos órfãos

O `S2220EventPreparer` foi reescrito, e preparar e substituir passam pelo mesmo caminho:
1. **Assinatura e gravação do XML cifrado fora da transação.**
2. **Uma transação** com todas as mudanças:
   - trava o ASO e depois o evento;
   - relê a situação;
   - marca o antigo como `superseded`;
   - cria o novo;
   - grava o vínculo `superseded_by`.
3. **Falha dentro da transação** (inclusive depois do INSERT): rollback, **evento antigo intacto** e arquivo novo descartado na hora.
4. **Transação externa desfeita depois:** um callback `DB::afterRollBack` descarta o arquivo se nenhum registro o referenciar.
5. **Proteção final:** `sae:esocial-sweep-orphans` remove só arquivos **não referenciados** e mais antigos que N minutos. Arquivos de eventos substituídos ou invalidados continuam referenciados e preservados.
6. **Concorrência:** uma segunda substituição do mesmo evento é recusada (`not_replaceable`); conflito no índice único → `replace_conflict`, com descarte do arquivo.

A auditoria `preparation_replaced` só é gravada depois do commit.

### 2.4 Impressões de conteúdo sem depender da APP_KEY

**Novo `FingerprintKeyring`**
- Chaves **próprias e versionadas** em `ESOCIAL_FINGERPRINT_KEYS="k2:base64,k1:base64"`; a primeira é a atual.
- Sem configuração, usa uma chave derivada da KEK dos certificados, na versão `kek-<id>`.
- A impressão gravada passa a ser `{"v": versão, "sections": {…}}`, e a comparação usa **a mesma versão** da impressão preparada.

**Rotação e migração**
- **Rotação de chave:**
  - com a chave antiga ainda no chaveiro, nada muda;
  - **sem** a chave antiga, a impressão é **recalculada a partir do XML assinado guardado** (cifrado, conferido por hash) com a chave atual e regravada, com auditoria `fingerprint_rehashed`. A referência é sempre o XML assinado, então a rotação **nunca** gera divergência falsa.
- **Formato legado do PR 6** (chave da APP_KEY, sem versão): mesma recomputação, automática na conferência ou em lote com `sae:esocial-rehash-fingerprints`. O comando não altera XML, Id, situação nem histórico.

**Testado:** rotação da APP_KEY, k1 → k2 mantendo k1, retirada da k1 e migração do formato legado.

## 3. Interfaces implementadas

### 3.1 Acompanhamento do S-2220 (`AsoS2220Panel.vue`, mesmo drawer único)

**Envio ao eSocial (produção restrita)**
- **"Conferir antes de enviar"** mostra:
  - destino, servidor;
  - **credencial** (nome, CN, validade, uso próprio ou representação);
  - a lista de conferências com ícone e mensagem em linguagem comum: permissão, conta e empresa, ASO ativo, autorização e certificado, dados, XML armazenado, assinatura, conteúdo atualizado, situação do evento, ambiente, configuração e liberação da versão.
- O botão **"Transmitir (indisponível nesta versão)"** fica desativado, porque só habilita com todos os itens OK, o que nunca acontece nesta versão.
- Se habilitado no futuro, abre um diálogo de confirmação com evento, destino e credencial. O servidor confere tudo de novo e, nesta versão, responde 403, 409 ou 423 sem enviar.

**Histórico de envios e consultas** (componente novo `EsocialOperationHistory.vue`)
- **Linha compacta:** operação e número, **origem** (selo tracejado para "Simulação"; verde só para "Retorno do eSocial"), resultado, código e data.
- **Expandir** (botão com `aria-expanded`/`aria-controls`, região rotulada) mostra campos separados:
  - recibo, com **botão de copiar**; o oficial aparece em verde e o fictício riscado, rotulado "Recibo fictício (simulação — não é oficial)";
  - protocolo, com botão de copiar, indicando quando é fictício;
  - códigos do lote e do evento;
  - descrição do retorno;
  - motivo em linguagem comum (ex.: "Transmissão desabilitada na configuração", "Falha de rede (curl_7)");
  - HTTP;
  - tempo estimado;
  - data de processamento;
  - assinatura do retorno;
  - `evtDupl`;
  - processo que iniciou;
  - início e fim;
  - **ocorrências** como lista ("Erro 1234: …" ou "Advertência …", com a localização).
- **Responsivo:** grade com cabeçalho no desktop (tabela compacta) e cartões expansíveis no celular. A cópia é anunciada para leitores de tela.

**Também na seção**
- **Origem do resultado:** "Retorno oficial do eSocial", "Resultado de fluxo simulado (não oficial)" ou "Nenhum retorno oficial".
- **Recibo oficial no evento:** só aparece com `result_source=official`.
- **Novas situações:** `invalidated` (ASO cancelado) e `aso_cancelled`.

### 3.2 Histórico de ASOs (`AsoCompanyPage.vue`)

**Menu de ações por ASO** (componente novo `AsoRowActions.vue`)
- Botão "⋯" ao lado do **Completar**, que foi mantido.
- Itens: "Completar S-2220" e **"Cancelar ASO"**. Quando não é permitido, o item fica desativado com o motivo, por exemplo "O evento… foi aceito…".
- Teclado: setas, Esc devolve o foco, clique fora fecha. Funciona no desktop e no celular.

**Diálogo de cancelamento** (`ConfirmDialog`, mesma pilha de camadas do PR 4)
- identificação do ASO;
- aviso de cancelamento lógico;
- **justificativa obrigatória** (10 a 500 caracteres);
- ASO declarado no portal: **caixa de reconhecimento obrigatória** ("cancelar no S.A.E NÃO exclui nem comprova a inexistência do evento oficial");
- estado de carregamento, erro do servidor e mensagem de sucesso.

**Depois do cancelamento**
- Recarrega o histórico do vínculo e a listagem de colaboradores (indicadores recalculados no servidor).
- **"Ver ASOs cancelados"** lista: tipo e data, data e hora do cancelamento, responsável, justificativa, aviso de declaração no portal e eventos (Id, situação anterior → posterior).

## 4. Permissões e bloqueios

| Ação | Quem pode (padrão) |
|---|---|
| Ver acompanhamento e simular (local) | Membros da conta |
| Preparar e substituir preparação | `owner`, `admin`, `member` (`esocial.permissions.prepare`) |
| **Cancelar ASO** | `owner`, `admin` (`esocial.permissions.cancel_aso`) |
| **Transmitir** | **ninguém** (`transmit: []`) |
| **Consultar o eSocial** | **ninguém** (`query_official: []`) |
| Processos internos | **nenhum** (`system.transmit: []`, `system.query_official: []`) |

**Bloqueios em camadas para o envio real**
1. permissão;
2. conferência pré-envio:
   - conta e empresa;
   - ASO ativo;
   - credencial igual à da assinatura;
   - prontidão;
   - XML íntegro;
   - assinatura válida;
   - conteúdo atualizado;
   - situação enviável (`unknown` exige conciliação);
   - ambiente (produção bloqueada);
   - configuração completa;
3. **trava da versão** no código;
4. gate do transporte;
5. o `CurlSoapTransport` só aceita endpoints oficiais e TLS verificado.

A ação de envio **nunca** chama o serviço de transmissão nesta versão.

**Consulta periódica** (`ProcessingPollSchedule`, comando `sae:esocial-poll-processing`, **não agendado** em `routes/console.php`)
- **Só eventos com recepção confirmada** (`received`/`processing`) e protocolo. Nunca consulta aceitos ou rejeitados; **nunca `unknown`** (sem reenvio automático).
- **Frequência:**
  - 1ª consulta 120 s após a recepção;
  - em processamento: `tempoEstimadoConclusao`, limitado a 60–3600 s;
  - falhas: backoff exponencial até 3600 s;
  - **máximo de 20 consultas** por evento; depois disso, intervenção (`poll_limit`).
- Histórico e auditoria preservados.
- Executa como `scheduler:processing-poll`, **sem autorização** nesta versão.

**Retornos oficiais**
- O `ReturnSignatureVerifier` confere a XMLDSig do `RetornoEvento`:
  - posição;
  - algoritmos;
  - referência `""` ou `#Id`;
  - transformações;
  - digest;
  - valor da assinatura com o certificado embutido.
- **Resposta de rede aceita sem assinatura válida** → `invalid_response` (`return_signature_missing` ou `_invalid`) e intervenção. **Nunca vira aceito.**
- Pendência: a cadeia ICP-Brasil e a identidade do signatário (Serpro/eSocial) **não** são validadas.
- **Ajuste técnico:** os retornos deixaram de ser copiados com `importNode`, que alterava namespaces e quebraria a assinatura. Agora são re-serializados exatamente como chegaram.

## 5. Cancelamento lógico de ASOs

### 5.1 Investigação e decisão
- **Relações de `asos`:** exames (`aso_exams`), eventos (`esocial_events.aso_id`) e auditoria.
- **Consultas que leem ASOs:** listagem do vínculo, `AsoMonitoringService` (vencimentos, pendências e indicadores, inclusive o resumo diário), prontidão e assinatura, importação de planilha e rotas `{aso}`.
- **Não há SQL cru sobre `asos`.**
- **Decisão: `SoftDeletes` com a coluna `cancelled_at`** (`Aso::DELETED_AT`). Com isso, **todas** as consultas e a vinculação de rotas ignoram cancelados por padrão, sem mexer em cada filtro.
- **Não há exclusão física:** o código nunca chama `delete`/`forceDelete`; o cancelamento é feito só pelo `AsoCancellationService`, sem cascata.

### 5.2 Migrations e modelos

| Migration | Conteúdo |
|---|---|
| `2026_12_05_100001_add_operation_fields_to_esocial_tables` | `esocial_events`: `next_query_at` (índice `idx_es_events_poll`), `invalidated_at`, `invalidation_reason`. Tentativas e consultas: `system_process`. Consultas: `return_signature` |
| `2026_12_05_100002_add_cancellation_to_asos_table` | `asos`: `cancelled_at` (índice `idx_asos_tenant_cancelled`), `cancelled_by` (FK `fk_asos_cancelled_by`), `cancellation_reason`, `cancellation_snapshot` (situação anterior, eventos, regra, reconhecimento do portal) |

- **Só colunas novas e anuláveis.** Nenhum ASO existente é alterado.
- Rollback das duas testado em `sae_testing`.

**Modelos**
- **`Aso`:** `SoftDeletes` (`cancelled_at`), `cancelledBy`, `esocialEvents`, `isCancelled()`; dados do cancelamento ocultos nas listagens comuns.
- **`EsocialEvent`:** situação `invalidated` (final) e `BLOCKS_ASO_CANCELLATION`.

### 5.3 Endpoints

| Método | Rota | Observação |
|---|---|---|
| POST | `/api/v1/managed-companies/{mc}/employment-links/{link}/asos/{aso}/cancel` | `reason` (10–500, obrigatória), `acknowledge_portal_declaration`; `withTrashed` para idempotência; throttle 20/min |
| GET | `/api/v1/managed-companies/{mc}/employment-links/{link}/asos/cancelled` | Histórico de cancelados do vínculo |
| GET | `…/asos` (existente) | Cada ASO traz `cancellation` (`allowed`, `code`, `message`, `requires_portal_acknowledgement`) |

### 5.4 Regras de bloqueio

| Situação | Resultado |
|---|---|
| Sem evento, ou só rejeitado, substituído ou invalidado | Cancelamento permitido (`simple`) |
| Evento `prepared` ou `send_failed` (nunca recebido) | Permitido: a preparação vira **`invalidated`** na mesma transação. XML cifrado, Id, hash e histórico preservados (`invalidates_preparation`) |
| `sending` / `received` / `processing` | **Bloqueado** (`event_sending`, `event_received`) |
| `accepted` | **Bloqueado** (`event_accepted`): exclusão oficial (S-3000) é fluxo futuro |
| `unknown` | **Bloqueado** (`event_unknown`): conciliar antes |
| Declarado no portal (`esocial_submitted`) | Exige reconhecimento explícito; a declaração **não** é tratada como prova de nada e fica preservada |
| Já cancelado | Idempotente: 200 com `already_cancelled: true`, sem nova auditoria |
| Outra conta | 404 · sem papel → 403 · justificativa curta → 422 |

**Outras regras**
- **Nenhum evento de ASO cancelado pode ser transmitido:** o `transmit()` relê o ASO (também sob a trava do evento), a conferência pré-envio marca "ASO ativo" e as rotas do ASO cancelado deixam de existir.
- **Concorrência:**
  - o cancelamento trava o ASO e depois os eventos;
  - a preparação trava o ASO antes de gravar e recusa ASO cancelado (descartando o arquivo);
  - um envio já reivindicado (`sending`) impede o cancelamento.
- **Auditoria `aso.cancelled`:** regra, eventos e eventos invalidados. **A justificativa não vai para a auditoria comum**, porque texto livre pode conter dado clínico; ela fica no próprio ASO.

### 5.5 Mudanças nos cálculos de acompanhamento
- **Monitoramento e alertas** (`AsoMonitoringService` e o resumo diário que o usa): usam só ASOs ativos, então o vencimento volta a ser o do ASO ativo mais recente (testado: o cancelamento de um ASO vencido zera o "vencido").
- **Listagem do vínculo:** ignora cancelados.
- **Importação de planilha:** considera os cancelados (`withTrashed`) na detecção de duplicidade, para **nunca recriar silenciosamente** um ASO cancelado.

### 5.6 Restauração (proposta futura, não implementada)
Fluxo próprio, restrito a gestores:
- justificativa;
- conferência de duplicidade com ASOs ativos;
- auditoria;
- os eventos invalidados **não** são reativados: uma nova preparação gera novo Id.

## 6. Testes e resultados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite) | **OK — 274 testes, 1.628 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 274 testes, 1.628 asserções** |
| `migrate:rollback --step=2` + `migrate` (só `sae_testing`) | OK |
| `npm run test:unit` | **OK — 9 testes** |
| `npx vite build` (saída na pasta temporária) | OK |

**Novos (18 testes)**
- `S2220OperationControlTest` (11);
- `AsoCancellationTest` (7).

**Ajustados para as regras novas**
- PR 5 e PR 6: contextos explícitos, job sem usuário, formato versionado da impressão, aceite em fluxo simulado não é oficial.
- Frontend: +1 teste (origem, motivos, detalhes do histórico).

| Pedido | Cobertura |
|---|---|
| Permissões e execução sem usuário | Processos não listados, usuário sem papel, comandos de conciliação e de consulta periódica, job sem usuário |
| Alteração futura das flags | Flags ligadas sem permissão → `not_permitted`; com papel → 423 `release_locked`; zero tentativas |
| Origem de resultados | As 5 origens; gate → bloqueio local; conexão → sem resposta; resposta válida → retorno do eSocial (transporte externo **em memória**) |
| Recibo oficial × simulado | Fluxo simulado → `simulated_flow`, `receipt_official=false`; rede com assinatura válida → oficial; sem assinatura ou adulterado → não aceito |
| Segurança do transporte e retorno | Assinatura XMLDSig do retorno (válida, ausente, adulterada); conferência pré-envio sem XML, CPF ou chave |
| Rollback da substituição | Falha após o INSERT (evento antigo intacto, arquivo descartado, sem auditoria); transação externa desfeita; segunda substituição recusada; varredura só remove não referenciados |
| Rotação de chave | APP_KEY; k1 → k2; retirada da k1; formato legado e comando de migração |
| Envio sem autorização | Usuário e processo; endpoint 403 |
| Estado `unknown` | Não entra na agenda; conciliação negada sem autorização; cancelamento bloqueado |
| Evento desatualizado | Item "Conteúdo atualizado" falha na conferência |
| Concorrência | Envio reivindicado × cancelamento; cancelamento × preparação; substituições concorrentes |
| Agenda de consultas | Atraso inicial, `tempoEstimadoConclusao`, limite → intervenção, aceitos e `unknown` excluídos |
| Cancelamento | Simples (com recálculo do monitoramento e histórico), preparação invalidada (XML preservado, envio recusado, rotas 404), bloqueios recebido/processando/aceito/desconhecido/em envio, declaração no portal, outra conta, idempotência, permissão, justificativa |

## 7. Checklist manual no navegador

**Acompanhamento**
- [ ] ASO com evento preparado → "Conferir antes de enviar": destino, servidor, credencial e itens com ✓/⊘; "Permissão", "Comunicação habilitada" e "Liberação desta versão" pendentes; botão "Transmitir (indisponível nesta versão)" desativado.
- [ ] Na aba Rede: só `transmission-check` (GET); nenhuma chamada a `*.esocial.gov.br`.
- [ ] "Simular envio" e "Simular consulta": linhas novas com selo tracejado "Simulação".
- [ ] Expandir uma linha (mouse e teclado): recibo fictício riscado, protocolo e ocorrências em lista. "Copiar" copia e o leitor de tela anuncia "copiado".
- [ ] Celular: cartões expansíveis legíveis, sem estouro horizontal. Light e dark.

**Cancelamento de ASO**
- [ ] Histórico do vínculo: "⋯" abre o menu; setas, Esc e clique fora funcionam; "Completar" continua igual.
- [ ] "Cancelar ASO" sem evento: justificativa < 10 caracteres não confirma; com justificativa → sucesso, o ASO sai da lista e os indicadores da página atualizam.
- [ ] "Ver ASOs cancelados": data, responsável, justificativa.
- [ ] ASO com evento preparado: aviso de que a preparação será invalidada; depois, em cancelados, aparece "prepared → invalidated".
- [ ] ASO declarado no portal: caixa de reconhecimento obrigatória.
- [ ] Forçar um evento "recebido" ou "aceito" (no banco de desenvolvimento, com backup): o item "Cancelar ASO" fica desativado com o motivo.
- [ ] Esc com o diálogo aberto fecha só o diálogo; o drawer permanece.

## 8. Comandos novos ou alterados

```bash
cd backend
php artisan migrate                                   # 2 migrations aditivas do PR 7 (backup antes)
php artisan config:clear
php artisan sae:esocial-rehash-fingerprints --dry-run # quantas impressões estão no formato legado do PR 6
php artisan sae:esocial-rehash-fingerprints           # migra para a chave atual (não altera XML/Id/situação)
php artisan sae:esocial-sweep-orphans --dry-run       # arquivos cifrados sem registro (mais antigos que 60 min)
php artisan sae:esocial-sweep-orphans --older-than=60
php artisan sae:esocial-poll-processing               # NÃO agendado; nesta versão: "Negados (processo sem autorização)"
php artisan sae:esocial-reconcile                     # alterado: processo cli:esocial-reconcile, negado para consultar
```

**Configuração**
- **`ESOCIAL_FINGERPRINT_KEYS`** (opcional; recomendado antes da produção): gerar 32 bytes aleatórios em base64, por exemplo `k1:<base64>`. Ao rotacionar, colocar a nova chave na frente e manter a antiga até rodar `sae:esocial-rehash-fingerprints`.
- **Novas chaves em `config/esocial.php`:**
  - `permissions.cancel_aso`;
  - `permissions.system.*`;
  - `fingerprint.keys`;
  - `polling.*`;
  - `returns.require_signature`.

## 9. Riscos antes da produção restrita

1. **Assinatura do retorno:** a cadeia ICP-Brasil, a LCR e a identidade do signatário (Serpro/eSocial) **não** são validadas; também não confirmei, com retorno real, o algoritmo e a referência usados pelo eSocial. A regra "sem assinatura válida não é aceito" pode precisar de ajuste depois do primeiro retorno real da produção restrita.
2. **Liberar o envio exige, em conjunto:**
   - autorização explícita;
   - papéis em `permissions.transmit` e `query_official`;
   - processos em `permissions.system.*` (se houver agendamento);
   - flags e cadeia ICP-Brasil;
   - **alteração revisada de `REAL_TRANSMISSION_RELEASED`**.
3. **Agendamento:** decidir se `sae:esocial-poll-processing` entra em `routes/console.php` (com `withoutOverlapping`) e calibrar intervalos para não caracterizar uso indevido.
4. **Callback de rollback externo:** o `afterRollBack` do Laravel só vale para a transação em que foi registrado. A **varredura** é a garantia final e deve ser agendada (ex.: diária).
5. **Justificativa do cancelamento:** fica em texto claro no ASO, como o restante dos dados do ASO, e fora da auditoria comum. Avaliar cifragem se houver exigência.
6. **Importação de planilha:** um ASO cancelado bloqueia a reimportação do mesmo tipo e data, de propósito. Para relançar, use o cadastro manual.
7. **ASOs aceitos pelo governo:** só podem ser corrigidos por retificação ou exclusão oficial (S-3000), fluxos não implementados.
8. **Pendências anteriores:** ESLint (`vue-eslint-parser`), testes de componente Vue montado (sem `@vue/test-utils`/`jsdom`), validação manual no navegador.

## 10. Diff para revisão

Os PRs 4, 5 e 6 continuam **sem commit**. Os zips na raiz não foram tocados.

**Exclusivos do PR 7**
- **Backend — novos:**
  - `app/Services/Esocial/OperationContext.php`;
  - `app/Services/Esocial/Transmission/{OperationOrigin,FingerprintKeyring,ReturnSignatureVerifier,TransmissionPreflight,ProcessingPollSchedule}.php`;
  - `app/Services/{AsoCancellationService,AsoCancellationRefused}.php`, `app/Http/Controllers/Api/AsoCancellationController.php`;
  - `app/Console/Commands/{PollEsocialProcessing,SweepEsocialOrphanFiles,RehashEsocialFingerprints}Command.php`;
  - migrations `2026_12_05_10000{1,2}_*`;
  - testes `tests/Feature/Esocial/Transmission/S2220OperationControlTest.php` e `tests/Feature/Aso/AsoCancellationTest.php`.
- **Backend — alterados:**
  - `config/esocial.php`, `.env.example`, `routes/api.php`;
  - `app/Models/{Aso,EsocialEvent,EsocialTransmissionAttempt,EsocialStatusQuery}.php`;
  - `EsocialPermissions.php`;
  - `S2220TransmissionService.php`, `S2220ProcessingQueryService.php`, `ProcessingQueryEnvelope.php`, `EventContentIntegrity.php`, `S2220EventPreparer.php` (reescrito), `SignedEventStorage.php`, `EsocialReconciliationService.php`;
  - `TransmitEsocialEventJob.php`, `ReconcileEsocialEventsCommand.php`;
  - `EsocialEventController.php`, `AsoOperationsController.php`, `AsoSpreadsheetImport{Controller,Service}.php`;
  - testes do PR 5 e do PR 6 (contextos e asserções de origem).
- **Frontend:**
  - novos `components/{EsocialOperationHistory,AsoRowActions}.vue`;
  - alterados `components/AsoS2220Panel.vue`, `pages/AsoCompanyPage.vue`, `services/asoOperations.service.js`, `utils/s2220Tracking.js`, `tests/unit/s2220Tracking.test.mjs`.

```bash
git status --short --untracked-files=all
git diff -- backend/app backend/config backend/routes app/src
```
