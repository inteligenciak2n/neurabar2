# NotaFlows — Code review final do épico (modo roadmap)

> Revisão de 2026-12-29 pela `venus-revisa-plano` (modo roadmap) do épico `epico/notaflows` contra o [roadmap](notaflows-roadmap.md).
> Par de SHAs revisado: baseline `main` **4cbe062e85ec70b5b7c0b7c35de6b0ce77023521** (ancestral verificado) · épico **6e52793019c39d498a9bbc300b80b5da009db8f7** (HEAD, árvore limpa).

## 1. Resumo

- **Diff**: `git diff --name-status main..HEAD` → **351 arquivos**, `+68173/−16`, **49 commits**. Todos os arquivos dentro das áreas esperadas (`app/`, `tests/`, `docs/`, `resources/`, `config/`, `routes/`, `database/`, `bootstrap/`, `.env.example`, `phpunit.xml`); **zero** arquivo temporário, backup ou alheio; **zero** segredo/crédito no diff (grep por chaves privadas/API keys sem ocorrências).
- **Suíte completa no SHA do épico** (`vendor/bin/sail artisan test --compact`): **4 skipped, 1901 passed (15371 assertions)**, 172.63s, exit 0 — confere com o registrado no fechamento da fase-7 (1901/4).
- **Contratos pinados**: `sha256sum -c SHA256SUMS` → `v1.yaml: OK`, `v1-revendedor.yaml: OK`; `config/notaflows.php` `contract_version = 2.0.0`.
- **Veredito**: **aprovado**. As 8 fases do MLP (`1,2,3,4,5,6,7,9`) estão `Implementada` com code review de fase aprovado e evidência executada; os critérios macro (§1–§10) e transversais rastreiam até código + teste/comando + resultado observado; nenhum achado de código aberto. Pendências restantes são **externas com dono** (não reabrem implementação).

## 2. Rastreabilidade — critérios macro (§5) até código e evidência

| Critério macro | Fase | Código/config | Evidência executada | Estado |
|---|---|---|---|---|
| 1. 1 org por venue (`Idempotency-Key` por venue, `usuario_inicial` titular) | 2 | `ProvisionarOrganizacaoNotaFlowsAction`, `NotaFlowsOrganizacoesApi`, `NotaFlowsOrganizacao` (conexão `saas`) | `ProvisionarOrganizacaoNotaFlowsActionTest` 24 passed; smoke real exit 0 (org `1226b410…` 201, replay no-op) | ✅ |
| 2. Credencial delegada criptografada + rotação (secret 1×) | 2 | `NotaFlowsOrganizacao` (`encrypted`+`$hidden`), `RotacionarCredencialNotaFlowsAction`, `NotaFlowsCredencialResolver` | `RotacionarCredencialNotaFlowsActionTest` 9 passed; smoke rotação exit 0; experimentos de remoção (cast/`$hidden`/`invalidar()`) → falham | ✅ |
| 3. Emissão NFC-e idempotente (`{venue}:{pedido}:{tentativa}`, 202→`pendente`) | 5 | `EmitirNfceAction` (claim atômico + `payload_hash`), `EmitirNfceJob`, `/v1/nfce` em `EXIGEM_CHAVE_IDEMPOTENCIA` | `EmitirNfceActionTest`/`EmitirNfceJobTest` 31 passed; **G2 smoke real** exit 0 `estado: pendente`, `replay: true` | ✅ |
| 4. Gatilho por canal (salão/delivery, automático/manual) | 5 | colunas `nfce_gatilho_salao/delivery`, `AgendarEmissaoAutomaticaNfceAction`, hook em `CloseAttendanceAction` (só `$requirePayment`, `try/catch`, nunca lança) | grupo T5.6 21 passed; `schedule:list` → `*/5 * * * *` | ✅ |
| 5. Sincronização de status (webhook HMAC + polling, XML/PDF) | 6 | `NotaFlowsWebhookController`, `AssinaturaWebhook` (`hash_equals`/`hash_hmac`, ±300s, fail-closed), `ReceberWebhookNotaFlowsAction` (HMAC antes do parse + dedup `unique`), `SincronizarNotasDoVenueJob` | `NotaFlowsWebhookControllerTest` 16; `NotaFlowsWebhookPontaAPontaTest`; subconjunto NotaFlows 777 passed; `NotaDocumentoControllerTest` 14 | ✅ |
| 6. Cancelamento de NFC-e (`em_contingencia` não cancelável) | 7 | `SolicitarCancelamentoNfceAction`, `NotaFlowsCancelamentoApi`, `FiscalNoteCancelamentoEstado` (coluna própria) | `SolicitarCancelamentoNfceActionTest` 19 passed; **smoke real** 200→`solicitado` (P1 confirmada; desfecho pendente do provedor) | ✅ |
| 7. Configuração fiscal ponta a ponta (PFX/senha nunca persistidos/logados) | 3 | `CadastrarEmitenteNotaFlowsAction`, `EnviarCertificadoNotaFlowsAction`, `DefinirCscNotaFlowsAction`, `$dontFlash` (`senha`/`csc_codigo`/`arquivo`) | `NotaFlowsConfiguracaoFiscalApiTest` 59 passed; `VenueFiscalSettings` 16; **smoke fiscal real** exit 0 `pronto: sim` (certificado/CSC reais) | ✅ |
| 8. Catálogo fiscal (NCM/CFOP/tributação/snapshot) | 4 | `CatalogoFiscalRegras`, `TributacaoItemMontador`, `MontarSnapshotFiscalItemAction`, `OrderItem::gravarSnapshotFiscal` | 94 testes novos verdes; `CatalogoFiscalPontaAPontaTest` 8 passed | ✅ |
| 9. Fail-closed (inadimplência/teto/suspensão; 401/5xx retry; nunca duplicar) | 1/2/5/6 | `resolveNotaFlowsDriver` (fake recusado fora de local/testing; real exige config), `NotaFlowsValidadorRequisicao` (retry só POST com chave), mapper fail-closed (`troco_sem_pagamento_dinheiro`, etc.) | `NotaFlowsBindingTest` 5; `NotaFlowsClientTest` 27; `MontarEmissaoNfceActionTest` 17 | ✅ |
| 10. Homologação primeiro; produção = gate externo | — | `config/notaflows.php`; comandos smoke recusam produção | `NotaFlowsSmoke*CommandTest` (3+6+5+5) | ✅ |
| 11. Transferência de org existente (RD17/18/19/20) | 9 | `IniciarTransferenciaNotaFlowsAction`, `AcompanharTransferenciaNotaFlowsAction`, `RetomarProvisionamentoPosTransferenciaNotaFlowsAction`, gatilho no 409 duplicado | `FluxoTransferenciaPontaAPontaTest`, `GatilhoTransferenciaProvisionamentoTest` (409 passed no subconjunto); **D-4 pendência externa com dono** | ✅ (com D-4) |

## 3. Critérios transversais

| Critério | Código/config | Evidência |
|---|---|---|
| Segredos criptografados em repouso | `encrypted` + `$hidden` em `NotaFlowsOrganizacao`/`NotaFlowsTransferencia`; `$dontFlash`; fora de `$fillable` | 4 testes de vazamento verdes; allow-list por grep; experimentos de remoção (fase-2) falham |
| Idempotência ponta a ponta | `EXIGEM_CHAVE_IDEMPOTENCIA` (13 rotas, `assertCount(13)`), dedup `dedup_hash` `unique`, replay tolerado | `NotaFlowsContratoPinadoTest`, dedup tests, G2 replay |
| Multi-tenant saas×operacional | `NotaFlowsOrganizacao`/`NotaFlowsTransferencia`/`NotaFlowsWebhookEvento` em `saas`; `FiscalNote`/`VenueFiscalSettings` operacionais (`HasOperationalConnection`, `BelongsToVenue`) | migrations nos dois pools; **todas** as transações usam `DB::connection(...)` explícita (grep: nenhuma `DB::transaction()` sem conexão) |
| Contract + Real + Fake | `NotaFlowsContract`, `FakeNotaFlowsClient`, `NotaFlowsClient`; binding lazy em `AppServiceProvider::register()` | `NotaFlowsBindingTest` 5 passed |
| Auditoria | `AuditLogger` nas actions de escrita (provisionar, fiscal, cancelamento) | fases 2/3/4/7; justificativa nunca auditada (grep 0) |
| i18n frontend | `resources/translations/{en,es,pt}/{Fiscal,FiscalCatalog,FiscalNotes}.json` (111 chaves idênticas ×3) | `FiscalNotesTraducoesTest` 1606 assertions |
| Observabilidade | `Log` `notaflows.*` por nota/entrega; `webhook_ultima_entrega_em`; `NotaFlowsWebhookEvento.tentativas` | fases 5/6/7 |

## 4. Comandos executados nesta revisão (pass/fail)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` / `git rev-parse main` | pass (`6e52793…` / `4cbe062…`) |
| `git status --short` | pass (árvore limpa) |
| `git diff --name-status main..HEAD` | pass (351 arquivos; sem alheios/temporários) |
| `grep` por segredos no diff + varredura de temporários | pass (zero ocorrências) |
| `(cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS)` | pass (`v1.yaml: OK`, `v1-revendedor.yaml: OK`) |
| `grep` de transações NotaFlows sem conexão explícita | pass (nenhuma `DB::transaction()` sem conexão) |
| `vendor/bin/sail artisan test --compact` (suíte completa no SHA do épico) | **pass — 4 skipped, 1901 passed (15371 assertions)**, 172.63s |

## 5. Limitações e pendências externas (com dono)

- **fase-8 (cobrança atacado)**: `Sem spec` — pós-MLP (RD9), fora desta revisão. Registrado como limitação, não reprova.
- **fase-9 D-4**: smoke real exige par de dois representantes (premissa externa). Decidido (opção 1): aprovada com pendência registrada; dono `Operação Neurabar + NotaFlows`.
- **fase-7 D-6**: desfecho do cancelamento (`confirmado`/`recusado` por prazo SEFAZ) pendente do provedor; acompanhamento operacional via polling agendado. Aceite do provedor já comprovado (200→`solicitado`, P1).
- **fase-6 D-6**: smoke webhook real pendente de host público https + allowlist de domínio (premissa externa).
- **RD8 (produção)**: gate operacional externo — habilitação NotaFlows + certificado testado por venue; **merge para `main` é exclusivamente humano**.

## 6. Veredito final

**Aprovado (`ok`).** Nenhum achado de código `Crítica`/`Alta`/`Média`/`Baixa` aberto em todo o épico; todos os critérios macro e transversais com rastreabilidade código → teste/comando → evidência; suíte completa verde (1901/4) no SHA do épico; diff íntegro (sem segredos/temporários/alheios); contratos 2.0.0 pinados e íntegros. As pendências remanescentes são externas, com dono registrado no roadmap §10, e não reabrem implementação — o prosseguimento para produção depende do gate humano RD8 e o merge para `main` é decisão humana exclusiva.

---

## 7. Re-revisão final — fase-10 (Ativação de produção) — 2026-12-30

> Rodada de re-revisão final do épico após a fase-10 (`Implementada`), mudança funcional pós-revisão anterior. Par de SHAs: baseline `main` **4cbe062e85ec70b5b7c0b7c35de6b0ce77023521** · épico **d922c59bc81ff0c296458ed19d440d62106324a9** (HEAD, árvore limpa). Seções 1–6 preservadas; esta seção acrescenta a reavaliação.

### 7.1 Escopo

Re-revisão do diff da fase-10 (`git diff 6e52793..HEAD`: **43 arquivos, +4560/−41**, commits `1b32bcc`→`d922c59`) e da integração com as fases 3/6: checklist fiscal da fase-3 estendido com o bloco `producao`; motivos de gate nas notas da fase-6 (`FiscalNoteResource`); rotas/UI/traduções; runbook. Critérios macro do roadmap §5 item 12 e RD8/RD21. Suíte completa re-executada **uma vez** no SHA do épico.

### 7.2 Rastreabilidade — fase-10 (§5 item 12, RD8/RD21)

| Critério | Código/config | Evidência executada | Estado |
|---|---|---|---|
| Testar certificado (`POST /v1/certificados/{ref}/testar`, grava `testado_em`; sem persistência local, sem retry automático — D1/D5) | `TestarCertificadoNotaFlowsAction`, `NotaFlowsConfiguracaoFiscalApi::testarCertificado` (sem `Idempotency-Key`; `EXIGEM_CHAVE_IDEMPOTENCIA` inalterado em 13) | `TestarCertificadoNotaFlowsActionTest` 15 passed; **smoke real** `--testar` exit 0 `testado_em: 2026-12-30T13:58:27+00:00` | ✅ |
| Alternar ambiente do emitente (`PATCH /v1/emitentes/{ref}`, ida e volta; confirmação explícita + gate fail-closed — D3/D4) | `AlternarAmbienteEmitenteNotaFlowsAction` (gate `producao_checklist_incompleto`/`ambiente_confirmacao_ausente`; volta a homologação nunca bloqueada), `AmbienteFiscal` enum | `AlternarAmbienteEmitenteNotaFlowsActionTest` 15 passed; **smoke real** `--ida-volta --confirmo-chave-global-desligada` exit 0 (`homologacao`→`producao`→`homologacao`, sem nota) | ✅ |
| Checklist de produção (`producao.{pronto,pendencias}`; certificado testado + CSC + ambiente) | `ConsultarSituacaoFiscalNotaFlowsAction` (bloco `producao` com `certificado_nao_testado`/`ambiente_*`) | `ConsultarSituacaoFiscalNotaFlowsActionTest` (atualizado); `VenueFiscalAtivacaoControllerTest` 13 passed | ✅ |
| Motivos de gate visíveis nas notas (`erro`+`producao`, classificação defensiva, texto original preservado — D7/D8) | `MotivoGateProducao` (tokens exatos, case-insensitive, sem classificação inventada), `FiscalNoteResource::gate_producao` (só `erro`+`producao`) | `MotivoGateProducaoTest`; `FiscalNoteResourceTest` (`test_gate_so_em_producao`); experimento de remoção → falha | ✅ |
| Rotas/UI/permissões (`settings.fiscal.certificado.testar`, `settings.fiscal.ambiente`; `role:owner,general_manager` + `throttle:5,1` — RD21) | `routes/web/operational.php` (grupo `settings.fiscal` com `module:fiscal_note`+`role:owner,general_manager`), `AlternarAmbienteFiscalRequest`, `VenueFiscalController` | `route:list --name=settings.fiscal` (14 rotas, incl. as 2 novas); `VenueFiscalAtivacaoControllerTest`; experimento remoção `role:` → `test_papeis_sem_permissao_recebem_403` falha | ✅ |
| Auditoria + fail-closed + segredos | `AuditLogger::record` `certificado_testado`/`ambiente_alterado` (before/after, `confirmado`); `Log` sem corpo/segredo; lock `Cache::lock` por venue | testes de auditoria/vazamento; grep de segredo no diff → zero | ✅ |
| i18n | `Fiscal.json` (88) e `FiscalNotes.json` (116) em en/es/pt | `FiscalTraducoesTest`; paridade de chaves verificada (idênticas ×3) | ✅ |
| Runbook operacional | `runbook-ativacao-producao.md` (pré-requisitos plataforma, passo a passo, motivos de gate, volta, avisos) | `test -f` + `grep -c FISCAL_PRODUCAO_HABILITADA` (3) | ✅ |
| Smoke guardado (D11) | `NotaFlowsSmokeAtivacaoCommand` (recusa `production`, exige `--confirmo-chave-global-desligada`, `finally` restaura homologação, exit 2 se restauração falhar) | `NotaFlowsSmokeAtivacaoCommandTest` 7 passed; smoke real registrado | ✅ |

### 7.3 Comandos executados nesta re-revisão (pass/fail)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` / `git rev-parse main` | pass (`d922c59…` / `4cbe062…`) |
| `git status --short` | pass (árvore limpa) |
| `git diff --name-status 6e52793..HEAD` | pass (43 arquivos; sem alheios/temporários) |
| `grep` por segredos no diff da fase-10 | pass (zero) |
| `grep -c EXIGEM_CHAVE_IDEMPOTENCIA` (inalterado) + testar/atualizar sem chave/retry | pass (13 rotas; D5) |
| Paridade de traduções en/pt/es (Fiscal, FiscalNotes) | pass (88/116 chaves idênticas) |
| `vendor/bin/sail artisan test --compact` (suíte completa no SHA `d922c59`) | **pass — 4 skipped, 1989 passed (16675 assertions)**, 176.82s |

### 7.4 Limitações e pendências

- **fase-8** continua `Sem spec` (pós-MLP) — limitação, não reprova.
- **D-3 (fase-10):** formato real do `motivo` dos gates de produção não observável no smoke (nenhuma nota em `erro` em produção); classificação permanece defensiva, degradando para "sem classificação" com `motivo_provedor` preservado.
- **D-1/D-2 (fase-10):** edição cadastral via PATCH e substituir/revogar/renovar certificado — fase futura.
- **D-4/D-5/D-6 (fase-10):** ambiente não cacheado; pré-requisitos da plataforma só informados; classificação monitorada no smoke.
- Pendências externas das rodadas anteriores permanecem com dono (fase-9 D-4, desfecho do cancelamento fase-7, allowlist fase-6, RD8/produção → gate humano; **merge para `main` exclusivamente humano**).

### 7.5 Veredito final (re-revisão)

**Aprovado (`ok`).** A fase-10 integra-se sem regressão às fases 1–7/9 (checklist da fase-3 estendido, motivos de gate nas notas da fase-6, rotas/UI/traduções coerentes); critérios macro §5 item 12 e RD8/RD21 rastreados até código + teste + smoke real; suíte completa verde (**1989 passed, 4 skipped**) no SHA do épico; diff íntegro (sem segredos/alheios/temporários); contratos 2.0.0 pinados. Nenhum achado de código aberto; pendências restantes são externas/dívidas com dono e não reabrem implementação — a virada efetiva de qualquer venue para produção é gate humano (RD8) e o merge para `main` é decisão humana exclusiva.
