# PR 0 — Segurança e preparação de testes (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/pr0-seguranca-testes` (criada a partir de `feat/mvp`). Sem commit, push, merge ou deploy.

## 1. Segurança

### 1.1 Rota pública `/cript` removida
- `backend/routes/web.php` registrava `GET /cript`, sem autenticação, com um segredo em texto puro
  (37 caracteres) passado a `Crypt::encryptString()` e exibido via `dd()`.
- A rota e o literal foram removidos. O arquivo agora não registra rotas.
- Teste de regressão: `tests/Feature/ExampleTest::test_removed_diagnostic_route_is_not_exposed` (espera 404).

### 1.2 Outras referências ao segredo (valor NÃO reproduzido)
Busca feita comparando o valor sem imprimi-lo, em `C:\z1_softwares\xsolution\*` (exceto `vendor/`, `node_modules/`, `.git/`):

| Local | Situação |
|---|---|
| `S.A.E/backend/routes/web.php` | Removido neste PR |
| `S.A.E` — histórico git | Presente nos commits `603dca0` (first commit) e `78148cb`. **Remover o arquivo não apaga o histórico.** O remoto `origin` (GitHub) provavelmente já contém esses commits (não verificado). |
| `x_flow/backend/.env`, linha 60 | Linha de comentário contendo o valor. Arquivo não rastreado pelo git do x_flow. Não alterado (fora do escopo autorizado). |
| `x_flow/backend/routes/web.php` + histórico do x_flow (1 commit) | Mesma rota/segredo no projeto de origem (X Flow). Não alterado. |
| `esocial-connector`, `api-certificador`, `plataforma-x` | Nenhuma ocorrência no conteúdo nem no histórico. |

Incidente de auditoria: durante a busca, um filtro de shell mal ajustado exibiu a linha do `x_flow/backend/.env` na saída local da ferramenta do agente. O valor não foi gravado em arquivos, commits ou documentação, mas deve ser tratado como exposto (já estava, pelo histórico git).

### 1.3 Procedimento manual de substituição (responsável humano)
O agente não tem acesso nem autorização para rotacionar credenciais.

1. **Identificar o uso do segredo.** O padrão `Crypt::encryptString` sugere senha de serviço externo guardada cifrada no banco
   (ex.: senha SMTP de `delivery_providers` do X Flow). Confirmar qual sistema/conta usa esse valor.
2. **Trocar a credencial na origem** (painel do provedor SMTP/serviço) por uma nova senha forte.
3. **Atualizar onde ela é usada**, pela própria aplicação (ex.: editar o provedor de envio pela UI, que regrava o valor cifrado), sem colar a senha em código, commits, logs ou chat.
4. **Remover a linha comentada** de `x_flow/backend/.env` e a rota `/cript` do `x_flow/backend/routes/web.php` (repositório X Flow).
5. **Verificar se `/cript` foi publicada** em algum ambiente acessível (SAE ou X Flow). Se sim, revisar logs de acesso a `/cript` desde 16/11/2026.
6. **Histórico git (decisão do responsável).** Se o repositório remoto for público ou compartilhado com terceiros, avaliar reescrita do histórico (`git filter-repo`) + force-push coordenado. Isso **não** substitui a troca da credencial e exige alinhamento com todos que clonaram o repositório. O agente não executará essa operação.
7. **`APP_KEY`.** A rota só expunha o texto cifrado, não a `APP_KEY`. Não há indício de comprometimento da chave; rotacioná-la invalidaria dados cifrados existentes, então **não** é recomendado sem outro motivo.

## 2. Testes

### 2.1 Estratégia
- **Padrão: SQLite em memória** (já configurado em `phpunit.xml`). Cada execução cria o schema do zero em memória; nenhum arquivo ou servidor de banco é tocado.
- **Compatibilidade das migrations:** as duas migrations com SQL exclusivo de MySQL passaram a verificar o driver.
  - `2026_11_18_191307_fix_team_import_batches_expires_at`: em MySQL executa exatamente o mesmo `ALTER ... MODIFY`; nos demais drivers não faz nada (a coluna original já é `NOT NULL` e sem auto-update).
  - `2026_11_23_000007_allow_unknown_esocial_status_on_asos`: em MySQL executa exatamente o mesmo `ALTER`; nos demais usa `->nullable()->default(null)->change()`.
  - **Impacto em bancos existentes: nenhum.** As migrations já aplicadas não rodam novamente, e o caminho MySQL é byte a byte o mesmo comando.
- **Trava de segurança em `tests/TestCase.php` (`setUpTraits`)**, executada antes do `RefreshDatabase`:
  - exige `APP_ENV=testing`;
  - recusa configuração em cache (`bootstrap/cache/config.php` ignoraria o `phpunit.xml`);
  - só aceita SQLite `:memory:` ou um banco cujo nome termine em `_test`/`_testing`.
  - Verificado: forçando `DB_CONNECTION=mysql DB_DATABASE=guard_probe_nonexistent`, os 17 testes que usam a aplicação foram recusados antes de qualquer conexão.
  - Observação técnica: o hook `beforeRefreshingDatabase()` **não** funciona na classe base, porque o trait `RefreshDatabase` declara o mesmo método e o sobrepõe. Por isso a trava fica em `setUpTraits()`.
- **Opcional — MySQL dedicado (maior fidelidade a enum/índices/FK):** criar manualmente um banco vazio, por exemplo `sae_testing`, com usuário próprio sem acesso aos bancos reais, e rodar:
  `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit`.
  **Atenção:** `RefreshDatabase` executa `migrate:fresh` (apaga todas as tabelas) **nesse** banco; por isso a trava exige o sufixo `_testing`. Não executado neste PR (MySQL local estava inacessível em 127.0.0.1 e não há banco de testes criado).

### 2.2 Testes criados
- `tests/Feature/ExampleTest.php`: health check `/up` (substitui `GET /` → 404) e ausência de `/cript`.
- `tests/Concerns/BuildsTenantFixtures.php`: duas contas com dados fictícios (CNPJ/CPF de teste).
- `tests/Feature/Tenancy/TeamMemberTenantIsolationTest.php` (8 testes): listar, criar colaborador, adicionar vínculo, alterar vínculo, header `X-Company-Id` de outra conta, mesmo CPF em contas diferentes, acesso sem autenticação.
- `tests/Feature/Tenancy/AsoTenantIsolationTest.php` (7 testes): listar/criar ASO, mistura de empresa da conta A com vínculo da conta B, relatório `/aso-monitoring`, header de outra conta.

## 3. Riscos e dependências registrados (não tratados neste PR)
1. Segredo no histórico git e em `x_flow` — ver seção 1.3.
2. Isolamento por tenant continua manual em cada controller; os testes cobrem colaboradores e ASOs, não cobrem importações (`team-imports`, `asos/preview|commit`) nem `managed-companies`.
3. Módulos herdados do X Flow (contacts, messages, reminders, delivery providers, message templates, api clients) têm rotas/controllers sem migrations: não testáveis e podem gerar erro 500 em instalação nova.
4. UI de ASO com padrão "Lançado no portal" (`esocial_submitted: true`) — mistura declaração manual com status oficial. Fora do escopo (regra ocupacional/fluxo não alterado).
5. Sem unicidade em banco para ASO (vínculo + tipo + data); criação manual não checa duplicidade.
6. `employment_links.registration` aceita 80 caracteres; o leiaute eSocial aceita 30.
7. Protótipo `../esocial-connector`: chave privada PEM sem criptografia em `storage/app/tmp/` e XMLs de depuração com possíveis dados reais — recomenda-se que o responsável apague esses arquivos com segurança e não os reutilize.
8. `ext-soap` ausente no PHP local.
9. Produção restrita: possível exigência de S-1000/S-2200 prévios para aceitar S-2220 (não verificado).
10. Conteúdo da NT 08/2026 sobre S-2220 ainda não validado.
