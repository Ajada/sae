# PR 9A — Preparação final do primeiro envio à produção restrita (S.A.E)

Branch: `feat/mvp`, sobre o commit `d254d46` (PR 8). Sem commit, push, merge, deploy, branch, worktree ou checkout.

**Nenhuma comunicação com os endpoints de serviço do eSocial.** Só foram lidas **páginas de documentação** no gov.br.

**Bloqueios preservados**
- `REAL_TRANSMISSION_RELEASED = false`;
- permissões `transmit`, `query_official` e `system.*` vazias;
- flags desligadas;
- produção bloqueada no código.

**Sem dados sensíveis:** não acessei certificados reais, senhas nem o banco de desenvolvimento.

## 1. Alterações realizadas

| Área | Alteração |
|---|---|
| Perfil XMLDSig dos retornos | `ReturnSignatureVerifier` exige **exatamente** o perfil oficial (seção 4) |
| Diagnóstico | Separa os **três materiais** (seção 3); detecta a cadeia Sectigo do servidor HTTPS; sinaliza quando o mesmo arquivo é usado para HTTPS e para retornos; identidade do signatário pendente ou só "declarada"; revogação "não verificada"; novos itens de dados do teste (CNPJ, ASO, empregador do evento) e procuração (representação); lista de **fontes oficiais com datas** |
| Textos de configuração | `config/esocial.php`, `.env.example`, `CurlSoapTransport`, `TransmissionPreflight`: o servidor HTTPS deixa de ser descrito como "cadeia ICP-Brasil" |
| Interface | Painel do diagnóstico com os novos grupos, fontes oficiais e aviso de que as cadeias são distintas; rótulo novo "Transformações fora do perfil oficial" |

Sem migration e sem dependência nova.

## 2. Fontes oficiais consultadas

| Fonte | Datas | O que estabelece | O que não estabelece |
|---|---|---|---|
| Comunicado "Atualização de certificado do eSocial para um novo padrão de segurança" — https://www.gov.br/esocial/pt-br/noticias/atualizacao-de-certificado-do-esocial-para-um-novo-padrao-de-seguranca | Publicado em 11/12/2025; atualizado em 08/06/2026; consultado em 04/12/2026 | Certificados **HTTPS** da AC **Sectigo**: raiz **"Sectigo Public Server Authentication Root R4"** e AC **"Sectigo Public Server Authentication CA OV R36"**. Produção restrita em **12/01/2026**; produção em **24/06/2026**. Instalar os dois certificados como confiáveis no cliente dos WebServices. A página lista os certificados em `crt.sh/?d=4256644734` e `crt.sh/?d=4267304698` e cita o site da Sectigo como origem | Nada sobre a assinatura XML dos retornos; não confirma se a troca foi concluída |
| Manual de Orientação do Desenvolvedor v1.16 (cópia do PR 5) | Ago/2026; baixado em 04/12/2026 | 6.7: perfil de assinatura (enveloped + C14N, RSA-SHA256, SHA-256, `URI=""`, EndCertOnly). 6.8: processo de validação de assinatura do eSocial. 8.6: o retorno do evento aceito é assinado no mesmo padrão. **9.10: cadeia ICP-Brasil → AC RFB v3 → "AC SERPRO RFB SSL"** para HTTPS | **Titular do certificado que assina os retornos** |
| "Orientações sobre assinatura digital e procuração eletrônica" — https://www.gov.br/esocial/pt-br/acesso-ao-sistema/orientacoes-assinatura-digital-e-procuracao-eletronica | Publicado em 16/10/2017; atualizado em 25/06/2020 | Regras de quem assina os **eventos** e procuração. Menciona o SERPRO como assinante de evento recebido pela Web (`procEmi=2`) | Assinante dos retornos; LCR/OCSP |
| "Ambiente de Produção Restrita" — https://www.gov.br/esocial/pt-br/acesso-ao-sistema/ambiente-de-producao-restrita | Sem data na página; consultado em 04/12/2026 | Leiaute S-1.3; URLs de envio e consulta (iguais às configuradas); só testes funcionais, sem efeito jurídico; limite de 1.000 vínculos por empregador | Exigência de S-1000/S-2200 antes do S-2220 (já prevista pela precedência do Manual, 7.9.7); cadeia HTTPS |

**Divergência registrada:** a seção 9.10 do Manual (versão de ago/2026) ainda descreve a cadeia ICP-Brasil/SERPRO SSL para HTTPS, enquanto o comunicado (atualizado em 08/06/2026) informa Sectigo desde 12/01/2026 na produção restrita. O diagnóstico segue o comunicado, que é mais específico e mais recente sobre HTTPS, e sinaliza a divergência. **Nada foi baixado.** Os certificados devem ser obtidos pelo responsável na fonte indicada e conferidos (impressão digital) antes do uso.

## 3. Cadeia TLS e confiança dos retornos

| Material | Uso | Configuração | Situação |
|---|---|---|---|
| **Certificado A1 do transmissor** | Autenticação mTLS **e** assinatura do evento | Cofre do S.A.E (PR 3/4); autorização por empresa | Fictício nos testes; o real não foi acessado |
| **Cadeia do servidor HTTPS** | Validar o servidor do eSocial (`VERIFYPEER`, `VERIFYHOST=2`, TLS ≥ 1.2) | `ESOCIAL_CA_BUNDLE` | **Pendente:** Sectigo Root R4 (e CA OV R36) |
| **Âncoras do signatário XML dos retornos** | Confiança no `RetornoEvento` assinado | `ESOCIAL_RETURN_TRUST_BUNDLE` | **Pendente:** cadeia não documentada oficialmente |
| **Identidade do signatário dos retornos** | CNPJ esperado | `ESOCIAL_RETURN_SIGNER_CNPJS` | **Pendente:** nenhuma fonte oficial a informa; **não inventada** |

**Regras do diagnóstico**
- **Nunca presume equivalência:** se `ESOCIAL_CA_BUNDLE` e `ESOCIAL_RETURN_TRUST_BUNDLE` tiverem o mesmo conteúdo, aparece o alerta "Cadeias distintas".
- **CNPJ configurado:** aparece como **"declarado"**, nunca como "conferido".
- **Validação TLS:** continua obrigatória; nenhuma opção para desligá-la.

**Revogação (LCR/OCSP)**
- **Inviável localmente nesta etapa:** obter LCR ou OCSP exige acesso à rede (não autorizado), e a extensão OpenSSL do PHP não processa LCR.
- **Opções futuras**, todas exigindo autorização e revisão:
  - `openssl verify -crl_check` em linha de comando, com LCRs baixadas e atualizadas por rotina;
  - consulta OCSP pelo endereço do certificado;
  - biblioteca dedicada.
- **No diagnóstico:** "não verificado".

| Verificação | Onde |
|---|---|
| Integridade XMLDSig, perfil, anti-wrapping | **Local** |
| Cadeia até as âncoras, tipo (não AC), uso de chave, validade | **Local**, depende de âncoras oficiais configuradas |
| CNPJ do signatário | **Local**, depende de informação **oficial** (pendente) |
| Revogação | **Depende de rede e informação oficial** (não implementada) |
| Cadeia do servidor HTTPS e nome do servidor | **Local (libcurl)**, depende de cadeia oficial configurada |

## 4. Correções XMLDSig (`ReturnSignatureVerifier`)

**Exigências do perfil oficial** (Manual 6.7)
- `CanonicalizationMethod` = **C14N 1.0 inclusiva sem comentários**. Exclusiva e "WithComments" são recusadas (`unsupported_algorithm`).
- `Transforms`: **um** elemento com **exatamente** `[enveloped-signature, C14N 1.0]`, **nessa ordem**. Ausente, vazio, só uma, ordem invertida, repetida, C14N exclusiva ou transformação desconhecida → **`unsupported_transforms`**.
- **Transformação com qualquer conteúdo** (XPath, XSLT ou elemento) → `unsafe_structure`.
- **A assinatura só é retirada do cálculo do digest porque o perfil declara e exige `enveloped`.** Não existe mais remoção implícita.
- `Reference URI=""` (documento inteiro), como no perfil. Referência por `#Id`, externa ou sem `URI` → `unsafe_structure`.
- O `retornoEvento` precisa ser o primeiro filho e ter o Id esperado.
- **EndCertOnly:** `KeyInfo` com exatamente um `X509Data` e exatamente um `X509Certificate`. Outro elemento (KeyName, KeyValue) ou dois certificados → `unsafe_structure`.

**Proteções mantidas:** DOCTYPE, Id duplicado (wrapping), assinatura única e no fim, SHA-1 recusado, digest e `SignatureValue` conferidos, confiança avaliada separadamente e só com integridade válida.

## 5. Testes executados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite) | **OK — 294 testes, 1.810 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 294 testes, 1.810 asserções** |
| `npm run test:unit` | **OK — 13 testes** |
| `npx vite build` | OK |

**Novos testes (+2, com 14 casos negativos de perfil)**
- `S2220ReturnTrustTest::test_official_profile_transforms_are_required_exactly_in_order`:
  - sem `Transforms`;
  - `Transforms` vazio;
  - só enveloped;
  - só C14N;
  - ordem invertida;
  - enveloped repetida;
  - C14N repetida;
  - C14N exclusiva;
  - transformação com parâmetro;
  - canonicalização com comentários ou exclusiva;
  - referência por Id;
  - dois certificados;
  - KeyName adicional;
  - `retornoEvento` com Id diferente do esperado;
  - `SignatureValue` forjado.
- `HomologationReadinessTest::test_tls_server_chain_return_signer_and_transmitter_are_distinct_materials`:
  - a cadeia antiga SERPRO SSL fica "pendente";
  - com Sectigo, fica "ok";
  - o mesmo arquivo para HTTPS e retornos gera alerta;
  - CNPJ configurado = "declarado";
  - revogação "não verificada";
  - grupos distintos.

**Nenhum teste acessa a rede.** Os certificados "Sectigo" dos testes são **fictícios** (só o nome é conferido pelo diagnóstico).

## 6. Diagnóstico de homologação atualizado

| Grupo | Itens |
|---|---|
| Certificado A1 do transmissor | Ativo e autorizado (tipo de uso, validade); emissor ICP-Brasil (indício); procuração eletrônica (representação: "não verificado"); vencimento |
| Servidor HTTPS do eSocial | `ESOCIAL_CA_BUNDLE` com Sectigo Root R4 (e CA OV R36) |
| Signatário XML dos retornos | Âncoras; identidade (CNPJ: pendente ou declarado); cadeias distintas; revogação (não verificado) |
| Dados do teste | CNPJ da empresa válido; ASO de teste com dados S-2220 completos |
| Cadastros na produção restrita | S-1000 e S-2200/S-2300 **declarados ou não verificados** (nunca inferidos) |
| Evento de teste | Situação; empregador do evento = CNPJ da empresa; XML íntegro (hash, assinatura, XSD); conteúdo atualizado |
| Comunicação TLS | libcurl/OpenSSL com P12 em memória; driver |
| Permissões e bloqueios | Transmitir e consultar (vazias); flags; produção; liberação da versão |
| Fontes oficiais | Lista com URL e datas |

## 7. Checklist e procedimento do primeiro envio externo (execução BLOQUEADA)

### 7.1 Pré-requisitos de dados

- [ ] **Empresa de teste:** CNPJ válido; usar **empregador de teste** ou um que possa ter os dados removidos (Manual 9.11 permite remover o empregador da produção restrita com S-1000 `classTrib=00`). **Dados de produção não existem na produção restrita.**
- [ ] **Certificado A1 ICP-Brasil do transmissor:**
  - autorizado no S.A.E para a empresa;
  - se for representação, procuração eletrônica no e-CAC;
  - CNPJ/CPF do transmissor = titular do certificado (regra 607).
- [ ] **S-1000 aceito** na produção restrita. Se não existir, ver o plano na seção 7.4.
- [ ] **S-2200 ou S-2300** do trabalhador de teste aceito, com **a mesma matrícula/categoria** do vínculo no S.A.E.
- [ ] **ASO de teste:** dados S-2220 completos, ASO ativo (não cancelado) e **não declarado como lançado no portal**.
- [ ] **Evento preparado:** XML íntegro, assinatura local válida, conteúdo atualizado, situação `prepared`.
- [ ] **Material de confiança configurado** (seção 3) e diagnóstico sem itens "pendente".

### 7.2 Procedimento (para o PR 9B, mediante autorização expressa)

1. **Quem autoriza:** o responsável humano do projeto, por escrito e por execução, informando:
   - empresa (uuid e CNPJ);
   - ASO (uuid);
   - certificado (uuid e titular);
   - janela de horário.
   A autorização não vale para outro evento.
2. **Seleção:** só o evento `prepared` daquele ASO; o certificado é o gravado no evento. A conferência pré-envio exige os mesmos certificado e autorização.
3. **Confirmar o ambiente:**
   - `tpAmb=2` no XML e no evento;
   - endpoint `webservices.producaorestrita.esocial.gov.br`;
   - produção permanece bloqueada no código.
4. **Antes da conexão:**
   - `sae:esocial-homologation-check {empresa} --aso={aso}` sem pendências;
   - `transmission-check` com todos os itens OK exceto a liberação;
   - backup do banco.
5. **Liberação controlada**, em alteração revisada, só para a janela:
   - papel em `permissions.transmit` e `permissions.query_official`;
   - `ESOCIAL_TRANSMISSION_ENABLED=true`, `ESOCIAL_TRANSMISSION_DRIVER=curl`, `ESOCIAL_RESTRICTED_ENABLED=true`;
   - `REAL_TRANSMISSION_RELEASED=true`;
   - cadeias configuradas.
6. **Envio único:** uma ação explícita com confirmação.
   - O protocolo, `cdResposta` e as ocorrências ficam registrados automaticamente na tentativa (histórico com origem "Retorno do eSocial").
   - Anotar o protocolo no registro da execução.
7. **Consulta:** consulta oficial manual (ou agendada com o processo autorizado) respeitando `tempoEstimadoConclusao`, até um resultado conclusivo:
   - aceito com recibo **e** assinatura do retorno íntegra e confiável;
   - ou rejeitado com ocorrências.
8. **Timeout ou resposta ilegível:**
   - o evento vira `unknown` e **não há reenvio**;
   - consultar pelo protocolo, se houver;
   - sem protocolo, seguir a conciliação (PR 6): identificadores e download (cota) ou **reenvio manual do mesmo XML** só com nova autorização.
9. **Interromper** se ocorrer qualquer um destes:
   - `not_permitted`;
   - falha na conferência pré-envio;
   - erro TLS (cadeia ou nome);
   - `cdResposta` 4xx do lote;
   - assinatura do retorno não confiável;
   - `unknown`.
   Nesses casos: reverter as flags (`ENABLED=false`), registrar o ocorrido e não tentar de novo sem análise.
10. **Encerramento:**
    - voltar todas as flags e permissões ao padrão;
    - `REAL_TRANSMISSION_RELEASED=false`;
    - relatório com protocolo, recibo e ocorrências.

### 7.3 Tratamento de resultado
- **Aceito:** recibo oficial, só com assinatura íntegra e confiável.
- **Rejeitado:** registrar as ocorrências; corrigir os dados; preparar novo evento (novo Id).
- **Desconhecido:** sem reenvio automático; conciliação.

### 7.4 Plano para os eventos cadastrais (etapa futura, não executado)
Se S-1000 e S-2200/S-2300 não existirem na produção restrita:
1. **Por quem:** o próprio responsável pelo portal ou software do empregador, **ou** um PR específico autorizado para gerar S-1000 e S-2200 no S.A.E. Isso exigiria leiautes, XSDs, assinatura e lote do grupo 1 (tabelas) e 2.
2. **Ordem de precedência** (Manual 7.9.7): S-1000 → (S-1005, se aplicável) → S-2200/S-2300 → S-2220.
3. **Registro:** após o aceite de cada um, registrar a **declaração** no diagnóstico, com observação de recibo e data.
4. **Limpeza ao final:** remover o empregador de teste com S-1000 `classTrib=00` (Manual 9.11), também sob autorização.

## 8. Comandos necessários

```bash
cd backend
php artisan config:clear
php artisan sae:esocial-homologation-check {uuid-da-empresa} --aso={uuid-do-aso}   # somente leitura, sem rede
php vendor/bin/phpunit
php scripts/prepare-mysql-testing-db.php && DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit
cd ../app && npm run test:unit && npx vite build
```

**Sem migrations novas.** As migrations dos PRs 5 a 8 continuam pendentes no banco de desenvolvimento, se ainda não tiverem sido aplicadas.

## 9. Bloqueios que ainda impedem a homologação

1. **Identidade do signatário dos retornos:** não encontrada em fonte oficial. Até haver confirmação (por exemplo, pelo atendimento da produção restrita), **nenhum aceite pode ser considerado oficial**, e a consulta registrará `return_trust_no_trust_material`. Opção de política para decidir na revisão: aceitar, só na produção restrita e de forma explícita, a cadeia e a identidade observadas no primeiro retorno real, com registro manual e conferência fora do sistema. **Não implementado.**
2. **Cadeia Sectigo do servidor HTTPS:** obter e conferir os dois certificados e configurar `ESOCIAL_CA_BUNDLE`.
3. **Âncoras do signatário dos retornos:** `ESOCIAL_RETURN_TRUST_BUNDLE`, a depender do item 1.
4. **Revogação (LCR/OCSP):** não verificada (seção 3).
5. **Cadastros na produção restrita:** S-1000 e S-2200/S-2300 aceitos (seção 7.4).
6. **Certificado A1 do transmissor** e, se aplicável, procuração eletrônica.
7. **Autorização expressa e liberação revisada:**
   - `REAL_TRANSMISSION_RELEASED=false`;
   - permissões vazias;
   - flags desligadas.
8. **Perfil do retorno real:** o verificador exige `URI=""` e o perfil 6.7. Se o retorno real usar outra forma (por exemplo, `#Id`), a recusa será `unsafe_structure` ou `unsupported_transforms` e o perfil precisará de revisão documentada **antes** de qualquer ajuste.
9. Validação manual no navegador e pendências antigas (ESLint, testes de componente Vue, testes da importação).

## 10. Diff para revisão

12 arquivos alterados (+209/−60) sobre `d254d46`, nenhum arquivo novo além deste relatório.

- **Backend:**
  - `app/Services/Esocial/Transmission/{ReturnSignatureVerifier,ReturnSignatureResult,CurlSoapTransport,TransmissionPreflight}.php`;
  - `app/Services/Esocial/HomologationReadiness.php`;
  - `config/esocial.php`, `.env.example`;
  - testes `tests/Feature/Esocial/HomologationReadinessTest.php`, `tests/Feature/Esocial/Transmission/S2220ReturnTrustTest.php`.
- **Frontend:** `components/{HomologationReadinessPanel,EsocialOperationHistory}.vue`, `utils/s2220Tracking.js`.

```bash
git status --short
git diff
```
