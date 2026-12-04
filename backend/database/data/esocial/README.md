# Tabelas de referência do eSocial (dados oficiais)

Extraídas **sem alteração de conteúdo** do Anexo I do leiaute oficial:

- Fonte: https://www.gov.br/esocial/pt-br/documentacao-tecnica/leiautes-esocial-versao-s-1-3-nt-08-2026/tabelas.html
  ("Leiautes do eSocial v. S-1.3 - Anexo I - Tabelas (cons. até NT 08.2026)")
- Baixado em 04/12/2026. SHA-256 do HTML: `d2e19152ab4c933cdd8e81f3c77c1e5c8a75e24bd3d7e8c282c2bb28e8428a4e`
- Extração: leitura do DOM das tabelas `#27` e `#01` (texto das células com espaços normalizados).

| Arquivo | Conteúdo | Linhas | SHA-256 |
|---|---|---|---|
| `tabela_27_procedimentos.csv` | Tabela 27 - Procedimentos Diagnósticos (`codigo`, `descricao`) | 1.450 | `91fcb0a695b62171ad5ef33cfe7086d6999167da0781b79863d1f7ecd27891b6` |
| `tabela_01_categorias.csv` | Tabela 01 - Categorias de Trabalhadores (`codigo`, `grupo`, `descricao`, `inicio`, `termino`) | 47 | `2f830765fe173c8e9c89dc993f2011f670930ab689a4c303a68ac534b6799aee` |

Carga no banco: `php artisan db:seed --class=EsocialReferenceTablesSeeder`.
O seeder é idempotente: insere ou atualiza pelo código e **nunca apaga** registros.

Para atualizar após uma nova Nota Técnica: baixar o novo `tabelas.html`, repetir a extração,
substituir os CSVs, atualizar esta tabela de hashes e `SOURCE_VERSION` no seeder.
