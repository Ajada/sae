# PR 8 — Preparação para homologação (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp`, sobre o commit `388e5b4`; os PRs anteriores já estão versionados. Sem commit, push, merge, deploy, branch, worktree ou checkout.

**Nenhuma comunicação com o eSocial.** Todos os bloqueios continuam:
- `TransmissionPreflight::REAL_TRANSMISSION_RELEASED = false`;
- produção bloqueada no código;
- transmissão e produção restrita desligadas;
- permissões de transmitir e consultar vazias, para usuários e para processos internos.

Testes só com PKI e certificados fictícios gerados no próprio teste.

## 1. Arquitetura e alterações

```
Retorno de consulta (rede) ─► ProcessingQueryEnvelope (re-serialização exata; XSD do lote e do evento)
                                └─ ReturnSignatureVerifier ─► ReturnSignatureResult { integrity, trust }
                                     integridade: XMLDSig endurecido (anti-wrapping, sem XPath/XSLT, SHA-256)
                                     confiança:   cadeia até ESOCIAL_RETURN_TRUST_BUNDLE + CNPJ oficial esperado
S2220ProcessingQueryService ─► aceite oficial SOMENTE com integrity=valid E trust=trusted (sem opção de dispensa)

SignedEventStorage::discard() ─► removed | absent | failed | referenced   (sweep conta só remoções confirmadas)

HomologationReadiness (somente leitura) ─► GET  …/managed-companies/{mc}/esocial/homologation-readiness?aso=
                                         ─► comando sae:esocial-homologation-check
EsocialHomologationDeclaration (S-1000 / S-2200 declarados, NUNCA verificados) ─► POST …/homologation-declarations
```

## 2. Pendências corrigidas

| Item | Correção |
|---|---|
| Confiança dos retornos | Integridade e confiança separadas; cadeia e identidade obrigatórias para "oficial"; endurecimento XMLDSig (seção 3) |
| Configuração que dispensava a verificação | **Removida** `esocial.returns.require_signature` (permitia `not_required`). A configuração agora só fornece **material** de confiança; sem ele, o aceite fica bloqueado (`return_trust_material_missing`) |
| `discard()` | Confere o retorno booleano **e** a ausência final do arquivo. Resultados: `removed`, `absent` (idempotente, ou removido por outro processo), `failed` (`false` ou exceção, arquivo continua), `referenced` (arquivo de evento registrado **nunca** é apagado, nem por concorrência entre listagem e descarte) |
| `sae:esocial-sweep-orphans` | Conta só remoções confirmadas; mostra removidos, já ausentes, falhas e referenciados preservados; termina com **código de erro** se houver falha; idempotente |
| Cancelamento de ASO (revalidação) | `S2220SigningService` recusa **explicitamente** ASO cancelado (`aso_cancelled`), antes de assinar, em toda geração e conferência. Justificativa oculta na serialização do modelo e visível no histórico **só** a quem pode cancelar (`reason_visible`); nunca vai para logs nem auditoria |
| Menu de ações em tabela com rolagem | `AsoRowActions` usa **Teleport para o body** com posição fixa calculada (`shared/utils/floatingMenu.js`): não é recortado pela tabela nem pelo drawer, abre para cima quando falta espaço, cabe em telas estreitas e reposiciona ao rolar ou redimensionar. Teclado: setas, Home/End, Esc devolve o foco; Tab fecha |

**Regras de cancelamento revalidadas** (testes do PR 7 + `AsoCancellationRevalidationTest`)
- ASO cancelado não gera evento, não passa na conferência de assinatura e não é transmitido.
- Eventos em envio, recebidos, em processamento, aceitos ou desconhecidos bloqueiam o cancelamento.
- Preparação invalidada é preservada (XML cifrado, Id) e nunca entra na agenda de consultas.
- Rotas do ASO cancelado → 404.
- Monitoramento, alertas e listagens ignoram cancelados (o comando de alertas usa o mesmo serviço).
- **Importação:** considera cancelados na duplicidade (`withTrashed`). Verificado por leitura do código; **não há suíte automatizada de importação** no projeto.
- **S-3000:** não implementado.

## 3. Estratégia de confiança criptográfica

**Documentação oficial consultada** (Manual do Desenvolvedor v1.16, cópia do PR 5):
- **8.6:** o retorno do evento só é assinado quando o evento é aceito, no "Padrão de Assinatura Digital" (6.7: enveloped, C14N, RSA-SHA256, SHA-256).
- **6.8:** o próprio eSocial valida cadeia, LCR, tipo A e certificado de usuário final.
- **9.10:** cadeia do eSocial para os serviços (TLS): Raiz ICP-Brasil v2 → AC Secretaria da Receita Federal do Brasil v3 → Autoridade Certificadora do SERPRO RFB SSL. Os endereços estão em `acraiz.icpbrasil.gov.br`; **não baixei nada**.
- **O Manual não identifica o titular do certificado que assina os retornos.** Por isso o CNPJ esperado é **configuração obrigatória**, a ser confirmada pelo responsável em fonte oficial. Sem ele, nada é confiável.

**Integridade** (`ReturnSignatureVerifier::integrity`)
- Sem DOCTYPE ou entidades.
- **Uma** `ds:Signature`, último filho do `<eSocial>`.
- **Ids únicos** no documento (contra *signature wrapping*).
- Um `SignedInfo` e uma `Reference`, com `URI=""` ou `#Id` **do retornoEvento esperado** (o Id do evento no lote), filho direto da raiz.
- **Transformações:** só enveloped + C14N (inclusiva ou exclusiva), no máximo uma de cada e **sem parâmetros**. XPath e XSLT são recusados.
- **Algoritmos:** só RSA-SHA256/SHA-256; **SHA-1 recusado**.
- `KeyInfo` só com `X509Data/X509Certificate`.
- Digest e `SignatureValue` conferidos.
- Os valores interpretados (processamento, recibo) vêm do mesmo nó coberto pela assinatura.

**Confiança** (`ReturnSignatureVerifier::trust`), só avaliada com integridade válida:
- **Âncoras:** só `ESOCIAL_RETURN_TRUST_BUNDLE` (PEM com raiz e intermediárias). Certificados extras embutidos no XML **não** servem de intermediária.
- **Signatário:** certificado de usuário final (não AC), uso de chave compatível com assinatura e dentro da validade.
- **CNPJ do titular** (padrão ICP-Brasil `NOME:CNPJ`) entre os de `ESOCIAL_RETURN_SIGNER_CNPJS`.
- **Resultados:** `trusted`, `no_trust_material`, `untrusted_chain`, `signer_not_end_entity`, `signer_key_usage`, `signer_expired`, `signer_identity_mismatch`.

**Aplicação**
- Aceite vindo da rede só vira `accepted`/oficial com **`valid` + `trusted`**. Caso contrário: `invalid_response` com `return_signature_*` ou `return_trust_*` e intervenção.
- `receipt_official` exige os dois.
- A nova coluna `esocial_status_queries.return_trust` aparece no histórico ("Confiança no signatário").

**Limites**
- **LCR/OCSP não verificados:** exigiria rede ou um arquivo de LCR mantido.
- **Rejeições de evento** (4xx) não são assinadas pelo eSocial (8.6). A confiança nelas vem só do canal TLS mutuamente autenticado com a cadeia do item 9.10.

## 4. Diagnóstico de prontidão para homologação

- **Onde:**
  - `GET /api/v1/managed-companies/{mc}/esocial/homologation-readiness?aso={uuid}`;
  - seção "Diagnóstico para homologação (administrativo)" no painel do S-2220;
  - comando `sae:esocial-homologation-check {empresa} --aso=`.
- **Acesso:** só `owner`/`admin` (`esocial.homologation_admin_roles`); outra conta → 404.
- **Somente leitura:** retorna `network_accessed: false`; não devolve XML, CPF, senha nem chave.

| Grupo | Itens | Situações possíveis |
|---|---|---|
| Credencial | Certificado A1 ativo e autorizado (validade, tipo de uso); emissor ICP-Brasil (indício local); vencimento < 30 dias | ok / pending / not_verified |
| Material de confiança | Cadeia TLS (`ESOCIAL_CA_BUNDLE`); âncoras e CNPJ do signatário dos retornos | ok / pending |
| Cadastros na produção restrita | Empregador (S-1000) e vínculo (S-2200/S-2300) | **declared** ou **not_verified**, nunca "ok" |
| Evento de teste | Situação; XML íntegro (hash, assinatura, XSD estrito); conteúdo atualizado | ok / pending / blocked |
| Comunicação TLS | libcurl/OpenSSL com P12 em memória e TLS 1.2; driver | ok / pending / blocked |
| Permissões | Transmitir; consultar | blocked (vazias) |
| Bloqueios | Produção no código; transmissão habilitada; produção restrita; liberação da versão | ok / blocked |

**Declarações** (`esocial_homologation_declarations`)
- **Afirmações do usuário**, com confirmação explícita e observação opcional.
- Sempre exibidas como **"não verificado no eSocial"**.
- Podem ser **retiradas**; o histórico é preservado.
- São auditadas sem dados pessoais.
- O cadastro da empresa ou do vínculo no S.A.E **nunca** é tratado como prova de S-1000 ou S-2200 aceito.

## 5. Testes e resultados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite) | **OK — 292 testes, 1.780 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 292 testes, 1.780 asserções** |
| `migrate:rollback --step=1` + `migrate` (só `sae_testing`) | OK |
| `npm run test:unit` | **OK — 13 testes** (4 novos de posicionamento do menu) |
| `npx vite build` | OK |

**Novos (18 testes backend)**
- `S2220ReturnTrustTest` (6);
- `SignedEventStorageMaintenanceTest` (3);
- `AsoCancellationRevalidationTest` (5);
- `HomologationReadinessTest` (4).

**Ajustado:** o teste do PR 7 agora espera que uma assinatura íntegra **sem** material de confiança **não** seja oficial.

| Área | Cobertura |
|---|---|
| Criptografia | PKI fictícia gerada no teste: aceito oficial só com cadeia + CNPJ esperados; **assinatura válida de emissor não confiável** recusada; CNPJ diferente; AC usada como signatária; **assinatura adulterada**; sem material → bloqueio; config com chaves de "dispensa" é ignorada |
| Estruturas hostis | Referência a outro Id, **Id duplicado (wrapping)**, transformação XPath, transformação desconhecida, SHA-1 (digest e assinatura), KeyValue, assinatura fora do fim, duas assinaturas, DOCTYPE com entidade |
| Respostas incompatíveis | Retorno assinado e confiável de **outro protocolo** → `mismatch`, descartado |
| Armazenamento | removido, ausente (idempotente), referenciado (preservado), `delete()` = false, `delete()` com exceção; varredura com falhas (código de erro, nada contado como removido), repetida e com arquivo referenciado durante a varredura |
| Autorização | Diagnóstico só para responsáveis; membro → 403; outra conta → 404; transmitir e consultar seguem negados |
| Cancelamento | Revalidação completa (seção 2) e justificativa sem vazamento (modelo, auditoria, resposta, `laravel.log`, membro sem permissão) |
| Bloqueio de comunicação | Diagnóstico mostra tudo bloqueado, sem alterar eventos, tentativas ou consultas; `REAL_TRANSMISSION_RELEASED` falso |
| Multi-tenant | Diagnóstico, declarações e retirada isolados por conta |

**Interface:** como nas entregas anteriores, sem testes de componente montado (faltam `@vue/test-utils`/`jsdom`). O posicionamento do menu é coberto por testes unitários; a validação visual fica no checklist da seção 7.

## 6. Comandos necessários

```bash
cd backend
php artisan migrate                       # 1 migration aditiva do PR 8 (backup antes)
php artisan config:clear
php artisan sae:esocial-homologation-check {uuid-da-empresa} --aso={uuid-do-aso}   # somente leitura
php artisan sae:esocial-sweep-orphans --dry-run                                    # agora relata falhas reais
```

**Variáveis novas** (`.env.example`; vazias = bloqueio)
- `ESOCIAL_RETURN_TRUST_BUNDLE`: PEM com a Raiz ICP-Brasil e as ACs intermediárias, obtidos no ITI. O arquivo do item 9.10 serve para TLS; confirme se a cadeia do signatário dos retornos é a mesma.
- `ESOCIAL_RETURN_SIGNER_CNPJS`: CNPJ do titular do certificado que assina os retornos, **confirmado em fonte oficial**.

## 7. Checklist manual

**Menu de ações**
- [ ] Histórico de ASOs no computador com a janela estreita (tabela com rolagem horizontal): o menu "⋯" aparece inteiro, por cima da tabela e do drawer.
- [ ] Na última linha, o menu abre para cima.
- [ ] Celular (≈360 px): menu dentro da tela, itens com área de toque confortável, motivo de bloqueio legível (quebra de linha).
- [ ] Teclado: Enter abre, setas e Home/End navegam, Esc fecha e devolve o foco ao "⋯"; com o menu aberto, Esc **não** fecha o drawer.

**Diálogos**
- [ ] Cancelar ASO e Substituir preparação: foco preso no diálogo, Esc fecha só o diálogo.
- [ ] Justificativa obrigatória; caixa de reconhecimento (portal/declaração) obrigatória.

**Recibos e protocolos**
- [ ] Simulações: recibo riscado "fictício (simulação — não é oficial)", protocolo fictício sinalizado; selo "Simulação" em todas as linhas simuladas.
- [ ] Detalhe da consulta: "Integridade da assinatura do retorno" e "Confiança no signatário" ("Não aplicável (simulação)").

**Diagnóstico**
- [ ] Como dono: "Ver diagnóstico" mostra grupos e situações; empregador e vínculo "Não verificado".
- [ ] "Declarar empregador (S-1000)" → diálogo com reconhecimento → passa a "Declarado (não verificado)"; "Retirar" volta ao estado anterior.
- [ ] Como membro: a seção não aparece (e a API responde 403).
- [ ] Na aba Rede: nada vai para `*.esocial.gov.br`; o botão real continua "Transmitir (indisponível nesta versão)".

**Temas:** light e dark em todos os itens acima.

## 8. Requisitos ainda pendentes para o primeiro teste na produção restrita

1. **Autorização explícita** do responsável para comunicação real: envio **e** consulta.
2. **Material de confiança** de fonte oficial:
   - cadeia TLS do Manual 9.10 em `ESOCIAL_CA_BUNDLE`;
   - âncoras e **CNPJ do signatário dos retornos** (não informado no Manual; confirmar com o eSocial/Serpro).
3. **Ajuste após o primeiro retorno real:** confirmar algoritmo, referência e cadeia usados no `RetornoEvento` assinado; o verificador recusa SHA-1 e estruturas fora do padrão.
4. **LCR/OCSP:** decidir sobre a verificação de revogação do certificado signatário.
5. **Certificado A1 ICP-Brasil** do transmissor, autorizado no S.A.E (o diagnóstico mostra o indício do emissor).
6. **S-1000 e S-2200/S-2300** realmente enviados e aceitos na produção restrita, registrados como **declarações**.
7. **Liberação revisada:**
   - papéis em `esocial.permissions.transmit` e `query_official`;
   - `ESOCIAL_TRANSMISSION_ENABLED`, `ESOCIAL_TRANSMISSION_DRIVER=curl`, `ESOCIAL_RESTRICTED_ENABLED`;
   - alteração de código de `REAL_TRANSMISSION_RELEASED`.
   Produção continua bloqueada no código.
8. **Agendamento** (opcional) da consulta periódica e da varredura de órfãos.
9. **Validação manual no navegador** (seção 7), depois de aplicar as migrations dos PRs 5 a 8 no banco de desenvolvimento.
10. Pendências antigas: ESLint (`vue-eslint-parser`), testes de componente Vue montado e testes automatizados da importação de planilha.

## 9. Diff para revisão

20 arquivos rastreados alterados (+344/−138) e 13 novos, sobre o commit `388e5b4`.

- **Backend — novos:**
  - `app/Services/Esocial/{HomologationReadiness}.php`, `app/Services/Esocial/Transmission/ReturnSignatureResult.php`;
  - `app/Models/EsocialHomologationDeclaration.php`, `app/Http/Controllers/Api/HomologationReadinessController.php`;
  - `app/Console/Commands/EsocialHomologationCheckCommand.php`;
  - migration `2026_12_06_100001_add_homologation_readiness_tables.php`;
  - testes `S2220ReturnTrustTest`, `SignedEventStorageMaintenanceTest`, `AsoCancellationRevalidationTest`, `HomologationReadinessTest`.
- **Backend — alterados:**
  - `ReturnSignatureVerifier.php` (reescrito), `S2220ProcessingQueryService.php`, `ProcessingQueryEnvelope.php`, `SignedEventStorage.php`;
  - `SweepEsocialOrphanFilesCommand.php`;
  - `S2220SigningService.php`, `AsoCancellationController.php`, `Aso.php`, `EsocialStatusQuery.php`, `EsocialPermissions.php`;
  - `config/esocial.php`, `routes/api.php`, `.env.example`;
  - teste `S2220OperationControlTest.php`.
- **Frontend:**
  - novos `components/HomologationReadinessPanel.vue`, `shared/utils/floatingMenu.js`, `tests/unit/floatingMenu.test.mjs`;
  - alterados `AsoRowActions.vue`, `AsoS2220Panel.vue`, `EsocialOperationHistory.vue`, `AsoCompanyPage.vue`, `asoOperations.service.js`, `s2220Tracking.js`.

```bash
git status --short --untracked-files=all
git diff
```
