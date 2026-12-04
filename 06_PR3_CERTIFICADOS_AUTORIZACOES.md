# PR 3 — Certificados digitais e autorizações (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp` (base `8c53d95`). Sem commit, push, merge ou deploy. **Não há assinatura XML nem transmissão.**
Nenhum certificado real foi lido ou usado. Testes MySQL rodaram somente no banco isolado `sae_testing`.

## 1. Arquitetura

### 1.1 Entidades e papéis
| Conceito | Onde fica | Observação |
|---|---|---|
| Conta assinante | `companies` (tenant) | Dona dos certificados e das autorizações. Não existe certificado global |
| Empresa empregadora | `managed_companies` | O empregador cujos eventos serão transmitidos |
| Titular do certificado | `digital_certificates.holder_*` | Extraído do próprio certificado (ICP-Brasil: `NOME:CNPJ/CPF` no CN) |
| Transmissor | Titular do certificado usado na autorização (`transmission_authorizations.transmitter_document`) | Pode ser o próprio empregador ou um terceiro |
| Autorização / procuração | `transmission_authorizations` | `usage_type`: `own` (uso próprio) ou `representation` (representação) |

**Os dois cenários**
1. **Empresa que transmite os próprios eventos:** autorização `own`.
   - Só é aceita se o CNPJ base do titular for igual ao do empregador.
   - Fica `validated` automaticamente, pela titularidade conferida criptograficamente.
2. **Consultoria ou contabilidade:** autorização `representation`.
   - Exige modalidade (`procuracao_ecac`, `procuracao_esocial` ou `outro`), referência e, opcionalmente, vigência.

**Situação da verificação:** `not_verified` → `declared` (o operador declara) → `validated` (um gestor registra **como** conferiu).
- Nenhuma dessas situações é confirmação do eSocial.
- Nenhuma modalidade é verificada automaticamente: não presumi a existência de uma API pública para isso.

### 1.2 Camadas (backend)
```
DigitalCertificateController / TransmissionAuthorizationController   (tenant + permissão de gestor)
        │
        ├─ DigitalCertificateVault ── Pkcs12Inspector (leitura em memória)
        │        └─ EnvelopeEncryption (DEK por certificado + KEK separada)
        ├─ TransmissionAuthorizationService (regras próprio x representação; situação)
        └─ TransmissionCredentialResolver (seleção futura da credencial; não abre segredos)
```
- `TransmissionCredentialResolver::resolve(ManagedCompany)` devolve `usable`, o certificado, a autorização e os motivos. `requireFor()` lança exceção quando não há credencial utilizável.
- `DigitalCertificateVault::withPkcs12($cert, fn ($bytes, $password) => ...)` é o **único** ponto que abre o material, só em memória e depois de conferir a integridade. Fica preparado para o PR de assinatura.

**Regras do resolver** (todas obrigatórias)
- Autorização ativa, da mesma conta e da mesma empresa, dentro da vigência.
- O CNPJ retratado ainda é igual ao CNPJ atual da empresa.
- O titular do certificado é igual ao transmissor autorizado.
- Uso próprio: o CNPJ base confere. Representação: situação `validated`.
- Certificado `active`, com material, dentro da validade.

## 2. Migrations e arquivos

**Migrations** (aditivas; `down` testado no MariaDB isolado)
- `2026_12_04_100001_create_digital_certificates_table`:
  - metadados (titular, emissor, série, impressão digital SHA-256, validade);
  - material protegido (`storage_path`, `wrapped_key`, `key_id`, `encrypted_password`, `ciphertext_sha256`);
  - ciclo de vida (`active` / `replaced` / `revoked`).
- `2026_12_04_100002_create_transmission_authorizations_table`:
  - tipo de uso, documentos retratados, modalidade e referência, vigência;
  - situação de verificação com autoria e data;
  - revogação.
- FKs e índices com nomes curtos (`fk_dig_cert_*`, `fk_tx_auth_*`, `idx_*`).

**Backend — novos**
- `config/certificates.php`
- `app/Models/{DigitalCertificate,TransmissionAuthorization}.php`
- `app/Services/Credentials/{EnvelopeEncryption,Pkcs12Inspector,CertificateInfo,DigitalCertificateVault,TransmissionAuthorizationService,TransmissionCredentialResolver}.php` e `Exceptions/CredentialException.php`
- `app/Http/Controllers/Api/{DigitalCertificateController,TransmissionAuthorizationController}.php` e `Concerns/ResolvesAccountAccess.php`
- `app/Console/Commands/GenerateCertificatesKeyCommand.php` (`php artisan sae:certificates-key`)
- **Testes:** `tests/Concerns/FakeCertificates.php`, `tests/Feature/Credentials/{DigitalCertificateTest,TransmissionAuthorizationTest}.php`, `tests/Feature/Tenancy/CredentialTenantIsolationTest.php`

**Backend — modificados**
- `routes/api.php`: 10 rotas, autenticadas e com contexto de conta.
- `config/filesystems.php`: disco `certificates` (privado, `serve => false`).
- `bootstrap/app.php`: `dontFlash(['certificate_password'])`.
- `.env.example`: variáveis `CERTIFICATES_*`, vazias.

**Frontend**
- **Novos:** `app/src/modules/credentials/{routes.js, pages/CredentialsPage.vue, components/CertificateUploadDrawer.vue, components/AuthorizationDrawer.vue, services/credentials.service.js, utils/format.js}`.
- **Modificados:** `app/src/router/routes.js` (rota `/app/credenciais`) e `app/src/app/config/navigation.js` (item "Certificados" em Administração).
- O módulo de ASOs **não** foi alterado.

## 3. Segurança e gestão das chaves

| Requisito | Implementação |
|---|---|
| A1 PKCS#12 | `openssl_pkcs12_read` em memória. Exige certificado + chave privada e confere que a chave corresponde ao certificado |
| Armazenamento privado | Disco `certificates` (`storage/app/certificates`, ignorado pelo git, não servido pela web). Caminho `accounts/{conta}/{uuid}.p12.enc` |
| Criptografia em repouso | **Envelope:** DEK aleatória de 256 bits por certificado (AES-256-GCM) cifra o arquivo e a senha. A DEK é cifrada pela **KEK** |
| Separação das chaves | A KEK (`CERTIFICATES_KEK`) é **diferente da APP_KEY** (o sistema recusa se forem iguais) e não fica no banco nem no disco de certificados. Sem a KEK, o cadastro falha com erro de configuração; nunca há alternativa insegura |
| Rotação | `key_id` por certificado. `CERTIFICATES_PREVIOUS_KEKS` mantém a leitura de DEKs antigas (testado) |
| Senhas | Só no corpo do POST multipart (nunca em URL ou argumento de processo). Cifradas com a DEK. Não são reapresentadas (`dontFlash`), não constam do log nem da auditoria, e o formulário limpa o campo ao enviar ou fechar |
| Integridade | SHA-256 do conteúdo cifrado + autenticação do GCM. Adulteração → `integrity_failure` (testado) |
| Validação | Extensão `.pfx`/`.p12`, ≤ 64 KB, senha correta, chave presente e correspondente, **validade** (vencido ou ainda não válido → recusado), titular ICP-Brasil identificável e documento com dígitos verificadores corretos, sem duplicidade ativa |
| Tenant e permissão | Toda consulta filtra pela conta ativa (registro de outra conta → 404). Cadastro, substituição, revogação e validação exigem `is_owner` ou papel `owner`/`admin`; membros só consultam (403) |
| Substituir | Só o **mesmo titular** (renovação). As autorizações ativas migram para o novo certificado; o antigo fica `replaced` e tem o material descartado |
| Revogar | `revoked` + **descarte criptográfico** (apaga o arquivo e anula a DEK e a senha cifradas). Os metadados ficam no histórico |
| Auditoria | `certificate.created / replaced / revoked` e `transmission_authorization.created / validated / revoked`, só com metadados (uuid, titular, impressão digital, situação). Nunca senha, conteúdo ou chaves (testado) |
| PEM temporário | **Nenhum** PEM ou chave privada é gravado em disco. Para o PR de transmissão, recomendo `CURLOPT_SSLCERT_BLOB`/`CURLOPT_SSLKEY_BLOB` (PHP ≥ 8.1) em vez de arquivos temporários |
| Outros projetos | O `api-certificador` foi lido só como referência de código, sem abrir `.env`, `storage` ou chaves, e não foi alterado. Lá o PFX é gravado sem criptografia e a senha usa a APP_KEY; aqui as duas coisas foram corrigidas |

**Procedimento manual de implantação (responsável)**
1. Gerar a KEK: `php artisan sae:certificates-key`. O comando só exibe a chave; ele não grava nada.
2. Definir `CERTIFICATES_KEK` e `CERTIFICATES_KEK_ID` no ambiente do servidor, fora do git, com backup em cofre.
3. `php artisan migrate`.

**Atenção:** perder a KEK torna os certificados cadastrados irrecuperáveis. Nesse caso, é preciso recadastrar os arquivos.

## 4. Integração frontend

- **Menu:** Administração › **Certificados** (`/app/credenciais`).
- **Situação por empresa:** cada empresa ativa mostra "Credencial apta" ou o primeiro motivo do impedimento (vem do resolver).
- **Certificados:**
  - cartões com titular, CNPJ/CPF, validade, emissor e impressão digital resumida;
  - selo Válido / Vence em N dias / Vencido / Substituído / Revogado;
  - alertas de vencido e a vencer, e aviso quando o emissor não parece ICP-Brasil;
  - ações Substituir e Revogar (só gestores).
- **Autorizações:**
  - tabela com empresa, certificado, tipo, procuração, vigência e situação (Titularidade conferida / Validada / Declarada / Não verificada / Revogada);
  - ações Validar (pede a descrição da conferência) e Revogar.
- **Drawers** (reaproveitam o `BaseDrawer`):
  - cadastro ou substituição de certificado: arquivo, senha com `autocomplete=new-password`, limpa ao enviar ou fechar;
  - nova autorização: sugere "uso próprio" ou "representação" pela titularidade e avisa quando a combinação é incompatível.
- **Membros sem permissão:** veem uma mensagem informativa e nenhum botão de gestão.
- `vite build` concluído sem erros.

## 5. Resultados dos testes

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite em memória) | **OK — 173 testes, 747 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB isolado) | **OK — 173 testes, 747 asserções** |
| `migrate:rollback --step=2` + `migrate` em `sae_testing` | OK |
| `npx vite build` (saída na pasta temporária) | OK |

São 31 testes novos. Todos os certificados são gerados durante o teste (autoassinados, com `openssl.cnf` mínimo temporário), e a KEK de teste é aleatória a cada execução.

| Cenário pedido | Teste(s) |
|---|---|
| Isolamento entre contas | `CredentialTenantIsolationTest` (listagens, leitura, substituição, revogação, validação, cabeçalho de outra conta, sem login) |
| Credencial de outra conta | `test_credential_of_other_account_cannot_be_used_in_authorizations` (certificado de B para empresa de A e vice-versa → 404) |
| Certificado vencido | `test_expired_certificate_is_rejected_and_nothing_is_stored`, `test_expired_or_revoked_credentials_make_authorization_unusable` |
| PKCS#12 inválido | `test_invalid_pkcs12_file_is_rejected` (bytes aleatórios; extensão errada) |
| Senha incorreta | `test_wrong_password_is_rejected_without_leaking_it` (nem na resposta, nem nos logs, nem na auditoria) |
| Substituído ou revogado | `test_replacement_keeps_history_moves_authorizations_and_shreds_old_material`, `test_replacement_with_other_holder_is_refused`, `test_revocation_shreds_material_and_blocks_use`, `test_revoked_certificate_blocks_its_authorization` |
| Uso sem autorização correspondente | `test_certificate_without_matching_authorization_cannot_be_used` (inclusive outra empresa da mesma conta), `test_declared_representation_is_not_usable_until_validated` |
| Segredos fora de respostas e logs | `test_valid_certificate_is_stored_encrypted_and_only_metadata_is_returned`, `test_no_secrets_in_listing_audit_or_logs` |
| Extras | integridade (adulteração), rotação da KEK, KEK ausente ou igual à APP_KEY, duplicidade, titular não identificável, documento inválido, permissão de membro, CNPJ da empresa alterado, visão geral sem segredos |

## 6. Checklist visual (navegador)

Pré-requisitos (manual):
- KEK de **desenvolvimento** no `.env` (`php artisan sae:certificates-key`);
- `php artisan migrate` no banco de desenvolvimento, com backup;
- um certificado **de teste**, nunca um real de cliente. Para gerar um fictício: `openssl req -x509 -newkey rsa:2048 -subj "/CN=EMPRESA TESTE:11222333000181" ...` e `openssl pkcs12 -export ...`.

**Navegação e permissões**
- [ ] O menu Administração mostra **Certificados** e abre "Certificados e autorizações".
- [ ] Com usuário não dono, aparece o aviso de somente consulta e não há botões de cadastrar, substituir, revogar ou validar.

**Cadastro de certificado**
- [ ] Cadastrar com a senha correta: o cartão mostra titular, CNPJ, validade e "Válido". A senha não aparece em lugar nenhum.
- [ ] Senha errada → mensagem "Senha do certificado incorreta".
- [ ] Arquivo `.txt` → recusado no próprio formulário. Arquivo corrompido com extensão `.pfx` → "Arquivo inválido".
- [ ] Certificado vencido → "Certificado vencido em …" e nada é cadastrado.
- [ ] Na aba Rede: a senha segue só no corpo do POST multipart; nenhuma resposta contém senha, caminho de arquivo ou chave.

**Autorizações**
- [ ] Nova autorização com o certificado do próprio empregador → "Uso próprio", situação "Titularidade conferida"; a empresa passa a "Credencial apta".
- [ ] Certificado de terceiro em "Uso próprio" → aviso de incompatibilidade e botão desativado.
- [ ] Representação com referência e declaração → "Declarada"; a empresa segue "Sem credencial apta" com o motivo.
- [ ] "Validar" com descrição de pelo menos 10 caracteres → "Validada"; a empresa vira "Credencial apta".

**Substituição e revogação**
- [ ] Substituir pelo mesmo titular: o antigo fica "Substituído" e a autorização continua válida no novo.
- [ ] Substituir por outro titular → recusado.
- [ ] Revogar (com motivo): selo "Revogado", e a empresa volta a "Sem credencial apta".

**Situações de validade**
- [ ] Certificado com menos de 30 dias de validade mostra "Vence em N dias" e um alerta amarelo.
- [ ] Emissor não ICP-Brasil (certificado de teste) mostra o aviso correspondente.

## 7. Riscos e limitações

1. **Cadeia ICP-Brasil não verificada:** só há um indício pelo nome do emissor. A recusa definitiva acontece no eSocial. É possível evoluir com o repositório oficial de ACs.
2. **Validação de procuração é humana:** não há verificação automática no e-CAC/eSocial; "validada" significa conferência registrada por um gestor. O resolver bloqueia representações apenas declaradas.
3. **A1 apenas:** A3 (token ou cartão) não é suportado, porque exige assinatura no cliente.
4. **Algoritmos legados:** PFX antigos com RC2/40-bit podem falhar no OpenSSL 3 (`unsupported_algorithm`). A orientação é reexportar com AES. O `legacy.dll` do XAMPP não foi habilitado.
5. **Memória do PHP:** não dá para zerar strings com segurança (sem `sodium_memzero`); os segredos ficam em memória durante a requisição. O PHP grava temporariamente o upload no diretório temporário do sistema (o PFX continua protegido pela própria senha) e apaga ao fim da requisição.
6. **KEK em variável de ambiente:** adequada para o MVP. Em produção, recomenda-se um cofre (KMS/Vault). A classe `EnvelopeEncryption` isola esse ponto de troca.
7. **Papéis:** só existem `owner` e `member` no sistema; `admin` foi previsto na configuração. Não há tela de gestão de papéis.
8. **Validar e revogar usam `window.prompt`:** é o mesmo padrão da tela de Equipe, mas pode virar um diálogo próprio depois.
9. **Não testado no navegador:** depende da KEK e da migração no banco de desenvolvimento.
10. **ESLint continua indisponível:** falta `vue-eslint-parser`, problema anterior.

## 8. Diff para revisão

- 6 arquivos rastreados modificados (+40/−1) e 26 arquivos novos (backend, frontend e testes).
- O commit base `8c53d95` contém os PRs 0 a 2.1.

```bash
git diff                                   # rotas, filesystems, bootstrap, .env.example, router, navegação
git status --short --untracked-files=all   # arquivos novos do PR 3
```
