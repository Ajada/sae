# PR 5 — Infraestrutura de transmissão S-2220 (S.A.E — Serviço de Acompanhamento eSocial)

Branch: `feat/mvp`. Sem commit, push, merge ou deploy.

**Nenhuma requisição foi feita a endpoint do eSocial.**
- Transmissão **desligada por padrão**.
- Produção restrita bloqueada por configuração.
- Produção bloqueada **no código**.
- Testes só com transporte simulado e certificados fictícios.
- O certificado real do responsável **não foi usado** (seção 6.3).

## 1. Arquitetura de transporte

```
UI (ASOs › Completar S-2220)  ──►  EsocialEventController  (preparar | simular | consultar) — SEM rota de envio real
                                        │
        S2220EventPreparer ─────────────┤ prepara 1x por ASO (dedupe_key única): assina (PR 4) e guarda CIFRADO
        S2220TransmissionService ───────┘ reivindica sob trava ► confere integridade/credencial ► lote ► SOAP ► classifica
              │                     │
       TransmissionGate      EsocialTransport (interface)
       (bloqueios)              ├─ SimulatedTransport  (nada sai da máquina; respostas no XSD oficial de retorno)
                                └─ CurlSoapTransport   (HTTPS+mTLS real; bloqueado; certificado em memória)
       LoteBuilder (XSD EnvioLoteEventos v1_1_1)   SoapEnvelope (SOAP 1.1; retorno validado no XSD)
       SignedEventStorage (XML cifrado)            TransmitEsocialEventJob (fila; único por evento; tries=1)
```

**Separações**
- O cliente HTTP/SOAP (`EsocialTransport`) não conhece a persistência.
- A persistência e as decisões de estado ficam no `S2220TransmissionService`.
- As regras de bloqueio ficam no `TransmissionGate`.

**`TransmissionGate`**, nesta ordem:
1. **Produção (tpAmb 1):** bloqueada no código, sem chave de configuração.
2. **`esocial.transmission.enabled=false`** (padrão): nenhuma tentativa pelo fluxo real.
3. **Transporte externo** exige `restricted_enabled=true` (padrão `false`).
4. **Transporte simulado** só roda com `enabled=true`, usado nos testes.

O `CurlSoapTransport` reconfere o gate e só aceita os endpoints oficiais configurados, **antes** de qualquer conexão.

**mTLS com certificado em memória — capacidade verificada no ambiente**
- **Ambiente:** PHP 8.2.12, **libcurl 8.4.0 com OpenSSL 3.0.11**. `CURLOPT_SSLCERT_BLOB`, `CURLOPT_SSLCERTTYPE=P12` e `CURLOPT_KEYPASSWD` estão disponíveis.
- **Origem do certificado:** o PKCS#12 sai de `DigitalCertificateVault::withPkcs12()` direto para o libcurl. **Nenhum PEM ou chave em arquivo.**
- **Prova local** (pasta temporária; servidor `openssl s_server` em `127.0.0.1`, CA/servidor/cliente fictícios, certificado de cliente exigido):

| Cenário | Resultado | Classificação do `CurlSoapTransport` |
|---|---|---|
| Certificado P12 em memória (blob) | **HTTP 200**, servidor recebeu o certificado do cliente | — |
| Sem certificado do cliente | erro 35 | não enviado |
| Senha errada | erro 58 | não enviado |
| Servidor não confiável | erro 60 | não enviado |

- **Opções sempre ligadas:** `VERIFYPEER=true`, `VERIFYHOST=2`, TLS ≥ 1.2, só HTTPS, sem redirecionamento, cadeia ICP-Brasil em `ESOCIAL_CA_BUNDLE` (sem ela: bloqueio `ca_bundle_missing`).
- **Não existe opção para desligar a verificação TLS.** O protótipo antigo tinha `ESOCIAL_SSL_INSECURE`; isso não foi trazido.

## 2. Migrations e modelos

| Migration | Conteúdo |
|---|---|
| `2026_12_04_200001_create_esocial_events_table` | Evento (conta, empregador, ASO, tipo, **`event_id` único**, **`dedupe_key` única**, ambiente, identificação de empregador e transmissor retratada, certificado e autorização usados, **XML assinado cifrado**: caminho, chave embrulhada, `key_id`, SHA-256 do cifrado e **SHA-256 do XML**, tamanho), situação, contagem de tentativas, último protocolo e código, recibo (futuro), datas, `rectifies_event_id` (retificação futura) |
| `2026_12_04_200002_create_esocial_transmission_attempts_table` | Tentativas: número (único por evento), `simulated`, `dry_run`, transporte, ambiente, host, resultado, HTTP, `cdResposta`, descrição, protocolo, ocorrências (JSON), código de erro, **SHA-256 do lote**, duração, datas. **Sem XML, certificado ou chave** |

**Modelos:** `EsocialEvent` (constantes de situação; `toPublicArray()` sem XML) e `EsocialTransmissionAttempt`.

**Separação da declaração manual:** `asos.esocial_submitted` continua sendo **só a declaração do operador**. Nada no PR 5 o altera (testado).

**Situações do evento**

| Situação | Significado |
|---|---|
| `prepared` | Assinado e guardado; nunca enviado |
| `sending` | Envio em andamento |
| `send_failed` | Não recebido; pode tentar de novo com o mesmo XML |
| `received` | Lote recebido (201/202/203) com protocolo; **não é aceitação** |
| `processing` | Em processamento (PR futuro) |
| `accepted` | Aceito com recibo oficial (PR futuro); nunca sobrescrito |
| `rejected` | Rejeitado oficialmente |
| `unknown` | Pode ter sido recebido; sem reenvio automático |

**Disco:** `esocial_events` (`storage/app/esocial-events`, privado, não servido pela web, ignorado pelo git). Configuração em `config/esocial.php` (`transmission`, `communication`) e `.env.example` (`ESOCIAL_TRANSMISSION_ENABLED=false`, `ESOCIAL_TRANSMISSION_DRIVER=simulated`, `ESOCIAL_RESTRICTED_ENABLED=false`, `ESOCIAL_CA_BUNDLE`, `ESOCIAL_EVENTS_STORAGE_ROOT`).

## 3. Serviços implementados

| Serviço | Responsabilidade |
|---|---|
| `S2220EventPreparer` | Assina (via `S2220SigningService` do PR 4: dados, credencial autorizada, verificação estrita) e guarda cifrado. **Idempotente:** devolve o evento vivo existente. Corrida entre duas preparações é resolvida pelo índice único |
| `SignedEventStorage` | Envelope DEK/KEK (mesma KEK dos certificados), confere a escrita (`put` + releitura com hash), leitura com 3 checagens (hash do cifrado, GCM, hash do XML) |
| `LoteBuilder` | Lote v1_1_1, grupo 2 (não periódicos), 1 a 50 eventos, `ideTransmissor` = CNPJ/CPF do certificado; insere o evento **byte a byte**; valida no XSD oficial |
| `SoapEnvelope` | Envelope SOAP 1.1 e leitura do retorno (SOAP Fault, estrutura, **XSD RetornoEnvioLoteEventos**) |
| `S2220TransmissionService` | `transmit()` (fluxo real, bloqueado), `simulate()` (dry-run), `recoverStuck()` |
| `TransmissionGate`, `SimulatedTransport`, `CurlSoapTransport` | Seção 1 |
| `TransmitEsocialEventJob` | Fila, `ShouldBeUnique` por evento, `tries=1`. **Não é despachado por nenhuma tela** |
| `sae:esocial-recover-stuck` | `sending` interrompido → `unknown` (tentativa `interrupted`) |
| `sae:s2220-signature-check {aso} --confirm` | Conferência local controlada com o certificado cadastrado (seção 6.3) |

**Endpoints (autenticados, por conta):**
- `GET .../asos/{aso}/s2220/events`
- `POST .../s2220/events/prepare` (throttle 20/min)
- `POST .../s2220/events/{event}/simulate` (throttle 30/min)

**Não existe endpoint de transmissão real.**

## 4. Contratos SOAP e documentação consultada

Consultados na **página de documentação** do gov.br (não em endpoint de serviço), em 04/12/2026:
- **Manual de Orientação do Desenvolvedor v1.16** (ago/2026):
  - 6.4 Comunicação: SOAP 1.1 document/literal, HTTPS com autenticação mútua. Há uma inconsistência no próprio manual: o exemplo usa o namespace do SOAP 1.2; **o WSDL oficial define SOAP 1.1**.
  - 6.5 Cifras: TLS 1.2 com AES-GCM.
  - 6.6 Certificado: ICP-Brasil série A, e-CNPJ/e-CPF.
  - 7.4 Validação do certificado.
  - 7.5.7 a 7.5.11 Envio de lote.
  - 7.6.7 Consulta.
- **Pacote de Comunicação eSocial v1.6** (zip SHA-256 `8f1ed774…5996`): XSDs e WSDLs copiados sem alteração para `backend/resources/esocial/{xsd/comunicacao,wsdl}/v1.6/`, com hashes conferidos em teste.

| Item | Valor oficial |
|---|---|
| WSDL de envio | `WsEnviarLoteEventos-v1_1_0.wsdl`, binding SOAP 1.1, política `HttpsToken RequireClientCertificate="true"` |
| Operação / SOAPAction | `EnviarLoteEventos` / `http://www.esocial.gov.br/servicos/empregador/lote/eventos/envio/v1_1_0/ServicoEnviarLoteEventos/EnviarLoteEventos` |
| Corpo | `tns:EnviarLoteEventos/tns:loteEventos/{lote}`, `tns=…/servicos/empregador/lote/eventos/envio/v1_1_0` |
| Lote | `EnvioLoteEventos-v1_1_1.xsd`, ns `http://www.esocial.gov.br/schema/lote/eventos/envio/v1_1_1`, `grupo` (1 tabelas, 2 não periódicos, 3 periódicos), `ideEmpregador`, `ideTransmissor`, `eventos/evento@Id` (1..50) |
| Retorno | `RetornoEnvioLoteEventos-v1_1_0.xsd`: `status/cdResposta` (201, 202, 203 recebido; 301 erro do servidor; 401–407 lote incorreto/rejeitado), `ocorrencias`, `dadosRecepcaoLote/protocoloEnvio` (formato `A.B.NNNN…`) |
| Regras de lote | máx. 50 eventos; SOAP ≤ 750 KB (608/612); nrInsc com 8, 11 ou 14 posições (658); **transmissor = CNPJ/CPF do certificado TLS (607)**; Id fora da regra (609) |
| Produção restrita | `https://webservices.producaorestrita.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc` |
| Produção | `https://webservices.envio.esocial.gov.br/servicos/empregador/enviarloteeventos/WsEnviarLoteEventos.svc` |
| Consulta (PR futuro) | `…producaorestrita…/consultarloteeventos/WsConsultarLoteEventos.svc`. Exige **o mesmo certificado do envio** |

**Conferência com o protótipo antigo:**
- O namespace do lote (v1_1_1) e a SOAPAction coincidem com o oficial.
- A consulta do protótipo usava o namespace `…retornoProcessamento/v1_0_0` no corpo, enquanto o WSDL oficial é `v1_1_0`. Isso **não foi copiado** e será revisto no PR de consulta.
- O manual informa que o webservice "não exige vínculo formal (procuração) entre transmissor e empregador" na chamada. A procuração continua sendo uma exigência de negócio do S.A.E (PR 3).

## 5. Integração Vue

No painel único do ASO (`AsoS2220Panel.vue`, drawer operacional preservado), a nova seção **"Evento S-2220 e envio"** traz:
- aviso fixo: **"Transmissão real ao eSocial desabilitada nesta versão. 'Simular envio' não envia nada e não altera a situação do evento."**;
- **Preparar evento**: habilitado só com prontidão "pronto", sem alterações pendentes e sem evento vivo (ou após rejeição). Pendências (dados ou credencial) aparecem com os motivos;
- **situação** em texto claro, por exemplo "Preparado (assinado e guardado) — não enviado" ou "Recebido — aguardando processamento", **identificador do evento**, destino previsto (produção restrita, tpAmb 2), certificado, hash do XML, protocolo e "Validação oficial: não realizada";
- **Simular envio (local)** com escolha de cenário, mais o **histórico de tentativas** com selo tracejado **"Simulação"** × "Real", resultado e código.

Continuam no painel:
- a prontidão do S-2220;
- a conferência local da assinatura (PR 4).

Não há botão de transmissão real nem download de XML.

**Interações que dependem de validação manual no navegador** (sem testes de componente Vue; a pilha de overlays segue coberta por `npm run test:unit`):
- preparar e simular pelo painel;
- estados desativados dos botões;
- leitura em light e dark;
- comportamento no celular (rolagem da tabela de tentativas);
- foco após as ações.

## 6. Testes e resultados

### 6.1 Automatizados

| Execução | Resultado |
|---|---|
| `php vendor/bin/phpunit` (SQLite em memória) | **OK — 232 testes, 1.209 asserções** |
| `DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit` (MariaDB 10.4 isolado) | **OK — 232 testes, 1.209 asserções** |
| `migrate:rollback --step=2` + `migrate` (só `sae_testing`) | OK |
| `npm run test:unit` | OK — 4 testes (pilha de overlays) |
| `npx vite build` (saída na pasta temporária) | OK |

**Testes novos (25):**
- `OfficialCommunicationContractsTest` (3);
- `S2220EventPreparationTest` (7);
- `S2220TransmissionTest` (15).

| Cenário pedido | Cobertura |
|---|---|
| Geração e persistência segura | XML cifrado em disco (nem CPF nem XML legível), hash conferido, assinatura reverificada na leitura, nada sensível na API ou auditoria |
| XML assinado preservado | O lote contém os bytes exatos; a assinatura verifica **dentro do lote**; retry usa o mesmo `lote_sha256` e o mesmo Id |
| Unicidade e idempotência | Preparar duas vezes = mesmo evento e mesmo Id, 1 arquivo; `event_id` único; após rejeição, novo evento com novo Id |
| Multi-tenant | Consultar, preparar e simular com outra conta → 404, inclusive evento de A pela rota de um ASO de B |
| Certificado incompatível ou revogado | Revogado antes de preparar (422) e depois de preparar (`credential_changed`, nada enviado); transmissor ≠ certificado TLS → 401/607 (regra simulada) |
| Autorização ausente | 422 `no_authorization` |
| Falhas de rede simuladas | `connection_failed` → `send_failed`, com nova tentativa permitida |
| Timeout desconhecido | `timeout_unknown` → `unknown`; reenvio recusado (`requires_reconciliation`) |
| Respostas SOAP simuladas | 201 (recebido ≠ aceito), 301 (nova tentativa), 402 (rejeitado com ocorrência 613), resposta inválida (`unknown`) |
| Concorrência | `sending` recusa um segundo envio (`already_sending`); número de tentativa único no banco; recuperação de envio interrompido → `unknown` |
| Bloqueio de ambientes externos | Padrão bloqueado sem chamar o transporte; transporte externo espião **nunca chamado** (produção restrita desligada e produção bloqueada no código); `CurlSoapTransport` recusa antes da rede (gate e endpoint não oficial); opções TLS conferidas |
| Integridade antes da transmissão | XML adulterado em disco → `integrity_failed`, nada enviado |
| Fila | Job único por evento, `tries=1`, respeita o gate |
| Simulação pela API | Nunca altera a situação, marcada como `simulated`/`dry_run`, não conta como tentativa real; cenário inválido → 422 |
| MariaDB isolado | Suíte inteira aprovada |

### 6.2 Validação local de capacidade (fora da suíte)
Prova de mTLS em memória contra servidor local fictício (seção 1). **Nenhum endpoint externo foi acessado.**

### 6.3 Certificado real do responsável: **não utilizado**
- O briefing condiciona o uso a uma "autorização explícita para a operação". Eu não a tinha para uma execução específica, então **não acessei** o certificado real nem o banco de desenvolvimento.
- **Criado para essa finalidade:** `php artisan sae:s2220-signature-check {uuid-do-aso} --confirm`. Ele:
  - usa somente o cofre (em memória);
  - não grava XML, não prepara evento e não transmite;
  - não altera o certificado nem a autorização;
  - imprime só a situação e as verificações (sem XML, CPF, chave ou senha).
- Sem `--confirm`, recusa antes de acessar o banco (testado com dados fictícios).
- O resultado dessa execução deve ser registrado à parte quando o responsável a fizer.

## 7. Estratégia de idempotência e recuperação

1. **Um evento vivo por ASO:** `dedupe_key = "S-2220:aso:{id}"` com índice único. A preparação devolve o existente. Uma preparação concorrente perde no índice e descarta o próprio arquivo.
2. **Mesmo documento em todas as tentativas:** o XML assinado é guardado uma vez. Cada tentativa relê, confere os hashes e reverifica a assinatura e o XSD estrito antes de enviar. O `lote_sha256` é registrado.
3. **Reivindicação sob trava:**
   - transação com `lockForUpdate` no evento;
   - só `prepared` ou `send_failed` podem enviar;
   - a situação vira `sending` **antes** da rede;
   - a tentativa recebe número sequencial (único no banco).
4. **Classificação conservadora:**
   - falha antes da rede ou 301 → `send_failed` (nova tentativa explícita);
   - timeout depois do envio, resposta ilegível ou processo interrompido → `unknown`, **sem reenvio automático** (exige conciliação por consulta: próximo PR);
   - 201/202/203 → `received`, nunca "aceito";
   - 4xx → `rejected` (libera nova preparação).
5. **Aceito nunca é sobrescrito:** a chave fica presa. Retificação futura usa outra chave e referencia o original (`rectifies_event_id`, `indicator_retification`).
6. **Recuperação:**
   - `sae:esocial-recover-stuck` → `unknown`;
   - job com `tries=1` e `ShouldBeUnique`;
   - **sem retry automático de rede**.
7. **Logs e auditoria:** só uuid, número da tentativa, resultado e códigos. Nunca XML, CPF, certificado ou senha (testado).

## 8. Checklist de validação local

Pré-requisitos: migrations aplicadas no banco de desenvolvimento (manual, com backup), KEK configurada, `.env` com as variáveis do PR 5 **em `false`/`simulated`**, certificado de teste autorizado e ASO completo.

- [ ] ASOs › colaborador › "Completar S-2220": seção **"Evento S-2220 e envio"** com o aviso de transmissão desabilitada.
- [ ] "Preparar evento": aparece "Preparado (assinado e guardado) — não enviado", com identificador de 36 posições, hash, certificado e destino "Produção restrita (tpAmb 2)".
- [ ] Clicar de novo em preparar (ou recarregar): o mesmo evento e o mesmo identificador.
- [ ] Sem autorização ou com certificado revogado: pendência com o motivo; nenhum evento criado.
- [ ] "Simular envio" com cada cenário: as tentativas aparecem com o selo **"Simulação"**; a situação do evento **continua "Preparado"**.
- [ ] Na aba Rede: nenhuma resposta contém XML, CPF ou certificado; nenhuma chamada a domínios `esocial.gov.br`.
- [ ] Não existe botão "Transmitir".
- [ ] `storage/app/esocial-events/...`: o arquivo `.xml.enc` não é legível (cifrado).
- [ ] (Opcional, pelo responsável) `php artisan sae:s2220-signature-check {aso} --confirm` com o certificado real cadastrado → `signature_verified_locally`.
- [ ] Temas light e dark e celular na nova seção.

## 9. Diff para revisão

O **PR 4 continua sem commit**. Os zips `backend-PR4.zip` e `front-PR4.zip` na raiz são seus e não foram tocados.

**Exclusivos do PR 5**
- **Backend — novos:**
  - `app/Services/Esocial/Transmission/*` (15 arquivos);
  - `app/Models/{EsocialEvent,EsocialTransmissionAttempt}.php`;
  - `app/Http/Controllers/Api/EsocialEventController.php`;
  - `app/Jobs/TransmitEsocialEventJob.php`;
  - `app/Console/Commands/{RecoverStuckEsocialEventsCommand,S2220SignatureCheckCommand}.php`;
  - 2 migrations;
  - `resources/esocial/xsd/comunicacao/*`, `resources/esocial/wsdl/*`;
  - testes `tests/Concerns/PreparesS2220Events.php`, `tests/Feature/Esocial/Transmission/*`, `tests/Unit/Esocial/Transmission/*`.
- **Backend — alterados:** `config/esocial.php`, `config/filesystems.php`, `routes/api.php`, `.env.example`.
- **Frontend — alterados:** `AsoS2220Panel.vue` (seção de acompanhamento), `services/asoOperations.service.js`.

```bash
git status --short --untracked-files=all
git diff -- backend/config backend/routes backend/.env.example app/src/modules/managed-companies
```

## 10. Bloqueios antes do primeiro envio real

1. **Autorização explícita** do responsável para comunicação com a produção restrita. Liberar exige `ESOCIAL_TRANSMISSION_ENABLED=true`, `ESOCIAL_TRANSMISSION_DRIVER=curl` e `ESOCIAL_RESTRICTED_ENABLED=true`. **Produção continua bloqueada no código.**
2. **Cadeia ICP-Brasil (PEM)** para validar o servidor do eSocial (`ESOCIAL_CA_BUNDLE`), obtida de fonte oficial (ITI). **Não incluída.**
3. **Certificado A1 ICP-Brasil** do transmissor, cadastrado e autorizado. O e-CNPJ do transmissor precisa coincidir com `ideTransmissor` (regra 607).
4. **Empregador e vínculo na produção restrita** (S-1000 e S-2200 ou S-2300 aceitos), senão o S-2220 será rejeitado no processamento.
5. **Consulta do resultado do lote** (`WsConsultarLoteEventos-v1_1_0`, `RetornoProcessamentoLote-v1_3_0`) e conciliação do `unknown` (consulta por identificadores). **Sem isso, não há recibo nem aceitação.**
6. **Interface de envio controlado:** ação explícita, restrita a quem tiver a futura permissão "transmitir", com confirmação. Hoje não existe nenhuma.
7. **Permissões:** separar consultar, preparar/conferir e transmitir. Hoje preparar e conferir são liberados a usuários da conta, e transmitir não é liberado a ninguém.
8. **Teste manual no navegador** do painel (seção 5) e conferência local com o certificado real (seção 6.3).
9. **Pendências anteriores:** CORS restrito à `FRONTEND_URL` e ESLint (`vue-eslint-parser`).
