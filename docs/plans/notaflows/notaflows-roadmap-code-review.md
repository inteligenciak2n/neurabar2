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
