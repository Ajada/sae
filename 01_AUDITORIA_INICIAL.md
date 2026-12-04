# PRIMEIRA TAREFA — Auditoria somente leitura do SAE para MVP eSocial

Você é o agente de implementação do SAE. Leia o `CLAUDE.md` da raiz e faça APENAS análise do repositório. **Não modifique arquivos; não faça commits, push, merge, deploy, migrations nem chamadas reais ao eSocial.** Não imprima valores de segredos.

## Objetivo
Produzir um mapa factual do estado atual do SAE e um plano de implementação do MVP para transmitir S-2220 em ambiente de produção restrita, com mínimo de retrabalho e impacto no sistema existente.

## Verificações obrigatórias
1. Identifique versões de Laravel, Vue, MySQL/configurações relevantes e dependências de XML, assinatura, SOAP, certificados, filas e testes.
2. Mapeie autenticação, middleware/contexto multi-tenant, tabelas `companies` e `managed_companies`, `employees`, `employment_links`, `asos`, imports, API routes e serviços.
3. Mapeie o fluxo de ASO atual: criação, importação Excel, associação ao vínculo, periodicidade, situação de transmissão, persistência e auditoria.
4. Procure código antigo existente de eSocial, S-2220, S-2240, PKCS#12, XML, envio, consulta e recibo. Relate localização e qualidade, sem assumir que é utilizável.
5. Faça uma matriz: campos exigidos pelo S-2220 vigente versus dados efetivamente disponíveis no banco e na UI; marque lacunas e dependências. Use documentação oficial e indique versão e data; se não houver acesso à documentação, sinalize que a validação normativa está pendente.
6. Avalie riscos de privacidade/segredos, isolamento entre assinantes, autorização de procuração, duplicidade e status de processamento.
7. Levante os testes disponíveis e os cenários essenciais que faltam, priorizando um envio completo com recibo oficial em produção restrita.
8. Proponha um plano incremental com PRs/tarefas pequenas: cadastros complementares, certificado digital, XML/XSD, assinatura, envio/consulta, status/recibos, testes ponta a ponta.
9. Informe quais arquivos, XMLs, XSDs, certificados de TESTE ou documentação antiga o responsável precisará fornecer. Não solicite segredo em texto de chat.

## Formato de resposta
A. Diagnóstico executivo (máximo 15 linhas)
B. Inventário de arquivos, rotas, tabelas e serviços (com caminhos reais)
C. Matriz de lacunas S-2220 x SAE
D. Riscos e bloqueios ordenados por gravidade
E. Plano MVP em entregas pequenas e critérios de aceite verificáveis
F. Primeiro PR recomendado, com escopo delimitado (SEM IMPLEMENTAR)
G. Informações/arquivos que faltam

Separe explicitamente: `CONFIRMADO NO CÓDIGO`, `INFERÊNCIA` e `AINDA NÃO VERIFICADO`. Não reivindique testes que não executou.
