# PR 1 — Gerador XML do S-2220 (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp` (sobre o commit `06fb80a`, PR 0). Sem commit, push, merge ou deploy.
Escopo: geração e validação XSD do evento S-2220. Sem banco de dados, frontend, assinatura digital ou SOAP.

## 1. Fontes oficiais e versão utilizada (consultadas em 04/12/2026)

| Documento | Uso |
|---|---|
| Leiautes do eSocial v. S-1.3 (cons. até NT 08/2026), página `leiautes-esocial-versao-s-1-3-nt-08-2026` | Campos, ocorrências e regras do S-2220 |
| Nota Técnica S-1.3 nº 08/2026, de 24/11/2026 (PDF oficial, 3 páginas) | Vigência dos pacotes XSD e impacto no S-2220 |
| Pacote XSD "Leiautes v. S-1.3 (até NT 08/2026) — produção em 01/12/2026" | **Esquema usado:** `evtMonit.xsd`, `tipos.xsd`, `xmldsig-core-schema.xsd` |
| Pacotes XSD "produção em 14/12/2026" e "produção em 18/01/2027" | Conferidos por comparação de hash |
| Manual de Orientação do Desenvolvedor eSocial v1.16 (ago/2026), seção 8.3 | Regra de formação do Id do evento |

Links, hashes e justificativa em `backend/resources/esocial/xsd/README.md`.

**Vigência:**
- Pela NT 08/2026, seção 3.2, o pacote de 01/12/2026 vale em produção restrita desde 26/11/2026 e em produção desde 01/12/2026. É o **vigente em 04/12/2026**.
- O pacote de 14/12/2026 só passa a valer em produção restrita em 07/12/2026 (seção 3.3).
- **Os três pacotes têm `evtMonit.xsd`, `tipos.xsd` e `xmldsig-core-schema.xsd` idênticos** (mesmo SHA-256). A NT 08/2026 não altera o S-2220; ela altera a Tabela 19, o S-2200/S-2206 e o S-5001.

## 2. Implementação

`backend/app/Services/Esocial/`

| Componente | Responsabilidade |
|---|---|
| `S2220/S2220InputMapper` | Valida e converte a entrada (nomes do leiaute) em objetos imutáveis e reúne **todos** os erros |
| `S2220/Data/*`, `S2220/Enums/*`, `Support/{Ambiente,TipoInscricao,IndicadorRetificacao,Empregador}` | Representação tipada do evento e dos domínios (tpExameOcup 0,1,2,3,4,9; resAso; ordExame; indResult; tpAmb 1/2) |
| `Support/EventIdGenerator` | Id = `ID` + tpInsc + nrInsc com zeros à direita até 14 posições + `AAAAMMDDhhmmss` (America/Sao_Paulo) + sequencial de 5 posições |
| `S2220/S2220XmlBuilder` | XML via `DOMDocument`, namespace `…/evtMonit/v_S_01_03_00`, ordem do XSD, sem indentação, `procEmi = 1` |
| `Xml/XsdValidator` | Validação XSD sem rede; XSD ausente gera exceção; XML malformado é inválido |
| `S2220/S2220XmlGenerator` | Orquestra: XSD existe? → mapear → Id → XML → **validação XSD obrigatória** |
| `Exceptions/*`, `Support/ValidationError` | Erros estruturados `{field, code, message}` para o frontend |

`config/esocial.php` define a versão do leiaute, o pacote, o caminho dos XSDs, `ver_proc` (padrão `SAE-0.1.0`, sobrescrevível por `ESOCIAL_VER_PROC`) e o fuso.

### Decisão: XSD exige `ds:Signature`
No `evtMonit.xsd`, o elemento `<ds:Signature>` é obrigatório. Um XML ainda não assinado, que é o estado deste PR, nunca é 100% válido no XSD. Por isso:
- **modo estrito** (padrão do `XsdValidator`): rejeita a falta de assinatura;
- **modo pré-assinatura** (usado pelo gerador): tolera **somente** o erro exato do libxml `eSocial: Missing child element(s). Expected is ( {xmldsig}Signature )`, quando é o **único** erro e a raiz de fato não tem assinatura. O resultado sai marcado `signaturePending = true`. Qualquer outro erro invalida (há teste de que erros reais não são mascarados);
- o PR de assinatura deverá validar o XML assinado em **modo estrito**.

### Regras aplicadas além do XSD (texto de validação do leiaute)
- `nrRecibo` obrigatório e no formato oficial se `indRetif = 2`; proibido se `indRetif = 1`.
- `tpAmb` aceita só 1 e 2 (7, 8 e 9 são de uso interno do eSocial).
- **CPF:** dígitos verificadores conferidos em `cpfTrab`, `cpfResp` e no `nrInsc` de pessoa física.
- **CNPJ** completo (inclusive alfanumérico, já aceito pelo XSD) tem dígitos verificadores conferidos. A base de 8 posições confere apenas o formato.
- `matricula` (1 a 30) **ou** `codCateg` (3 dígitos), de forma exclusiva.
- **Datas:**
  - `dtAso` não pode ser futura;
  - `dtExm` não pode ser posterior a `dtAso`;
  - se `contexto.dataAdmissao` for informada e o exame não for admissional, `dtAso` deve ser igual ou posterior a ela.
- **Exames:**
  - de 1 a 99, sem repetir a chave (`dtExm`, `procRealizado`);
  - `obsProc` obrigatória para os códigos 0583, 0998, 0999, 1128, 1230, 1992 a 1999 e 9999;
  - `ordExame` obrigatória para o código 0281.
- **Médico emitente:** `nrCRM` e `ufCRM` são obrigatórios, salvo `contexto.trabalhadorResideExterior = true`.
- **Médico responsável (`respMonit`):** grupo opcional. Se informado, exige `nmResp`, `nrCRM` e `ufCRM`.
- Caracteres inválidos em XML 1.0 são **reportados**, nunca removidos silenciosamente.

### Builder antigo (`../esocial-connector`)
Não foi reutilizado. Divergências confirmadas contra o XSD oficial:
- usa `trabalhador`, `exames`, `tpExame` e `resExm`;
- não tem `ideVinculo`, `exMedOcup/tpExameOcup`, `procRealizado` nem `respMonit`;
- usa o namespace `v_S_1_3_0`;
- aceita `resAso = 3`;
- gera o Id sem `tpInsc`.

## 3. Limitações e dependências (para o PR 2 e seguintes)
1. **Tabela 27 (procedimentos) e Tabela 01 (categorias)** não estão no repositório. Só o formato é validado (4 e 3 dígitos), não a existência do código. Os códigos dos testes são fictícios, salvo 0281 e 9999, usados por regras do XSD.
2. **Regras que dependem do eSocial ou de outros eventos** não são verificáveis localmente:
   - S-1000 existente; `nrInsc` igual ao do S-1000 (base ou completo conforme a natureza jurídica);
   - vínculo existente (S-2200/S-2300) e matrícula correspondente;
   - data de início da obrigatoriedade;
   - "admissional sem S-2220 anterior";
   - `REGRA_EVENTOS_EXTEMP` e regras correlatas.
3. **Sequencial do Id:** aleatório quando não informado. A unicidade definitiva precisa ser garantida pela persistência e transmissão (idempotência).
4. **Dados ainda inexistentes no S.A.E** (escopo do PR 2):
   - exames do ASO (`procRealizado`, `obsProc`, `ordExame`, `indResult`);
   - `resAso`;
   - médico emitente (nome, CRM, UF);
   - responsável pelo PCMSO;
   - `codCateg`;
   - monitoração pontual (código 4);
   - limite de 30 caracteres na matrícula (hoje o campo aceita 80);
   - CNPJ base ou completo por empresa gerenciada.
5. O XML gerado **não é assinado** e não pode ser transmitido. A assinatura e a validação estrita vêm depois.
6. Os pacotes XSD futuros, de 14/12/2026 e 18/01/2027, não mudam o S-2220. Uma NT posterior pode mudar: atualizar a pasta e o hash quando isso ocorrer.
