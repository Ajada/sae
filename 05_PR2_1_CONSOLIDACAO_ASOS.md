# PR 2.1 — Consolidação e validação operacional do módulo de ASOs (S.A.E)

Branch: `feat/mvp`. Sem commit, push, merge ou deploy. Nenhuma migration foi executada no banco de desenvolvimento:
migrations e testes MySQL rodaram **somente** no banco isolado `sae_testing`.
Nada é transmitido ao eSocial nesta etapa (não há código de transmissão).

## 1. Arquivos alterados neste PR 2.1

**Frontend**
| Arquivo | Mudança |
|---|---|
| `app/src/modules/managed-companies/pages/AsoCompanyPage.vue` | Drawer único com duas visões; padrão `esocial_submitted: false` (também após salvar); selo "Declarado no portal"; cartões no celular; foco, Esc, scroll e feedback |
| `app/src/modules/managed-companies/components/AsoS2220Panel.vue` | **Novo.** Visão "Dados do S-2220" dentro do drawer de ASOs (substitui o drawer sobreposto) |
| `app/src/modules/managed-companies/components/AsoS2220Drawer.vue` | **Removido** (criado no PR 2, nunca commitado; substituído pelo painel) |

**Backend**
| Arquivo | Mudança |
|---|---|
| `app/Http/Controllers/Api/AsoOperationsController.php` | Listagem: exames carregados antecipadamente, vínculo/empresa reaproveitados, códigos da Tabela 27 pré-carregados; relações não vazam na resposta |
| `app/Services/Esocial/S2220/AsoS2220InputBuilder.php` | Cache por requisição das consultas às Tabelas 27 e 01 |
| `app/Services/Esocial/S2220/AsoS2220ReadinessService.php` | `evaluate(..., checkXml)`: listagem sem a etapa XSD; detalhe continua validando o XSD |
| `scripts/prepare-mysql-testing-db.php` | **Novo.** Cria o banco isolado de testes (só `CREATE DATABASE IF NOT EXISTS`, com travas de nome) |
| `tests/Feature/Esocial/AsoListingPerformanceTest.php` | **Novo.** Regressão de consultas e do formato da resposta |
| `tests/Feature/Esocial/AsoConsolidationTest.php` | **Novo.** ASO importado, padrão da API, XSD no detalhe, erros 422 por índice, reversão do enum, seeder idempotente |

**Documento:** `05_PR2_1_CONSOLIDACAO_ASOS.md`.

## 2. Correções implementadas

### 2.1 Status inicial do ASO
- O formulário "Novo lançamento" agora começa em **"Não transmitido"** (`esocial_submitted: false`) e volta a esse valor depois de salvar (`defaultAsoForm()`).
- A opção manual passou a se chamar **"Já lançado no portal (declaração manual)"**. Ao escolhê-la, aparece o aviso de que o S.A.E não gerará S-2220 para esse ASO, para evitar duplicidade.
- **Diferenciação visual:**
  - `true` → selo tracejado **"Declarado no portal"**, com a dica "Informado manualmente pelo operador. Não é confirmação de transmissão pelo S.A.E.";
  - `false` → "Não transmitido";
  - `null` (ASO importado) → **"Não informado"**. Antes, esses ASOs apareciam erroneamente como "Não transmitido".
- A confirmação oficial (transmissão pelo S.A.E com recibo) ainda não existe e terá campo próprio. A legenda da tabela explica essa diferença.
- **Nenhum registro histórico foi alterado.** A API continua exigindo `esocial_submitted` explícito (teste `test_new_aso_defaults_are_not_declared_as_submitted_by_the_api`).

### 2.2 Experiência única para ASOs
- **Um drawer só.** A complementação do S-2220 passou a ser uma segunda visão dentro do drawer de ASOs, sem outro drawer sobreposto. O cabeçalho (colaborador e CPF) se mantém e o botão **Voltar** retorna ao histórico.
- **Histórico por vínculo preservado:** seleção de vínculo, histórico e novo lançamento continuam iguais.
- **Celular:** o histórico vira cartões (a tabela segue em telas largas). Os campos usam fonte de 16 px para evitar zoom automático no iOS, os botões têm área mínima de 40 px e a barra "Salvar" fica fixa no rodapé do painel.
- **Foco:**
  - ao abrir, vai para o título;
  - no painel S-2220, vai para "Dados do S-2220";
  - ao voltar, retorna ao botão "Completar" do ASO;
  - ao fechar, retorna ao botão que abriu o drawer.
- **Teclado:** Esc volta do painel para o histórico, ou fecha o drawer.
- **Scroll:** a página de fundo fica bloqueada enquanto o drawer está aberto; ao trocar de visão, o painel volta ao topo.
- **Fechamento seguro:** com alterações não salvas, Voltar, Esc, o X e o clique fora pedem confirmação.
- **Feedback:**
  - "Alterações não salvas" e "Salvando...";
  - o botão Salvar fica desativado sem alterações;
  - mensagem de sucesso temporária ("Nenhuma informação foi enviada ao eSocial");
  - depois de registrar um ASO, o botão **"Completar S-2220"** leva direto à complementação.
- **Pendências em linguagem simples:**
  - título "N itens pendentes" / "Pronto" / "Bloqueado";
  - pendências agrupadas por onde corrigir ("Neste ASO", "Cadastro do vínculo — Empresas › Equipe…", "Cadastro da empresa — Empresas › Editar…");
  - marcação "Falta" / "Corrigir";
  - detalhes técnicos e verificações do eSocial ficam recolhidos.
- A remoção de um exame já salvo pede confirmação e avisa que ele fica no histórico (exclusão lógica).

### 2.3 Erros 422
- O painel mostra um resumo ("Alguns campos precisam de correção…") e o **erro em cada campo**, inclusive por exame (`exams.N.campo`): borda e mensagem no exame correspondente.
- 404 e falhas de rede têm mensagens próprias.
- No registro de ASO, os erros 422 são prefixados com "Verifique os campos:".
- O backend devolve os erros indexados por exame e não grava nada quando a validação falha (teste `test_validation_errors_are_keyed_by_exam_index_for_the_interface`).

### 2.4 Desempenho da prontidão na listagem
Medição com 30 ASOs completos (uma página), SQLite em memória:

| Situação | Consultas | Tempo |
|---|---|---|
| PR 2 (original) | 188 | ~300–350 ms |
| Após eliminar consultas repetidas | 12 | ~300 ms |
| Após omitir a etapa XSD na listagem | **12** | **~60 ms** |

**Diagnóstico:**
- As consultas vinham de relações recarregadas por ASO e de consultas repetidas às tabelas de referência.
- O tempo vinha da geração de teste do XML com validação XSD a cada ASO (~10 ms cada; o `tipos.xsd` tem ~4.800 linhas e é recompilado em cada validação).

**Decisão:**
- O selo da listagem usa as camadas de cadastro e de leiaute (`xml_checked: false`).
- O painel de detalhe e qualquer geração futura **sempre** validam o XSD.
- O teste `AsoListingPerformanceTest` garante no máximo 15 consultas e o formato da resposta.

## 3. Impactos na interface

- Não há página nova. O fluxo de "Empresas" fica igual, salvo o que já veio no PR 2.
- A coluna "eSocial" passou a se chamar **"Situação declarada"**. A coluna "S-2220", **"Dados S-2220"**. O botão "Dados S-2220", **"Completar"**.
- A coluna "Realizado" passou a se chamar **"Data do ASO"**, e o campo do formulário, **"Data do ASO \*"**. O dado é o mesmo, `performed_at`; ver a decisão na seção 5.
- O drawer separado "S-2220 · Dados complementares" deixou de existir.

## 4. Testes executados e resultados

| Comando | Banco | Resultado |
|---|---|---|
| `php vendor/bin/phpunit` | SQLite em memória | **OK — 142 testes, 537 asserções** |
| `php scripts/prepare-mysql-testing-db.php` | cria `sae_testing` (MariaDB 10.4.32 local, porta do `.env`) | OK; nome não terminado em `_testing` → recusado (exit 1) |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` | **MariaDB isolado** | **OK — 142 testes, 537 asserções** |
| `migrate:rollback --step=6` + `migrate` | só `sae_testing` (alvo conferido antes) | OK. `exam_type` com `monitoracao_pontual`; 22 migrations aplicadas |
| `npx vite build --outDir <pasta temporária>` | — | OK (só os avisos de CSS `@theme`, que já existiam) |

**Testes novos (8):**
- `AsoListingPerformanceTest` (2);
- `AsoConsolidationTest` (6): ASO importado acessível e editável sem perder a situação desconhecida, padrão exigido pela API, XSD no detalhe, 422 por índice, reversão do enum recusada, seeder idempotente que não apaga registros locais.

**Conferência das migrations e do seeder**
- Testadas em SQLite e MariaDB, com `up`, `down` e `up` de novo.
- O `down` do enum recusa a reversão quando existe ASO de monitoração pontual.
- O seeder carrega 1.450 procedimentos e 47 categorias, inclusive as vigências (fim mais antigo: 31/12/2022). Pode ser rodado de novo sem duplicar e preserva códigos extras.

**Não executado**
- **Teste no navegador:** exigiria rodar as migrations no banco de desenvolvimento, o que depende da sua confirmação.
- **ESLint:** a dependência `vue-eslint-parser` continua ausente, problema anterior a este PR.

## 5. Decisão técnica: `performed_at` × data de emissão do ASO (`dtAso`)

**Evidência no código**
- `performed_at` é o único campo de data do ASO. A interface chamava de "Realizado em".
- A importação grava nele a data lida nas colunas de ASO da planilha ("ASO periódico" etc.).
- O monitoramento calcula vencimentos a partir dele.

**Leiaute:** `dtAso` é a "data de emissão do ASO", que deve ser ≥ admissão (exceto admissional) e ≤ hoje. Cada exame tem a própria data (`dtExm` ≤ `dtAso`).

**Decisão provisória: manter `performed_at` como `dtAso`, sem alterar o modelo.**
- Na prática da NR-07, o ASO é emitido ao fim da avaliação clínica, e os exames complementares anteriores já têm data própria (`dtExm`). Por isso "data do ASO" e "data de emissão" coincidem no uso atual.
- A interface passou a chamar o campo de **"Data do ASO"**, sem ambiguidade.
- **Gatilho para revisar:** se a consultoria registrar ASOs emitidos em data diferente da avaliação clínica, por exemplo um ASO reemitido, criar `issued_at` anulável, usar `issued_at ?? performed_at` como `dtAso` e manter `performed_at` para os vencimentos.
- **Precisa da confirmação** do responsável técnico ou do médico coordenador.

## 6. Pendências identificadas

1. **Banco de desenvolvimento:** rodar `php artisan migrate` e `php artisan db:seed --class=EsocialReferenceTablesSeeder` (com backup antes), depois seguir o checklist abaixo no navegador.
2. **ESLint:** instalar ou corrigir a dependência `vue-eslint-parser` (`app/node_modules`).
3. **Data do ASO:** confirmar a decisão da seção 5.
4. **Duplicação no frontend:** a lista de UFs está repetida em `AsoS2220Panel.vue` e `ManagedCompanyDrawer.vue` (pequena duplicação, mantida para não criar um utilitário novo agora).
5. **Banco `sae_testing`:** permanece no servidor local, com o schema de teste e sem dados (os testes usam transações). Pode ser recriado pelo script a qualquer momento.
6. **Arquivos de terceiros na raiz:** `alteracoes-front-managed-companies.zip` e `backend-altaracoes.zip` não foram criados nem lidos pelo agente. Atenção para não commitá-los por engano.
7. **Commits:** os PRs 1, 2 e 2.1 continuam sem commit. Sugiro commitar em sequência para facilitar a revisão.

## 7. Diff para revisão

- 14 arquivos rastreados modificados no total (PRs 2 e 2.1): `git diff --stat` → +298/−49.
- **Exclusivos do PR 2.1:**
  - a reescrita de `AsoCompanyPage.vue`: drawer, status e cartões (a cópia anterior ficou na pasta temporária da sessão);
  - os ajustes em `AsoOperationsController@index`, `AsoS2220InputBuilder` e `AsoS2220ReadinessService`;
  - os arquivos novos `AsoS2220Panel.vue`, `scripts/prepare-mysql-testing-db.php` e os dois testes;
  - a remoção de `AsoS2220Drawer.vue`.

```bash
git diff -- app/src/modules/managed-companies/pages/AsoCompanyPage.vue backend/app/Http/Controllers/Api/AsoOperationsController.php
git status --short --untracked-files=all
```

## 8. Checklist de validação manual no navegador

Antes: aplicar as migrations e o seeder no banco de **desenvolvimento** (com backup), `php artisan serve` e `yarn dev`.

**Status inicial e diferenciação**
- [ ] Abrir ASOs › empresa › colaborador: o formulário "Novo lançamento" mostra "Não transmitido".
- [ ] Registrar um ASO sem mexer na situação: aparece "Não transmitido" no histórico e o formulário volta a "Não transmitido".
- [ ] Escolher "Já lançado no portal (declaração manual)": aparece o aviso amarelo. Depois de salvar, o selo **tracejado** "Declarado no portal" tem a dica explicativa.
- [ ] ASO importado de planilha aparece como "Não informado", não como "Não transmitido".

**Drawer único**
- [ ] "Completar" troca a visão dentro do mesmo drawer; o cabeçalho com nome e CPF permanece; não há segundo drawer.
- [ ] "Voltar" e Esc retornam ao histórico, e o foco volta ao botão "Completar" daquele ASO.
- [ ] Alterar um campo e tentar Voltar, Esc, X ou clicar fora: aparece a confirmação de descarte.
- [ ] Com o drawer aberto, a página de fundo não rola.
- [ ] Depois de "Registrar ASO", o botão "Completar S-2220" abre a complementação do ASO recém-criado.

**Complementação e prontidão**
- [ ] ASO antigo: o painel lista as pendências agrupadas ("Neste ASO", "Cadastro da empresa"…), e o selo mostra "N pendências".
- [ ] Preencher resultado, médico (nome, CRM, UF) e dois exames (ex.: `0281` com ordem "Inicial" e `0001`). Salvar mostra a mensagem de sucesso e o selo do histórico é atualizado ao voltar.
- [ ] Buscar "audiometria" no campo de procedimento: a lista mostra `0281` e a descrição aparece abaixo do campo.
- [ ] Digitar o código `0000` e salvar: o erro aparece no exame correspondente e nada é gravado.
- [ ] Remover um exame salvo: aparece a confirmação. Depois de salvar, ele some da lista (fica no banco com `deleted_at`).
- [ ] Preencher a natureza jurídica e o PCMSO em Empresas › Editar empresa. Ao reabrir o painel, as pendências de empresa somem e o status chega a "Pronto".
- [ ] Vínculo com matrícula de mais de 30 caracteres: alerta no painel e em Equipe. Corrigir pelo botão "Matrícula" elimina a pendência.

**Celular (≈ 375 px)**
- [ ] O histórico aparece em cartões, sem rolagem horizontal.
- [ ] A barra "Salvar" fica visível no rodapé do painel durante a rolagem.
- [ ] Os campos não dão zoom ao receber foco (iOS); os botões são fáceis de tocar.

**Segurança**
- [ ] Na aba Rede do navegador, nenhuma requisição sai para domínios do eSocial; só `/api/v1/...` do S.A.E.
- [ ] Trocar a empresa ativa ou tentar a URL de ASO de outra conta → 404/403.
