# PR 4 — Assinatura digital XMLDSig do S-2220 (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp` (base `b13e235`, PR 3.1). Sem commit, push, merge ou deploy.
**Sem SOAP, sem transmissão, sem comunicação externa.** Somente certificados fictícios. Nenhum outro repositório foi alterado.

## 1. Arquitetura da assinatura

```
POST .../asos/{aso}/s2220/signature-check  (autenticado, tenant, throttle 20/min)
  └─ S2220SigningService::check()  → devolve SOMENTE metadados (nunca o XML) + auditoria
       └─ S2220SigningService::sign()  → SignedS2220Event (uso interno; base para o PR 5)
            1. AsoS2220ReadinessService   dados completos? (bloqueia ASO "declarado no portal")
            2. S2220XmlGenerator (PR 1)   XML do evento + XSD pré-assinatura
            3. TransmissionCredentialResolver  conta, empresa, autorização ativa, próprio/representação
               conferida, certificado ativo/válido, titular = transmissor
            4. DigitalCertificateVault::withPkcs12  material aberto SÓ em memória
               └─ confere: impressão digital do certificado aberto = a cadastrada
               └─ EventXmlSigner  (DOM C14N + OpenSSL)
            5. EventSignatureVerifier  verificação independente + XSD estrito
```

**Status para a interface** (`check()`):

| Status | Situação |
|---|---|
| `data_incomplete` | Dados do S-2220 incompletos |
| `blocked` | ASO declarado como já lançado no portal; nada é assinado |
| `xml_valid` | XML estruturalmente válido, mas sem credencial apta. Motivo vem em `details.reasons` |
| `signature_failed` | Falha na assinatura; código em `code` |
| `signature_verified_locally` | Assinatura verificada localmente |

Toda resposta traz `official_validation: "not_performed"`, `transmitted: false` e `trust: { icp_brasil_chain: "not_verified", government_acceptance: "not_verified" }`.

## 2. Bibliotecas e algoritmos

**Perfil oficial** (Manual de Orientação do Desenvolvedor v1.16, ago/2026, seção 6.7, com exemplo):

| Item | Valor |
|---|---|
| Formato | XMLDSig **Enveloped**; `<Signature xmlns="http://www.w3.org/2000/09/xmldsig#">` como último filho de `<eSocial>` |
| Referência | **`<Reference URI="">`** (documento inteiro, que contém o evento e o seu `Id`) |
| Transformações | `enveloped-signature` e depois **C14N 1.0** (`http://www.w3.org/TR/2001/REC-xml-c14n-20010315`) |
| Canonicalização do SignedInfo | C14N 1.0 |
| Assinatura | **RSA-SHA256** (`http://www.w3.org/2001/04/xmldsig-more#rsa-sha256`) |
| Digest | **SHA-256** (`http://www.w3.org/2001/04/xmlenc#sha256`) |
| KeyInfo | `X509Data/X509Certificate`, **somente o certificado do usuário final** (EndCertOnly) |

Constantes em `app/Services/Esocial/Signature/XmlDsigProfile.php`.

**Divergência com o enunciado:** o pedido falava em "referência ao elemento do evento". O Manual oficial exige `URI=""` (documento inteiro), não `URI="#ID…"`. Segui o Manual. O `Id` é preservado e conferido como verificação separada (`event_id_format` e `event_id_expected`). Um `URI="#ID…"` é **rejeitado** pelo verificador.

**Biblioteca: implementação nativa** do PHP 8.2 (`DOMNode::C14N` e `openssl_sign`/`openssl_verify` sobre o OpenSSL 3.0.11), **sem dependência nova**. Motivos:
1. O `robrichards/xmlseclibs` **não está instalado no S.A.E**. Instalar exigiria baixar um pacote, o que depende da sua autorização.
2. O perfil do eSocial é fixo e pequeno: uma referência, duas transformações e algoritmos fixos. Uma implementação direta (~100 linhas no assinador e ~150 no verificador) dá controle total, sem os modos genéricos da biblioteca (outras canonicalizações, IDs alternativos, KeyInfo variados) que poderiam aceitar estruturas fora do perfil.
3. O protótipo antigo usava a versão **3.1.0** e reformatava e reprocessava o XML antes de assinar. Isso não foi copiado.

**Validação cruzada:** assinei um S-2220 fictício com o `EventXmlSigner` e verifiquei com o `xmlseclibs` 3.1.0 do protótipo (leitura dos arquivos da biblioteca, fora do repositório e fora da suíte de testes):
- XML original: referência/digest **OK** e assinatura **OK**;
- XML adulterado: referência/digest **FALHA**.

A biblioteca não foi adicionada ao projeto.

## 3. Arquivos criados e alterados

**Backend — novos** (`app/Services/Esocial/Signature/`)
- `XmlDsigProfile.php`: perfil oficial.
- `EventXmlSigner.php`: assinatura enveloped; recusa XML já assinado ou malformado e chave que não corresponde ao certificado.
- `EventSignatureVerifier.php` e `SignatureVerificationResult.php`: verificação independente.
- `S2220SigningService.php`, `S2220SigningException.php`, `SignedS2220Event.php`: orquestração com credencial e cofre.
- `SignatureException.php`.

**Backend — alterados**
- `app/Services/Credentials/DigitalCertificateVault.php`: retornos `false` de `put()`/`delete()` (seção 4).
- `app/Http/Controllers/Api/AsoS2220DataController.php`: método `signatureCheck`.
- `routes/api.php`: rota `POST .../asos/{aso}/s2220/signature-check` (`throttle:20,1`).

**Backend — testes**
- **Novos:** `tests/Unit/Esocial/EventXmlSignatureTest.php` (11), `tests/Feature/Esocial/S2220SigningTest.php` (11).
- **Ampliado:** `tests/Feature/Credentials/CertificateFailureRecoveryTest.php` (+4).

**Frontend**
- **Novo:** `src/shared/composables/overlayStack.js`, a pilha de camadas.
- **Alterados:** `src/shared/components/overlay/{BaseDrawer.vue,ConfirmDialog.vue}` (passam a usar a pilha), `src/modules/managed-companies/components/AsoS2220Panel.vue` (seção de conferência), `services/asoOperations.service.js` (`signatureCheck()`), `package.json` (script `test:unit`).
- **Testes:** `app/tests/unit/overlayStack.test.mjs` (4), com `node --test` e sem dependências novas.

## 4. Integração com o cofre de certificados

**Uso do cofre**
- O material só é obtido por `DigitalCertificateVault::withPkcs12()`. Ela relê o registro, exige certificado `active` com material e confere a integridade (SHA-256 do conteúdo cifrado e GCM).
- Dentro do callback:
  - `openssl_pkcs12_read` em memória;
  - **confere que a impressão digital do certificado aberto é a do registro** (`certificate_mismatch` se o material tiver sido trocado);
  - assina.
- Nenhum PEM ou chave é gravado em disco.
- O XML assinado não é persistido, não aparece em logs e não é devolvido pela API.
- Erros do cofre viram `certificate_unreadable`, sem conteúdo sensível.

**Ajustes de armazenamento** (pedido no item 2)
- **`put()`:** falha agora é exceção, **ou** retorno `false`, **ou** conteúdo relido com hash diferente (gravação parcial). Em qualquer caso, o arquivo parcial é removido e **nenhum registro é criado** (`storage_failure`).
- **`delete()`:** `deleteFromDisk()` só considera concluído se a exclusão retornou `true` ou se o arquivo não existe mais (idempotente). Exceção ou `false` com o arquivo presente = **limpeza pendente**: o caminho fica mantido e `sae:certificates-purge` refaz depois.
- **Proteção do ativo:** a limpeza relê o registro e **recusa qualquer caminho que pertença a um certificado ativo**, inclusive em registros inconsistentes (testado).
- **Logs:** só uuid, nome do arquivo e classe do erro.

## 5. Verificações criptográficas realizadas

`EventSignatureVerifier::verify()` devolve uma lista de verificações; o resultado só é válido se **todas** passarem:

| Código | O que confere |
|---|---|
| `xml_well_formed` | XML bem formado |
| `event_structure` / `event_id_format` / `event_id_expected` | `<eSocial>` com um único evento com `Id` no formato oficial (36 posições) e **igual ao gerado** |
| `signature_placement` | Uma única `<Signature>`, último filho de `<eSocial>`, namespace na própria tag |
| `algorithms` | C14N 1.0, RSA-SHA256, SHA-256 (algoritmo mais fraco → falha) |
| `reference_uri` | Uma única referência, `URI=""` |
| `transforms` | Exatamente enveloped e C14N, nessa ordem |
| `certificate_embedded` | Só `X509Data/X509Certificate`, um certificado |
| `certificate_time_valid` | Certificado dentro da validade |
| `certificate_expected` | Impressão digital igual à do certificado **autorizado** no S.A.E (correspondência chave/certificado) |
| `digest` | Remove a assinatura, aplica C14N, calcula o SHA-256 e compara com o `DigestValue`: **qualquer alteração no evento falha** |
| `signature_value` | `openssl_verify` RSA-SHA256 do `SignedInfo` canonicalizado com a chave pública do certificado embutido |
| `xsd_strict` | `evtMonit.xsd` oficial com `ds:Signature` **obrigatória** (sem a tolerância do PR 1) |

**Assinatura válida ≠ certificado confiável ≠ aceito pelo governo.** Não são verificados:
- cadeia ICP-Brasil, LCR, uso de chave tipo A e certificado de usuário final (itens 3 a 8 da seção 6.8 do Manual);
- aceitação pelo eSocial.

A interface e a API dizem isso explicitamente (`trust`, `official_validation`).

## 6. Testes e resultados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite em memória) | **OK — 207 testes, 1.002 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 207 testes, 1.002 asserções** |
| `npm run test:unit` (frontend, `node --test`) | **OK — 4 testes** |
| `npx vite build` (saída na pasta temporária) | OK |
| Validação cruzada com o `xmlseclibs` 3.1.0 (script na pasta temporária) | Digest e assinatura aceitos; adulteração detectada |

| Cenário pedido | Teste(s) |
|---|---|
| Assinatura válida | `test_signed_event_passes_every_local_check_including_strict_xsd`, `test_own_certificate_signs_and_verifies_locally_without_exposing_xml` |
| Digest e assinatura corretos | idem; `test_signature_follows_esocial_profile_and_preserves_event_unchanged` (evento idêntico ao original, assinatura apenas acrescentada) |
| XML adulterado | `test_any_change_to_event_content_after_signing_invalidates_digest` (valor, CPF, espaço em texto), `test_reformatting_after_signing_invalidates`, `test_tampered_signature_or_digest_value_is_rejected` |
| Referência / ID incorreto | `test_reference_to_other_uri_or_wrong_event_id_is_rejected` |
| Certificado incompatível | `test_swapped_certificate_is_rejected`, `test_key_that_does_not_match_certificate_is_refused`, `test_incompatible_certificate_holder_cannot_sign`, `test_stored_material_that_differs_from_registered_certificate_is_refused` |
| Revogado ou expirado | `test_revoked_or_expired_certificate_cannot_sign` |
| Sem autorização | `test_without_authorization_xml_is_valid_but_nothing_is_signed` |
| Representação sem conferência | `test_representation_needs_manager_check_and_is_never_presented_as_official` |
| Entre tenants | `test_certificates_of_another_tenant_are_never_used` (rota de outra conta → 404; autorização inconsistente com certificado de outra conta → não usado) |
| Falha de leitura do certificado | `test_certificate_read_failure_is_reported_without_secrets` |
| XSD estrito | `test_unsigned_event_fails_strict_xsd` e a verificação `xsd_strict` em todos os casos válidos |
| `put()` / `delete()` retornando `false` | `test_put_returning_false_or_partial_write_creates_no_active_certificate`, `test_delete_returning_false_keeps_purge_pending_and_recovery_is_idempotent`, `test_replace_with_delete_returning_false_keeps_new_certificate_usable`, `test_purge_never_deletes_a_path_owned_by_an_active_certificate` |
| Esc e foco nos diálogos | `overlayStack.test.mjs`: Esc só na camada do topo; rolagem segue bloqueada quando o diálogo fecha e o drawer fica; foco volta ao botão dentro do drawer e depois à página; remoção fora de ordem e repetida é segura |
| Outros | dados incompletos e ASO bloqueado não são assinados (a situação do ASO não muda); endpoint exige login; auditoria e resposta sem XML, CPF, nome do médico, certificado ou senha |

**Limitação dos testes de interface:** os testes de Esc e foco cobrem a lógica da pilha (`overlayStack.js`) com um `document` simulado. Não há teste de componente Vue montado: faltam `@vue/test-utils` e `jsdom`, e instalá-los exige download. O navegador também não foi usado nesta tarefa.

## 7. Limitações de segurança

1. **Confiança no certificado:** a cadeia ICP-Brasil e a LCR não são validadas, nem o tipo (A/S) ou a política. Um certificado autoassinado assina e verifica localmente. A interface avisa "Não é validação oficial".
2. **Memória do PHP:** a chave e a senha ficam em memória durante a requisição; o PHP não permite zerar strings com garantia.
3. **Conferência por membros:** qualquer usuário da conta pode acionar a conferência, que usa a chave privada em memória sem expor nada. Ela tem limite de 20 por minuto e é auditada (`s2220.signature_checked`). Se for preciso, restringir a gestores.
4. **Id do evento:** a cada conferência é gerado um novo `Id` com sequencial aleatório. A unicidade e idempotência definitivas ficam para a transmissão (PR 5).
5. **XML assinado não é guardado** (decisão desta etapa). A persistência segura, provavelmente cifrada, precisa ser definida no PR 5.
6. **A3 (token) não é suportado:** só A1 em cofre.

## 8. Diff para revisão

- 9 arquivos rastreados modificados (+223/−44) e 12 novos.
- Arquivos de terceiros: nenhum `.zip` não rastreado na raiz no fim desta tarefa.

```bash
git diff                                   # cofre, controller, rotas, drawer/diálogo, painel, package.json, testes de falha
git status --short --untracked-files=all   # assinatura, verificador, serviço, testes, overlayStack
```

## 9. Checklist para validação local

Pré-requisitos (manual): KEK de desenvolvimento, migrations já aplicadas, certificado A1 **de teste** cadastrado e autorizado para uma empresa, ASO com dados S-2220 completos.

- [ ] ASOs › colaborador › "Completar S-2220": a seção **"Assinatura digital (conferência local)"** aparece. Com dados incompletos, o botão fica desativado e aparece "Dados incompletos".
- [ ] Com dados completos e sem autorização: "Conferir assinatura" → "XML estruturalmente válido · sem credencial apta…", com o motivo.
- [ ] Com autorização de uso próprio: "Assinatura verificada localmente", evento, CN do certificado e "titularidade conferida localmente", sempre com o aviso "Não é validação oficial".
- [ ] Representação apenas declarada → não assina. Depois de "Registrar conferência" → assina e mostra "procuração conferida por gestor".
- [ ] Revogar o certificado (Certificados) → nova conferência informa a revogação.
- [ ] Na aba Rede: a resposta de `signature-check` **não contém XML**, CPF nem certificado em Base64; nenhuma chamada a domínios do eSocial.
- [ ] Nenhum botão "Transmitir" e nenhum download de XML.
- [ ] Certificados › Revogar com o diálogo aberto sobre um drawer: **Esc fecha só o diálogo**, o foco volta ao botão de origem e a página segue sem rolar até o drawer fechar.
- [ ] `cd app && npm run test:unit` → 4 testes aprovados.

## 10. Dependências para o PR 5 (transmissão em produção restrita)

1. **Autorização expressa** para comunicação externa com a produção restrita.
2. **Certificado A1 de teste válido na ICP-Brasil** para o transmissor e cadastro do empregador de teste na produção restrita (**S-1000**, e **S-2200/S-2300** do vínculo).
3. **Envelope de lote:** XSD `EnvioLoteEventos` e WSDLs vigentes, a obter dos pacotes oficiais (o lote ainda não foi baixado), e definição de `ideTransmissor`.
4. **mTLS sem arquivo temporário:** usar `CURLOPT_SSLCERT_BLOB`/`CURLOPT_SSLKEY_BLOB` (PHP ≥ 8.1) com o material do `withPkcs12()`. A extensão `ext-soap` continua ausente; preferir o envelope SOAP montado manualmente e enviado por HTTP.
5. **Persistência do evento assinado:** cifrada, com `Id` único e idempotência (não reenviar o mesmo ASO), e a máquina de estados da transmissão (enviado → em processamento → aceito/rejeitado), **separada** da situação declarada.
6. **Consulta de lote e leitura do retorno oficial** (recibo e ocorrências). "Aceito" só com o retorno do eSocial.
7. **Validação de cadeia ICP-Brasil** (opcional, mas recomendável antes da produção).
8. **CORS** (pendência do PR 3.1) e decisão sobre a permissão da conferência (item 7.3).
