# SAE — Orientações para Claude Code

## Produto
SAE = Sistema de Acompanhamento eSocial. SaaS de gestão de SST para consultorias e empresas. Objetivo imediato: MVP de transmissão de eventos SST ao eSocial, começando por S-2220, depois S-2240. S-2210 fica para etapa posterior. Não antecipar dashboard sofisticado, planos comerciais ou automações não essenciais ao MVP.

## Organização de trabalho
- O responsável humano define requisitos e autoriza mudanças. ChatGPT ajuda a especificar/revisar. Claude Code inspeciona o repositório, implementa mudanças autorizadas e relata testes.
- **NÃO fazer git push, merge, release, deploy, publicar versões nem executar migrations destrutivas.** Toda publicação e integração é manual pelo responsável humano.
- Não executar mudanças de código na primeira tarefa (auditoria). Não editar arquivos até haver autorização expressa para um escopo específico.
- Não apagar bancos, tabelas ou dados; proibir `migrate:fresh`, `db:wipe`, `DROP` e alterações destrutivas sem aprovação específica.
- Trabalhar em branch de funcionalidade aprovada, mantendo alterações pequenas e auditáveis. Não alterar branches existentes sem autorização. Ao concluir, informar diff, comandos executados, resultados, riscos e pendências.
- Não revelar, copiar para logs, commits ou respostas segredos de `.env`, certificados `.pfx/.p12`, chaves, senhas, CPF ou dados de saúde reais. Usar dados fictícios nos testes.
- Se faltarem arquivos, documentos XML/XSD, detalhes de certificados ou permissões, relatar precisamente o que falta e pedir ao responsável. Não inventar integrações, endpoints ou campos.

## Stack e legado
- Backend Laravel/PHP + MySQL; frontend Vue 3 + Pinia + Vue Router + Tailwind; autenticação existente e componentes de layout herdados do X Flow.
- Verificar versões reais no repositório antes de assumir Laravel 12, pacotes ou arquitetura de fila.
- Preservar login, layouts, tema claro/escuro, componentes compartilhados, contratos de API e código funcional, salvo autorização de refatoração.
- MySQL: dar nomes curtos e explícitos a índices e chaves estrangeiras (limite de 64 caracteres).

## Modelo de contas e domínio
- `companies` representa a conta assinante/contexto multi-tenant; **não** confundir com empresas gerenciadas.
- `managed_companies` representa as empresas-clientes do assinante.
- Trabalhador é identificado pelo CPF dentro da conta; pode existir sem vínculo, ter vínculos com empresas diferentes e múltiplos vínculos históricos na mesma empresa.
- Na mesma empresa, um colaborador não deve ter dois vínculos vigentes simultâneos. Matrícula é opcional no cadastro inicial. Preservar histórico por vínculo, jamais misturar exames de matrículas diferentes.
- Menu Empresas: dados cadastrais de empresas, colaboradores e equipe. Menu ASOs: operação de exames, status, novos vínculos e movimentações. Preservar a separação.
- Importações de Excel: prévia, correções, comparação com registros existentes e confirmação explícita; nunca sobrescrever históricos silenciosamente.
- Valores `NA`, `PENDENTE` e `A VENCER` na planilha não comprovam realização de exame. Data de exame não comprova transmissão eSocial.
- Situação do vínculo, situação do ASO e situação da transmissão são dimensões separadas.

## MVP S-2220 — princípios
- Inspecionar primeiro o protótipo/microsserviço eSocial já existente, se presente, antes de implementar novamente.
- Validar campos requeridos contra leiaute/XSD/MOS e Manual do Desenvolvedor oficiais e **vigentes para o ambiente e data**, incluindo mudanças da NT 08/2026 quando aplicáveis.
- Planejar fluxo: operador escolhe empresa/vínculo/ASO -> complementa dados requeridos -> valida -> gera XML -> assina -> envia a produção restrita -> consulta processamento -> registra protocolo/recibo/rejeições, com auditoria.
- Separar produção restrita e produção; transmissão real em produção somente após aprovação expressa.
- Certificados digitais e procurações: guardar arquivos e senhas de modo seguro, nunca passar senha em argumentos visíveis, logs ou código fonte. Não presumir autorização do assinante para transmitir em nome de cliente.
- Suportar idempotência, retentativas seguras, controle de concorrência, validação XSD, rastreabilidade e tratamento de rejeições, sem transmitir duplicadamente.
- Não marcar `aceito` apenas porque a requisição HTTP teve sucesso; considerar processamento/retorno oficial.
- Não implementar S-2240 nem S-2210 antes de aprovação do fluxo S-2220.

## Qualidade e entrega
- Priorizar testes automatizados: segregação tenant, vínculos, transmissão, XML/XSD, status, duplicidade, falhas e retries.
- Implementação incremental e reversível. Documentar alterações de schema, migrations, rollback e impacto na importação existente.
- Ao finalizar qualquer tarefa, entregar: resumo, arquivos alterados, testes executados e resultados, riscos, passos manuais, pendências e perguntas objetivas.

## Referências oficiais
- https://www.gov.br/esocial/pt-br/documentacao-tecnica/documentacao-tecnica
- https://www.gov.br/esocial/pt-br/acesso-ao-sistema/ambiente-de-producao-restrita/ambiente-de-producao-restrita/

## Observação
Este arquivo estabelece decisões de produto e restrições; não é prova de que cada funcionalidade já existe. Sempre conferir o código atual antes de afirmar implementação.
