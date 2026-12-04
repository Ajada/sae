# PR 2 — Dados complementares para o S-2220 (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp` (base `06fb80a`). Sem commit, push, merge ou deploy. Nenhuma migration foi executada em banco real.
O PR 1 continua sem commit na árvore de trabalho; o PR 2 foi construído sobre ele (ver seção 7).

## 1. Resumo da implementação

O operador agora consegue, **dentro da gestão de ASOs que já existe**:
- complementar um ASO com resultado, médico emitente e **vários exames** (Tabela 27);
- ver um **indicador discreto de prontidão** do S-2220 em cada ASO do histórico;
- consultar as pendências, agrupadas por onde devem ser corrigidas: no ASO, no cadastro do vínculo ou no cadastro da empresa.

Nada é transmitido. A situação de lançamento (`esocial_submitted`, `receipt_number`) **nunca** é alterada.

**Backend**
- Tabelas oficiais **Tabela 27** (1.450 procedimentos) e **Tabela 01** (47 categorias), extraídas do Anexo I do leiaute S-1.3 (cons. até NT 08/2026), com seeder idempotente que nunca apaga registros.
- **Camada de transformação** `AsoS2220InputBuilder`: registros do banco → entrada do `S2220XmlGenerator` do PR 1.
  - Nunca inventa valores: dado ausente fica ausente.
  - Valida a coerência do tenant e a existência dos códigos nas tabelas oficiais.
  - Deriva `nrInsc` da natureza jurídica.
- **Serviço de prontidão** `AsoS2220ReadinessService`, em três camadas locais:
  1. cadastro do S.A.E;
  2. leiaute (`S2220InputMapper`);
  3. XSD (geração de teste + `evtMonit.xsd`).
  - Lista separada das verificações que dependem do eSocial (`remote_checks`, sempre "não verificado").
- **Endpoints novos:**
  - `GET` e `PUT /managed-companies/{mc}/employment-links/{link}/asos/{aso}/s2220`;
  - `GET /esocial/procedures`;
  - `GET /esocial/worker-categories`.
- **Monitoração pontual** (`tpExameOcup` = 4) aceita no registro de ASO.

**Frontend**: drawer de complementação reaproveitando o `BaseDrawer`, selo de prontidão no histórico de ASOs, seção eSocial no drawer de empresa e botão "Categoria" no histórico de vínculos.

## 2. Migrations e modelos

Todas **aditivas**: colunas novas são anuláveis, nada é removido e nenhum dado é reescrito.

| Migration | Efeito | Reversão (`down`) |
|---|---|---|
| `2026_12_04_000001_create_esocial_reference_tables` | Cria `esocial_procedures` (code char 4, único) e `esocial_worker_categories` (code char 3, único, vigência) — tabelas globais | Remove as duas tabelas |
| `2026_12_04_000002_add_monitoracao_pontual_to_asos_exam_type` | **Acrescenta** `monitoracao_pontual` ao final do enum `asos.exam_type` (MySQL: `ALTER ... MODIFY ENUM`; SQLite: `->change()`) | Volta ao enum anterior; **recusa** se houver ASO desse tipo |
| `2026_12_04_000003_add_s2220_fields_to_asos` | `aso_result`, `examining_physician_name`/`_crm`/`_uf` (anuláveis) | Remove as 4 colunas |
| `2026_12_04_000004_create_aso_exams_table` | `aso_exams` (uuid, company_id, aso_id, exam_date, procedure_code, observation, exam_order, result_indication, created_by, **soft delete**); FKs `restrict` com nomes curtos | Remove a tabela |
| `2026_12_04_000005_add_esocial_fields_to_managed_companies` | `legal_nature_code`, `pcmso_physician_name`/`_crm`/`_uf`/`_cpf` (anuláveis) | Remove as 5 colunas |
| `2026_12_04_000006_add_worker_category_to_employment_links` | `worker_category_code` (anulável) | Remove a coluna |

**Impacto em ASOs existentes**
- Nenhum valor muda. Os ASOs aparecem como "pendências" até serem complementados.
- A importação por planilha não muda: ela continua gravando os mesmos campos.

**Ordem de execução no ambiente real (manual, pelo responsável)**
1. `php artisan migrate` (sem `--force` em produção sem revisão).
2. `php artisan db:seed --class=EsocialReferenceTablesSeeder`.
- **Recomendação:** backup antes, por causa do `ALTER` do enum.

**Modelos**
- **Novos:** `AsoExam` (SoftDeletes, uuid), `EsocialProcedure`, `EsocialWorkerCategory`.
- **Alterados** (só fillable, casts e relações):
  - `Aso`: novos campos, constantes `EXAM_TYPES`, `managedCompany()`, `exams()`;
  - `ManagedCompany`: campos e `FULL_CNPJ_LEGAL_NATURES`;
  - `EmploymentLink`: `worker_category_code`.

## 3. Arquivos alterados

**Backend — modificados**
- `app/Http/Controllers/Api/AsoOperationsController.php`:
  - aceita `monitoracao_pontual`, com vencimento opcional para esse tipo;
  - a listagem ganha o campo novo `s2220` (resumo de prontidão); os campos existentes não mudam.
- `app/Http/Controllers/Api/CompanyTeamController.php` (`updateLink`):
  - `worker_category_code` validado na Tabela 01;
  - **unicidade da matrícula na correção** (antes, uma duplicata gerava erro 500 no índice único).
- `app/Http/Requests/StoreManagedCompanyRequest.php`, `UpdateManagedCompanyRequest.php`:
  - regras opcionais de natureza jurídica e médico do PCMSO (nome, CRM e UF informados juntos; CPF com dígitos verificadores).
- `app/Models/{Aso,ManagedCompany,EmploymentLink}.php`.
- `app/Services/AsoMonitoringService.php`: a monitoração pontual não define o vencimento periódico (**decisão para revisão**, ver seção 8).
- `routes/api.php`: 4 rotas novas, autenticadas e com contexto de conta.

**Backend — novos**
- **Controllers:** `AsoS2220DataController`, `EsocialReferenceController`.
- **Modelos:** `AsoExam`, `EsocialProcedure`, `EsocialWorkerCategory`.
- **Serviços:** `Services/Esocial/S2220/{AsoS2220Input,AsoS2220InputBuilder,AsoS2220ReadinessService}.php`.
- **Dados:** `database/data/esocial/{tabela_27_procedimentos.csv,tabela_01_categorias.csv,README.md}`, `database/seeders/EsocialReferenceTablesSeeder.php`, as 6 migrations.
- **Testes:**
  - `tests/Concerns/CompletesS2220Data.php`;
  - `tests/Feature/Esocial/{AsoS2220ReadinessTest,AsoS2220InputBuilderTest}.php`;
  - `tests/Feature/Tenancy/AsoS2220TenantIsolationTest.php`.

**Arquivos do PR 1 tocados pelo PR 2**
- `app/Services/Esocial/S2220/Enums/TipoExameOcupacional.php`: mapeia `monitoracao_pontual`.
- `config/esocial.php`: `environment` fixo em 2 (produção restrita).

**Frontend — modificados**
- `pages/AsoCompanyPage.vue`: coluna "S-2220" com selo, botão "Dados S-2220", opção "Monitoração pontual" com vencimento opcional.
- `components/ManagedCompanyDrawer.vue`: seção "Dados para o eSocial (S-2220)".
- `components/TeamLinkHistory.vue`, `pages/CompanyTeamPage.vue`: botão "Categoria"; aviso de matrícula com mais de 30 caracteres.
- `services/asoOperations.service.js`: `asoS2220Service`, `esocialReferenceService`.

**Frontend — novos:** `components/AsoS2220Drawer.vue`, `components/S2220ReadinessBadge.vue`.

## 4. Alterações na interface

1. **ASOs › empresa › colaborador** (drawer que já existia):
   - o histórico ganha a coluna **S-2220** com selo discreto (`Pronto` / `N pendências` / `Bloqueado`) e o botão **Dados S-2220**.
2. **Drawer "S-2220 · Dados complementares"**, sobreposto ao existente:
   - painel de prontidão com pendências agrupadas ("Neste ASO", "Cadastro do vínculo", "Cadastro da empresa") e bloqueios;
   - verificações remotas recolhíveis;
   - resumo do vínculo e da empresa: matrícula com alerta acima de 30 caracteres, categoria, natureza jurídica, responsável pelo PCMSO;
   - resultado e médico emitente;
   - lista de exames, com inclusão e remoção, busca na Tabela 27 por código ou nome e pendências mostradas por exame.
3. **Novo lançamento de ASO:** opção "Monitoração pontual", com vencimento opcional.
4. **Empresas › Editar empresa:**
   - natureza jurídica, com dica de CNPJ base ou completo;
   - médico responsável pelo PCMSO (nome, CRM, UF, CPF opcional).
5. **Empresas › Equipe › vínculo:**
   - botão **Categoria** (Tabela 01);
   - aviso de matrícula incompatível;
   - a correção de matrícula usa o botão "Matrícula", que já existia (PATCH auditado).

Não foi criada nenhuma página nova. Os dados cadastrais (vínculo e empresa) continuam no menu Empresas; os dados do exame, no menu ASOs.

## 5. Resultado dos testes

`php vendor/bin/phpunit` (SQLite em memória, protegido pela trava do PR 0) → **OK (134 testes, 489 asserções)**.
São 34 testes novos neste PR: 23 de dados e prontidão, 3 de transformação e 8 de isolamento.

| Cenário pedido | Testes |
|---|---|
| ASO antigo sem dados complementares | `test_legacy_aso_without_complementary_data_is_incomplete_and_untouched` (registro idêntico após a consulta), `test_missing_data_is_never_filled_with_invented_values` |
| ASO com dados suficientes | `test_complete_aso_is_ready_and_generates_xsd_valid_xml` |
| Exames múltiplos | `test_multiple_exams_are_saved_and_reflected_in_readiness`, `test_conditional_exam_rules_are_reported_per_exam`, `test_removed_exams_are_soft_deleted_not_erased` |
| Código de procedimento inválido | `test_invalid_procedure_code_is_rejected_on_save` (`12A4`, `123`, `0000` → 422), `test_unknown_code_already_stored_is_reported_by_readiness`, `test_duplicate_exam_in_payload_is_rejected` |
| Matrícula incompatível | `test_registration_longer_than_30_is_flagged_and_never_modified_silently`, `test_registration_is_corrected_through_existing_link_endpoint`, `test_registration_correction_cannot_duplicate_another_link` |
| Isolamento entre assinantes | `AsoS2220TenantIsolationTest` (leitura, escrita, cabeçalho de outra conta, tabelas de referência exigem login) |
| Alterar ASO de outra empresa | mistura de empresa, vínculo e ASO de contas diferentes → 404 e nada alterado; ASO de outro vínculo da mesma conta → 404 |
| Transformação banco → gerador | `AsoS2220InputBuilderTest` (mapeamento campo a campo, ordem dos exames, aceitação pelo mapper do PR 1, bloqueio por tenant incoerente) |
| Extras | empregador com CNPJ completo e base, categoria, PCMSO parcial, ASO declarado como lançado → bloqueado com a flag intacta, auditoria sem dados clínicos, tabela 27 ausente → bloqueio, monitoração pontual |

**Frontend**
- `vite build` (saída na pasta temporária) concluído sem erros. Os avisos de CSS `@theme` já existiam.
- O ESLint do projeto **não roda**: falta a dependência `vue-eslint-parser` no `node_modules`, problema anterior a este PR.
- **A interface não foi testada no navegador:** o MySQL local estava inacessível e não executei migrations em banco real.

## 6. Critérios de prontidão

O status é `ready` somente se **todas** as condições locais forem atendidas.

**Bloqueios** (`blocked`, independem de preenchimento)
- ASO, vínculo, colaborador e empresa de contextos diferentes (`tenant_mismatch`).
- ASO registrado como já lançado no eSocial (`declared_as_submitted`): o S.A.E não gera um novo envio e não mexe na flag.
- Tabela 27 não carregada (`reference_table_missing`) ou XSD ausente (`xsd_missing`).

**Pendências** (`incomplete`: `missing` = ausente, `invalid` = inválido)

| Origem | Critério | Onde corrigir |
|---|---|---|
| S.A.E | Natureza jurídica (4 dígitos). Define o `nrInsc`: CNPJ completo para 1015, 1040, 1074 e 1163; base de 8 posições para as demais | Empresa |
| S.A.E | Código de procedimento existente na Tabela 27; categoria existente na Tabela 01 | ASO / vínculo |
| Leiaute | CPF válido; matrícula de 1 a 30 caracteres **ou** categoria (exclusivos) | Vínculo |
| Leiaute | Tipo de exame (0, 1, 2, 3, 4, 9); data do ASO não futura e ≥ admissão (exceto admissional) | ASO / vínculo |
| Leiaute | De 1 a 99 exames; data do exame ≤ data do ASO; sem repetir data + procedimento; `obsProc` para 0583, 0998, 0999, 1128, 1230, 1992–1999, 9999; `ordExame` para 0281 | ASO |
| Leiaute | Médico emitente: nome (2–70), CRM (1–10) e UF | ASO |
| Leiaute | Responsável pelo PCMSO (opcional): se algum dado foi informado, nome, CRM e UF são exigidos; CPF válido | Empresa |
| XSD | Geração de teste validada no `evtMonit.xsd` (modo pré-assinatura) | Sistema |

**Verificações que dependem do eSocial** (sempre "não verificado"):
- S-1000 aceito e `nrInsc` igual ao do S-1000;
- vínculo S-2200/S-2300 com a mesma matrícula ou categoria;
- início da obrigatoriedade;
- ordem do admissional;
- prazos, eventos extemporâneos e CAT com óbito;
- endereço do trabalhador no exterior;
- certificado e procuração.

## 7. Diff para revisão

**Estado da árvore**
- O PR 0 está commitado (`06fb80a`).
- O **PR 1 continua sem commit**: os arquivos `Services/Esocial/{Exceptions,Xml,Support,S2220/Data,S2220/Enums}`, `S2220InputMapper`, `S2220XmlBuilder`, `S2220XmlGenerator`, `resources/esocial/xsd/*`, os testes `tests/Unit/Esocial/*` e `03_PR1_GERADOR_XML_S2220.md`.
- **Sugestão:** commitar o PR 1 antes do PR 2 para separar a revisão.

**Do PR 2**
- 14 arquivos rastreados modificados (+175/−18) e 30 arquivos novos (sem contar os CSVs).
- Dois arquivos do PR 1 receberam ajuste pequeno: `TipoExameOcupacional.php` e `config/esocial.php`.

```bash
git diff --stat                     # alterações em arquivos rastreados (PR 2)
git diff                            # diff completo dos rastreados
git status --short --untracked-files=all
```

## 8. Pendências e decisões para o PR 3

**Decisões que precisam de confirmação**
1. **`dtAso` = `performed_at`.** O leiaute define `dtAso` como "data de emissão do ASO"; o S.A.E guarda "realizado em". Usei o mesmo campo. Se as datas puderem divergir, criar um campo de emissão.
2. **Monitoração pontual no acompanhamento:** não conta como ASO de referência do vencimento periódico, assim como o demissional.
3. **Endereço no exterior:** o S.A.E não guarda o endereço do trabalhador, então o CRM do médico emitente é sempre exigido.
4. **Bloqueio de ASO "lançado no portal":** o critério atual impede a geração. Se o fluxo previr regularização com retificação, isso precisa de regra própria.
5. **Exclusão de exame é lógica** (soft delete). A unicidade (ASO + data + procedimento) é garantida na aplicação, sob lock.

**Pendências técnicas**
- Executar as migrations e o seeder no ambiente real (manual) e validar o `ALTER` do enum no MySQL de desenvolvimento.
- Testes com MySQL dedicado (`*_testing`), ainda pendentes desde o PR 0.
- Corrigir a dependência do ESLint (`vue-eslint-parser`) e fazer um teste visual da interface.
- A importação por planilha não preenche os dados do S-2220; isso fica para um PR futuro.
- O formulário do drawer de ASOs (o anterior) ainda vem com "Lançado no portal" marcado. Isso não mudou, por restrição.

**Para o PR 3** (certificado, procuração e preparação da assinatura), o responsável precisa decidir:
- quem é o transmissor: certificado da consultoria com procuração eletrônica, ou certificado do cliente;
- como guardar o certificado: disco cifrado ou cofre externo, senha via variável de ambiente ou criptografia da aplicação;
- e fornecer um **certificado A1 de teste** por caminho de arquivo, nunca pelo chat.
