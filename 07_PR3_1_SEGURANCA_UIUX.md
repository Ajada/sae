# PR 3.1 — Estabilização de certificados e UI/UX (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp`. Sem commit, push, merge ou deploy. Sem assinatura XML nem transmissão.
Sem certificados reais e sem operação no banco de desenvolvimento: testes MySQL e demonstração usaram só o banco isolado `sae_testing`.

## 1. O botão invisível no light mode: problema e causa

**Sintoma:** "Cadastrar certificado" (`BaseButton` variante `primary`) aparecia no dark e sumia no light.

**Causa raiz** (ela afeta a aplicação inteira, não só esse botão):
1. **O Tailwind não estava sendo compilado.**
   - O pacote `@tailwindcss/vite` está instalado, mas não estava registrado em `app/vite.config.js`, e não há `postcss.config`.
   - O CSS final continha as diretivas cruas (`@tailwind utilities`, `@theme`).
   - Os utilitários comuns (`flex`, `rounded-xl`, `text-white`…) só funcionavam porque vinham do CSS **pré-compilado do Flowbite** (`@import "flowbite"`).
2. **Por isso, nenhuma classe do tema do S.A.E era gerada** (`bg-app-primary`, `text-app-muted`, `border-app-border`… cerca de 600 usos).
   - Muitas pareciam funcionar só por herança: a cor do texto vem do `body` e a borda vinha de uma regra global `*`.
   - O `bg-app-primary` não tinha esse "socorro": o botão ficava **sem fundo**, sobrando só o `text-white`. Isso dá branco sobre o fundo claro (**1,07:1**, invisível) no light, e branco sobre o fundo escuro (visível) no dark.
3. **O `@theme` usava `<alpha-value>`,** sintaxe do Tailwind **v3**. O projeto usa o **v4.3.0**, então mesmo compilado o valor seria inválido.
4. **A variante `dark:` do Tailwind v4 segue a preferência do sistema operacional por padrão.** O S.A.E usa a classe `.dark` no `<html>`, então ela também precisava de configuração.
5. **Havia cor fixa de texto (`text-white`) em fundos que mudam com o tema:** o primário fica azul claro no dark.

## 2. Correções realizadas

**Base de estilos (causa raiz)**
- `app/vite.config.js`: registra `tailwindcss()` (`@tailwindcss/vite`).
- `app/src/assets/styles/main.css`:
  - `@theme inline` com `rgb(var(--token))`: as cores acompanham o tema e aceitam opacidade, por exemplo `bg-app-primary/10` com fallback e `color-mix`;
  - `@custom-variant dark (&:where(.dark, .dark *))`;
  - estilos base em `@layer base`;
  - foco visível global (`:focus-visible`);
  - `prefers-reduced-motion`.
  - **Removido o `@import "flowbite"`:** só o CSS era usado, nenhum componente ou JS. O CSS final caiu de ~222 KB para ~50 KB. O pacote continua no `package.json`.
- `app/src/assets/styles/theme.css`:
  - tokens novos: `surface-sunken`, `border-strong`, `primary-strong`, `on-primary`, `on-danger`, `focus`, `shadow-color` e `color-scheme`;
  - verde e âmbar do light escurecidos para atingir o contraste AA;
  - fundo do light levemente acinzentado, com superfícies brancas, para dar hierarquia.

**Linguagem das autorizações (item 4)**

| Antes | Agora |
|---|---|
| "Credencial apta" / "Sem credencial apta" | **"Pré-requisitos locais atendidos"** / **"Pré-requisitos locais pendentes"**, sempre acompanhado de **"Validação oficial não realizada"** |
| "Titularidade conferida" | **"Titularidade conferida localmente"** |
| "Declarada" | **"Procuração declarada"** |
| "Validada" | **"Procuração conferida por gestor"**; o botão passou de "Validar" para **"Registrar conferência"** |
| "Não verificada" | **"Procuração não verificada"** |

- A tabela de autorizações ganhou as colunas **"Verificação local"** e **"Validação oficial"** (sempre "Não realizada").
- A API passou a expor `local_check` (`titularity_checked_locally`, `proxy_declared`, `proxy_checked_by_manager`, `proxy_not_verified`, `revoked`) e `official_validation: "not_performed"`.
- A visão por empresa expõe `local_prerequisites_met`. O campo `usable` foi mantido por compatibilidade.
- **Nenhuma consulta externa ao eSocial foi implementada.**

**Prompts nativos (item 5):** os três `window.prompt` da tela de Certificados foram trocados pelo novo `ConfirmDialog`. Ele tem:
- confirmação e cancelamento;
- motivo com tamanho mínimo e contador;
- estado de carregamento e erro da API dentro do diálogo;
- Esc e foco preso no diálogo;
- revogação de certificado e de autorização com aviso **"Operação irreversível no S.A.E"** e caixa de ciência obrigatória.

## 3. Componentes compartilhados modificados

| Componente | Mudança |
|---|---|
| `shared/components/buttons/BaseButton.vue` | Variantes `primary`, `secondary`, `outline`, `ghost`, `danger` e `danger-soft`, todas com tokens (texto `on-primary` e `on-danger` em vez de `text-white`). Estados `enabled:hover`, `active` (pressiona 1 px), `focus-visible` (contorno com token de foco) e `disabled` (sem efeito de hover). Tamanho `icon` (quadrado, exige `aria-label`). `aria-busy` no carregamento. Atributos repassados sem duplicar a classe |
| `shared/components/overlay/BaseDrawer.vue` | Mesma API. Agora com `role="dialog"`/`aria-modal`/`aria-labelledby`, Esc fecha, foco vai para o primeiro campo e fica preso no painel, volta ao elemento de origem ao fechar, rolagem do fundo bloqueada, altura `100dvh`, transição discreta (desliza 24 px) e sombra pelo token |
| `shared/components/overlay/ConfirmDialog.vue` | **Novo.** Diálogo reutilizável (`role="alertdialog"`) |
| `shared/components/feedback/BaseAlert.vue` | O "info" deixou de usar azul fixo (`blue-500/700/300`) e passou a usar tokens. `role` alert/status. Slot opcional |
| `shared/components/forms/BaseInput.vue`, `BasePasswordInput.vue` | Borda `border-strong`, anel de foco mais visível, `aria-invalid`, `aria-describedby` ligando o erro ao campo, fonte de 16 px no celular (sem zoom no iOS). Botão de mostrar/ocultar senha com `aria-label` e `aria-pressed` |
| `shared/components/layout/ThemeToggle.vue` | `aria-label` e `title` ("Usar tema claro/escuro") |
| `shared/components/feedback/LoadingSpinner.vue` | `role="status"` com rótulo |
| `shared/components/ViewModeToggle.vue` | Opção selecionada com `primary-soft` (mais clara nos dois temas) |
| `shared/components/logo/AppLogo.vue`, `layouts/PublicLayout.vue` | `text-white` → `text-app-on-primary` |
| `managed-companies/pages/AsoMonitoringPage.vue` | Erro com `red-400/500` fixo → tokens `danger` |
| `managed-companies/pages/AsoCompanyPage.vue`, `components/AsoS2220Panel.vue` | Texto dos botões primários: `--color-bg` → `--color-on-primary` |
| `credentials/pages/CredentialsPage.vue` | Botões próprios (`.cred-button`) trocados por `BaseButton` (`secondary`, `outline`, `danger-soft`); diálogos e novos textos |

**Efeito esperado em Empresas, ASOs e Certificados:** como as classes do tema passam a ser geradas de fato, superfícies, bordas, opacidades e estados de hover e foco desenhados nas telas passam a aparecer como foram escritos. **Recomendo revisão visual geral** (seção 6).

## 4. Ajustes de segurança (certificados)

`DigitalCertificateVault` foi reestruturado com a regra "o banco decide, o disco segue":

| Situação | Antes (PR 3) | Agora |
|---|---|---|
| Revogação com falha do banco | O arquivo era apagado **dentro** da transação. No rollback, o certificado continuava "ativo" **sem arquivo** | Nenhum arquivo é apagado antes do commit. Rollback = certificado intacto e utilizável (testado) |
| Bloqueio na revogação | Status + exclusão do arquivo | Status `revoked` **e** chave de dados e senha anuladas **na mesma transação**: bloqueio imediato e atômico (sem a chave, o arquivo cifrado é inútil) |
| Substituição com falha do banco | Podia apagar o arquivo antigo e desfazer o registro | O arquivo novo é gravado antes; se a transação falha, ele é descartado (compensação). O antigo segue ativo e íntegro (testado) |
| Falha ao apagar arquivo após o commit | — | O registro fica com a exclusão pendente (status inativo, caminho preenchido). Aviso no log **sem segredos** (`certificate.purge_pending`, só o uuid e a classe do erro). `php artisan sae:certificates-purge` conclui; pode ser repetido (idempotente) |
| Falha ao gravar no cadastro | Exceção genérica | `storage_failure` (500) e **nenhum** registro criado |
| Arquivo órfão (cadastro com falha e limpeza falhando) | Ficava no disco | `sae:certificates-purge --orphans` remove arquivos sem registro. **Nunca** remove arquivo de certificado ativo (testado) |
| Uso com objeto desatualizado | `withPkcs12()` confiava no objeto recebido | `withPkcs12()` relê o registro no banco antes de abrir: revogado = recusado |
| Histórico | Mantido | Mantido: metadados, motivo e auditoria (`certificate.created`, `.replaced`, `.revoked`) |

## 5. Testes e resultados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite em memória) | **OK — 181 testes, 818 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 181 testes, 818 asserções** |
| `npx vite build` (saída na pasta temporária) | OK. CSS principal de ~222 KB para ~50 KB; classes do tema geradas (`.bg-app-primary{background-color:rgb(var(--color-primary))}`) |
| Contraste WCAG calculado a partir dos tokens (script na pasta temporária) | **0 falhas** nos dois temas (13 combinações cada: botões, textos, alertas, foco). Antes: 1,07:1 no botão primário do light |
| Integração real API ↔ frontend (ambiente de demonstração isolado) | Servidor de desenvolvimento do Vite compilando todas as telas e componentes alterados; login via cookie do Sanctum; `overview` e `certificates` com os novos campos; nenhum segredo nas respostas |

**Testes novos (8):**
- `CertificateFailureRecoveryTest` (7): falha do banco no cadastro (sem arquivo órfão); falha de gravação (sem registro); falha do banco na substituição (antigo continua ativo e íntegro, autorizações intactas); falha de exclusão após substituir (pendente e depois concluída pelo comando); falha do banco na revogação (certificado intacto); revogação com falha de exclusão (bloqueio imediato, objeto desatualizado recusado, log sem segredos, comando repetível, histórico preservado); limpeza de órfãos sem tocar no ativo.
- `TransmissionAuthorizationTest`: `test_local_check_labels_distinguish_titularity_declaration_and_manager_check`, mais as asserções novas da visão geral.

**Verificação no navegador: NÃO REALIZADA.**
- A extensão Claude in Chrome não estava conectada ("Browser extension is not connected").
- Os servidores de demonstração (backend em `sae_testing` e Vite) chegaram a subir e responder, mas a inspeção visual dos dois temas **depende do checklist manual abaixo**.

## 6. Checklist de validação no navegador

Rodar `yarn dev` (ou `npm run dev`) no `app/` **depois** destas mudanças. O `vite.config.js` mudou: é preciso reiniciar o servidor do Vite.

**Causa raiz (os dois temas)**
- [ ] **Light:** em Certificados, "Cadastrar certificado" aparece com fundo azul e texto branco legível. "Nova autorização" aparece com borda e fundo de superfície.
- [ ] **Dark:** o mesmo botão aparece com fundo azul claro e **texto escuro**, não branco.
- [ ] Alternar o tema pelo botão do topo, sem recarregar a página: todas as cores mudam juntas.
- [ ] Os componentes com `dark:` (ex.: sombra dos cards) só mudam pelo botão de tema, não pela preferência do sistema.

**Botões (Empresas, ASOs, Certificados)**
- [ ] `primary`, `secondary`, `outline` e `danger-soft` legíveis nos dois temas; hover muda borda ou fundo; clique "afunda" 1 px.
- [ ] Navegar com Tab: contorno de foco visível em botões, links, inputs e selects; ele não aparece ao clicar com o mouse.
- [ ] Botões desativados ficam esmaecidos e sem efeito de hover.

**Drawers e diálogo**
- [ ] Empresas › Nova/Editar empresa e Certificados › Cadastrar: o drawer desliza, o foco vai para o primeiro campo, Tab não sai do painel, Esc fecha e o foco volta ao botão de origem; a página de fundo não rola.
- [ ] Certificados › Revogar: o diálogo mostra o aviso **"Operação irreversível no S.A.E"**; o botão só habilita com motivo de 5 ou mais caracteres **e** a ciência marcada; erro da API aparece dentro do diálogo; Cancelar e Esc fecham.
- [ ] Autorização de representação › "Registrar conferência": exige pelo menos 10 caracteres; depois aparece "Procuração conferida por gestor".

**Linguagem**
- [ ] Situação por empresa: "Pré-requisitos locais atendidos" ou "pendentes", sempre acompanhado de "Validação oficial não realizada".
- [ ] A tabela de autorizações mostra as colunas "Verificação local" e "Validação oficial = Não realizada".

**Regressão geral (classes do tema agora ativas)**
- [ ] Dashboard, Empresas, Equipe, Importação, ASOs (monitoramento e drawer), Certificados e Login nos **dois** temas: nenhum texto ilegível, nenhum fundo inesperado e nenhum layout quebrado no desktop e no celular (~375 px).
- [ ] O módulo Contatos (legado do X Flow, fora do MVP) ainda tem `bg-white`/`#ffffff` fixos: verificar se é usado.

## 7. Diff para revisão

O PR 3 **ainda não foi commitado**, por isso parte dos arquivos aparece junto. Os exclusivos do PR 3.1 são:
- **Frontend (modificados):**
  - `app/vite.config.js`
  - `src/assets/styles/{main.css,theme.css}`
  - `src/shared/components/{buttons/BaseButton.vue, overlay/BaseDrawer.vue, feedback/BaseAlert.vue, feedback/LoadingSpinner.vue, forms/BaseInput.vue, forms/BasePasswordInput.vue, layout/ThemeToggle.vue, logo/AppLogo.vue, ViewModeToggle.vue}`
  - `src/layouts/PublicLayout.vue`
  - `src/modules/managed-companies/{pages/AsoMonitoringPage.vue, pages/AsoCompanyPage.vue, components/AsoS2220Panel.vue}`
- **Frontend (novo):** `src/shared/components/overlay/ConfirmDialog.vue`.
- **Frontend (alterados, criados no PR 3):** `src/modules/credentials/pages/CredentialsPage.vue`, `src/modules/credentials/utils/format.js`.
- **Backend (reescrito):** `app/Services/Credentials/DigitalCertificateVault.php`.
- **Backend (novo):** `app/Console/Commands/PurgeCertificateFilesCommand.php`.
- **Backend (ajustados):** `app/Models/TransmissionAuthorization.php` (`localCheck()`), `app/Http/Controllers/Api/TransmissionAuthorizationController.php` (campos e mensagens), `app/Services/Credentials/TransmissionAuthorizationService.php` (texto).
- **Testes:** `tests/Feature/Credentials/CertificateFailureRecoveryTest.php` (novo), `tests/Feature/Credentials/TransmissionAuthorizationTest.php` (ampliado).
- **Não são deste PR:** `backend-novas-alteracoes.zip` e `managed-companies-novas-alteracoes-fron.zip` aparecem como **removidos** no `git status`. Não fui eu; já estavam assim no início desta tarefa.

```bash
git diff -- app/vite.config.js app/src/assets/styles app/src/shared app/src/layouts app/src/modules/managed-companies
git diff -- backend/app/Services/Credentials backend/app/Models/TransmissionAuthorization.php
git status --short --untracked-files=all
```

## 8. Pendências antes do PR 4 (assinatura XML)

1. **Validação visual manual** (seção 6) nos dois temas, já que o Tailwind passou a compilar a aplicação inteira.
2. **CORS:** `config/cors.php` permite `'*'` com `supports_credentials = true`, o que faz qualquer origem ser aceita com credenciais. Hoje o risco é atenuado pelo cookie `SameSite=lax`. Recomendo restringir a `FRONTEND_URL` antes de publicar. **Não alterado** (fora do escopo, pode afetar o ambiente atual).
3. **Flowbite:** remover o pacote do `package.json` após a validação visual. Ele não é mais importado.
4. **ESLint:** a dependência `vue-eslint-parser` continua ausente, problema anterior.
5. **Agendamento da limpeza:** decidir se `sae:certificates-purge` roda agendado (ex.: diário) ou só manualmente.
6. **KEK, migrations e banco de desenvolvimento:** seguem os procedimentos manuais do relatório 06.
7. **Oportunidades de redesign para uma etapa posterior** (não feitas agora para não ampliar o escopo):
   - um componente `BaseBadge`/`StatusPill`, para unificar os selos locais (`cred-badge`, `sae-aso-status`, `s2220-badge`);
   - um componente `BaseSelect`/`BaseTextarea`, para unificar os inputs locais (`sae-aso-input`, `s2220-field`, `cred-field`);
   - trocar o drawer próprio de `AsoCompanyPage` pelo `BaseDrawer` com slot de "visões";
   - tabela responsiva compartilhada (cartões no celular);
   - escala tipográfica e espaçamentos como tokens;
   - revisar o módulo Contatos (cores fixas) ou removê-lo do MVP.
