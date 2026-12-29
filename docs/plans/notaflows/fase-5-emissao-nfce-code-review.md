# fase-5 — Code review da implementação

> Revisão de 2026-12-29 do commit `65ab347` (branch `fase-5-emissao-nfce`, baseline `e136ddf` = `epico/notaflows`) contra o [plano](fase-5-emissao-nfce.md). Modo: fechamento de todos os achados (solicitado por `sol-roda-plano`).

## 1. Resumo

Veredito: **aderente — aprovada (`Implementada`)**, sem achados `Crítica`/`Alta`.

- Suíte completa: `4 skipped, 1677 passed (13393 assertions)` — exit 0 (134.17s).
- Regressão NotaFlows: `622 passed (6257 assertions)` — exit 0.
- Regressão fase-4 (catálogo/snapshot/tributação): `86 passed (702 assertions)` — exit 0.
- `vendor/bin/sail bin pint --dirty --format agent` → `{"tool":"pint","result":"passed"}`.
- 9 grupos de aceite (T5.1–T5.9) verdes, contagens exatamente iguais às do plano.
- `verificar_spec.py --nivel grande --testes` → `125 testes nomeados, 7 ausentes` — os 7 "ausentes" são falsos positivos de linhas com curinga/comando (`MontarEmissaoNfceActionTest::test_*`, `EmitirNfceActionTest::test_*`, `AgendarEmissaoAutomaticaNfceActionTest::*`, `NotasControllerTest::test_*`, `ReenviarEmissaoNfceActionTest::*`, `ReemitirNfceActionTest::*`, `npm run build`); todos os 125 testes nomeados reais existem. `--nivel grande`: `9 tarefas, 0 erros, 0 avisos`.

**Limitações da revisão** (o que não foi reproduzido):
1. **Smoke real G2** (homologação com a Cardinal) não executado — pendência externa/humana (RD19, conversão Cardinal; certificado A1/CSC pendentes). Registrado como pendência externa (seção 10 da spec), não como reprovação. Gate humano da Sol.
2. **Experimentos de remoção** (spec §12.3, itens a–h) **não re-executados** nesta revisão — a instrução desta execução veda alterar código (mesmo que descartável). Os testes de controle negativo existem e passam; a genuinidade de cada um foi conferida por leitura de código (claim atômico com 2 execuções ⇒ 1 requisição; `afterCommit` com `jobs` vazio no rollback; restauração de contexto no `finally`; payload persistido + `payload_hash`; regra `referencia` bloqueando reemissão; `$fillable=[]`; `/v1/nfce` em `EXIGEM_CHAVE_IDEMPOTENCIA`; 403 não-transitório). Não há evidência de que algum desses testes não prova a proteção.

## 2. Achados

| # | Severidade | Tarefa | Arquivo:linha | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| A1 | Baixa (resolvida) | T5.2 | `config/notaflows.php:73` × `fase-5-emissao-nfce.md:206` | Divergência de nome da env var: código `NOTA_FLOWS_TPAG_TABLE_CREDIT` × spec `NOTAFLOWS_TPAG_TABLE_CREDIT` | `grep -rn TPAG_TABLE_CREDIT app config` → código usa `NOTA_FLOWS_`, coerente com as 13 env vars existentes do arquivo (`NOTA_FLOWS_BASE_URL`, `NOTA_FLOWS_CLIENT_ID_REVENDEDOR`, …). A chave de config (`notaflows.tpag_table_credit`) está idêntica em ambos | Decisão: manter o código (segue a convenção do projeto) e alinhar a spec — spec corrigida para `NOTA_FLOWS_TPAG_TABLE_CREDIT` nesta revisão |

Nenhum outro achado. Não há achados abertos.

## 3. Pontos conformes (com evidência)

- **RD11 / D2 — `FiscalNote`:** model `App\Models\Fiscal\FiscalNote` com `$fillable = []`, `BelongsToVenue`, `HasOperationalConnection`, `HasUuids`, `casts()` (estado→`FiscalNoteEstado`, canal→`CanalFiscal`, payload/motivo_detalhe→array, valor_total→decimal:2); enum `FiscalNoteEstado` com `viva()`/`podeReenviar()`/`podeReemitir()`/`terminalNestaFase()`; migration `fiscal_notes` com `unique(attendance_id, tentativa)` e `cascadeOnDelete`. Testes: `FiscalNoteMigrationTest`/`FiscalNoteModelTest` → 7 passed.
- **RD12 / D5 — mapa tPag:** `TPagMapeamento` (cash=01, credit=03, debit=04, pix=17, other=99, table_credit=05 via `config('notaflows.tpag_table_credit')`, valida `^[0-9]{2}$` e recusa `90`); `RateioFiscal` em centavos inteiros (sem float). Testes → 11 passed.
- **D6/D7/D1 — mapper:** `MontarEmissaoNfceAction` puro (não persiste, não lê `app('tenant')`, não chama HTTP), com bloqueios fail-closed (`pagamento_consolidado`, `totais_inconsistentes`, `item_sem_valor`, `troco_sem_pagamento_dinheiro`, `pagamento_excede_total`, `pagamento_insuficiente`, `forma_pagamento_sem_tpag`, `catalogo_fiscal_incompleto`), `presenca` por canal, sem `destinatario`. Testes → 17 passed (inclui schema pinado `EmissaoRequest` e varredura "sem dado do cliente").
- **T5.4 — `/v1/nfce` idempotente:** `'/v1/nfce'` adicionado a `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA`; `NotaFlowsEmissaoApi` valida chave localmente, exige principal delegado, lê `referencia`/`dados.referencia`, protocolo `resposta_sem_referencia`. Testes → 51 passed.
- **RD13/D3/D4/D10/D12 — job e action:** `EmitirNfceAction` com claim atômico (`UPDATE … WHERE estado IN (…)`), payload persistido 1× + `payload_hash` conferido (divergência → `bloqueada` `payload_adulterado`), 403→`bloqueada_provedor` (código preservado; sem bypass/nova chave), 400/409/422→`recusada` sanitizada, transitórias→relança/release, 2xx→`pendente`; `EmitirNfceJob` `afterCommit`, `tries=6`, `backoff=[30,120,300,900,1800]`, `WithoutOverlapping`, `failed()`→`falhou`/`emissao_esgotada`; `ExecutarNoContextoDoVenue` restaura o contexto anterior no `finally`. Testes → 31 passed.
- **RD4/D8/T5.6 — gatilho/hook/varredura:** colunas `nfce_gatilho_salao`/`nfce_gatilho_delivery` default `manual`; `AgendarEmissaoAutomaticaNfceAction` nunca lança; venue não-pronto → nota `bloqueada` `venue_fiscal_incompleto`; hook em `CloseAttendanceAction` (só `$requirePayment`), `afterCommit`; `RetomarEmissoesNotaFlows` reenfileira `aguardando`>5min/`enviando`>10min com a mesma chave. Testes → 21 passed; `schedule:list` → `*/5 * * * *`.
- **D9/T5.7 — ações e rotas:** `SolicitarEmissaoNfceAction` (lockForUpdate na comanda, `unique` de nota viva, chave `{venue}:{attendance}:{tentativa}`), `ReenviarEmissaoNfceAction` (mesma chave), `ReemitirNfceAction` (tentativa+1, recusa com `referencia`/nota viva), 4 rotas com `module:fiscal_note` + `role:owner,general_manager`. Testes → 17 passed; `route:list` → 4 rotas.
- **D14/T5.8 — painel/selo/traduções:** `FiscalNoteResource` sem `payload`/`chave_idempotencia`/`solicitada_por`; selo somente-leitura no `Payment/Index.vue` (a rota `payment.show` renderiza `Payment/Index.vue`, desvio registrado no progress); `FiscalNotes.json` en/es/pt. Testes → 8 passed (949 assertions); `npm run build` e eslint dos arquivos da fase exit 0 (conforme progress).
- **T5.9 — smoke fail-closed:** comando recusa produção/sem confirmação/sem emitente; saída sem segredo/payload. Testes → 5 passed.

## 4. Matriz de critérios de saída (seção 8)

| Critério | Resultado | Evidência executada |
|---|---|---|
| Mapa tPag fechado/testado | ✅ | `TPagMapeamentoTest|RateioFiscalTest` → 11 passed |
| Payload cumpre `EmissaoRequest` e fecha total | ✅ | `MontarEmissaoNfceActionTest` → 17 passed |
| `/v1/nfce` exige `Idempotency-Key` e replay não duplica | ✅ | `NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest|NotaFlowsClientTest` → 51 passed |
| Job idempotente (mesmo corpo/chave, claim, 403 visível, contexto restaurado) | ✅ | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed |
| Gatilho/hook/`afterCommit`/varredura | ✅ | grupo T5.6 → 21 passed + `schedule:list` 1 linha |
| Ações emitir/reenviar/reemitir sem duplicar | ✅ | grupo T5.7 → 17 passed + 4 rotas |
| Painel/selo/traduções | ✅ | grupo T5.8 → 8 passed + `npm run build` 0 |
| Migrations reversíveis e models protegidos | ✅ | `FiscalNoteMigrationTest|FiscalNoteModelTest` → 7 passed + `migrate:status` 2×`[4] Ran` |
| Controle negativo das proteções críticas | ✅ (com limitação) | testes de controle negativo existentes e verdes; experimentos de remoção não re-executados (limitação nº 2) |
| Smoke de comando fail-closed | ✅ | `NotaFlowsSmokeEmissaoCommandTest` → 5 passed |
| Smoke real em homologação | ⏸ pendência externa | não executado (gate humano G2; RD19/Cardinal) |
| Regressão fases 1–4 e 9 | ✅ | `--filter=NotaFlows` → 622 passed; `--filter='CatalogoFiscal|…'` → 86 passed |
| Suíte completa e estilo | ✅ | `--compact` → 1677 passed; `pint --dirty` passed |
| Documentação atualizada | ✅ | roadmap §6 RD12 `fechada` e §11 fase-5 `Implementada` |

## 5. Comandos executados (pass/fail)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` / `git rev-parse epico/notaflows` | pass (`65ab347` / `e136ddf`) |
| `python3 verificar_spec.py … --nivel grande --testes` | pass (125 nomeados; 7 falsos positivos) |
| `test --compact --filter='FiscalNoteMigrationTest|FiscalNoteModelTest'` | pass (7) |
| `test --compact --filter='TPagMapeamentoTest|RateioFiscalTest'` | pass (11) |
| `test --compact --filter=MontarEmissaoNfceActionTest` | pass (17) |
| `test --compact --filter='NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest|NotaFlowsClientTest'` | pass (51) |
| `test --compact --filter='EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest'` | pass (31) |
| `test --compact --filter='FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest'` | pass (21) |
| `test --compact --filter='NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest'` | pass (17) |
| `test --compact --filter='FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest'` | pass (8 / 949) |
| `test --compact --filter=NotaFlowsSmokeEmissaoCommandTest` | pass (5) |
| `test --compact --filter=NotaFlows` | pass (622 / 6257) |
| `test --compact --filter='CatalogoFiscal|OrderItemSnapshotFiscal|MontarSnapshotFiscal|TributacaoItemMontador'` | pass (86 / 702) |
| `test --compact` (suíte completa) | pass (4 skipped, 1677 / 13393) |
| `schedule:list | grep retomar-emissoes` | pass (`*/5 * * * *`) |
| `route:list --name=fiscal-note` / `--name=settings.fiscal.gatilhos` | pass (4 / 1 rota) |
| `migrate:status --database=operation_default_1 --path=…operational | grep 2026_12_30` | pass (2×`[4] Ran`) |
| `bin pint --dirty --format agent` | pass (`passed`) |

## 6. Próximos passos

1. **Smoke real G2** (gate humano da Sol): rodar `notaflows:smoke-emissao <venue> --confirmo-homologacao` quando emitente+certificado A1+CSC estiverem ativos em homologação (destrava com a conversão Cardinal — RD19); confirmar `estado=pendente`, `replay=true`; se o provedor recusar `tPag 05`, repetir com `--tpag-table-credit=99` e ajustar `NOTA_FLOWS_TPAG_TABLE_CREDIT` (escape). Atualizar então a linha do smoke real na seção 8/11 da spec.
2. **Experimentos de remoção** (spec §12.3 a–h) ficam pendentes de execução descartável em uma futura re-revisão, se a Sol quiser o nível de prova completo do protocolo de nível "grande".
3. Merge do épico para a main permanece decisão humana (fora do escopo desta revisão).

## 7. Fechamento do smoke real (G2) — 2026-12-29

Revisão de fechamento do critério "Smoke real em homologação" (antes pendência externa/humana). A Sol executou o gate G2 contra a homologação (driver real, venue da Cardinal fiscalmente ativo):

- Comando: `vendor/bin/sail artisan notaflows:smoke-emissao 01a29da1-30c8-7232-9e41-cd425a93927f --confirmo-homologacao`.
- Resultado: **exit 0**, `estado: pendente`, `referencia: 01a2c231-17b4-732c-9a7f-3d611f2c04e5`, `ambiente: homologacao`, `replay: true` (replay com a mesma chave/corpo, sem duplicar).
- `tPag 05` (Crédito Loja) **aceito pelo provedor** → RD12 confirmada na prática (sem necessidade do escape `99`).
- Saída sem segredos/payload (fail-closed do comando preservado).

Veredito consolidado: **aderente — `Implementada`, sem achados abertos**. O critério do smoke foi marcado cumprido na spec (seção 8) com a evidência acima, e a coluna Evidência da seção 11 (linha "Smoke real `pendente` + RD12 fechada") foi preenchida. Roadmap §6 RD12 atualizada para `fechada: table_credit=05 (aceite confirmado no smoke G2 2026-12-29)`.

Pendências remanescentes: apenas as dívidas registradas na spec (D-1 destinatário/CPF; D-2 pagamento consolidado de mesa/excedente retido; D-3 reemissão pós-rejeição SEFAZ — fase-6; D-4 contingência offline; D-5 `numero_item`/`informacoes_complementares`), nenhuma bloqueante para esta fase.
