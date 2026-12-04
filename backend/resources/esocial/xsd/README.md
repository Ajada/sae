# XSDs oficiais do eSocial usados pelo S.A.E

Arquivos copiados **sem nenhuma alteração** do pacote oficial. Não editar: para atualizar,
baixar um novo pacote, criar outra pasta com a data de produção e ajustar `config/esocial.php`.

## S-1.3 — pacote "produção em 01/12/2026" (`S-1.3/2026-12-01/`)

- Origem: https://www.gov.br/esocial/pt-br/documentacao-tecnica/manuais/2026-12-01_esquemas_xsd_v_s_01_03_00.zip
  (link "Esquemas XSD eSocial - Leiautes v. S-1.3 (até NT 08/2026) - produção em 01/12/2026")
- SHA-256 do zip: `ae4a07be5e2711f15cb548cdc64c78d620f47e15eaca52ee2cbbfa18b415a757`
- Baixado em 04/12/2026.

| Arquivo | SHA-256 |
|---|---|
| `evtMonit.xsd` (S-2220, namespace `http://www.esocial.gov.br/schema/evt/evtMonit/v_S_01_03_00`) | `0fea8e042f7dd6a261d81a2ca47af6a088108c7614c7019244e7df54c6a8a1c1` |
| `tipos.xsd` | `a43e48e4b32e91e400f5a261aae8cc453c68834d0afc76bb91bff2bc9b2c9436` |
| `xmldsig-core-schema.xsd` | `66393d90addacbbcbc717e6c3a88162a5a0c504e4ab863f16d01814496772b79` |

O teste `tests/Unit/Esocial/OfficialXsdIntegrityTest.php` confere esses hashes.

### Por que este pacote
- NT S-1.3 nº 08/2026 (24/11/2026), seção 3.2: o pacote "produção em 01/12/2026" vale em
  produção restrita desde 26/11/2026 e em produção desde 01/12/2026, ou seja, **é o vigente em 04/12/2026**.
- O pacote "produção em 14/12/2026" (NT 08/2026, seção 3.3) só vale em produção restrita a partir de
  07/12/2026. O pacote "produção em 18/01/2027" também foi conferido.
- Nos três pacotes, `evtMonit.xsd`, `tipos.xsd` e `xmldsig-core-schema.xsd` são **byte a byte idênticos**
  (mesmo SHA-256). A NT 08/2026 não altera o S-2220: ela altera a Tabela 19, o S-2200/S-2206 (`horContratual`,
  `tpJornada`) e o S-5001.
