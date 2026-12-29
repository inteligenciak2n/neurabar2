# fase-6 — Code review da implementação

> Revisão de 2026-12-29 do commit `179c5f1` (branch `fase-6-sincronizacao-webhook`) contra o [plano](fase-6-sincronizacao-webhook.md). Baseline do épico: `epico/notaflows` @ `6429d0a`. Modo: **fechamento de todos os achados** (Sol).

## 1. Resumo

Veredito: **aderente / aprovado** (sem achados `Crítica`/`Alta`/`Média` abertos). A implementação atende aos contratos, decisões (D1–D14) e critérios de saída do plano. Smoke real em homologação (D-6) permanece **pendência humana/externa declarada** (gate da Sol), como previsto na "Definição de pronto" do plano.

Limitações da revisão: (a) não foi possível reproduzir o smoke real (exige host público https + allowlist NotaFlows, premissa externa do roadmap §10); (b) experimentos de remoção executados para 3 proteções críticas (HMAC, `Authorization` em redirect, rank monotônico); as demais proteções do critério "controle negativo" são cobertas por testes de controle negativo presentes e verdes (mesma praxe da fase-5); (c) o comando `vendor/bin/sail composer qa` do critério de saída não existe no repositório (`composer.json` sem script `qa`) — critério satisfeito pelo equivalente (`artisan test --compact` + `pint`).

## 2. Achados

| # | Severidade | Tarefa | Arquivo:linha | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| A1 | Baixa (documentação) | T6.2 | spec §T6.2 (linhas 206, 217) | Spec cita código de recusa `nota_com_referencia`; o código real (fase-5 e fase-6) usa `nota_ja_existe_no_provedor`. Nome sem impacto: o contrato público pré-existente foi preservado | `grep` mostra `nota_ja_existe_no_provedor` em `ReemitirNfceAction.php:59`, `NotaFlowsMensagensEmissao.php:107` e `ReemitirNfceActionTest.php:44,190`; `nota_com_referencia` só existe como nome do método de teste | Spec corrigida (nome do código) — aprovado |
| A2 | Baixa (documentação) | §8 | spec linha 746 | Critério cita `vendor/bin/sail composer qa`, que não existe no repo (scripts: setup, dev, test, post-*) | `composer.json` sem `qa` | Evidência equivalente: suíte completa + `pint` (registrado) |

Nenhum achado `Crítica`/`Alta`/`Média`.

## 3. Pontos conformes

- **D1/D12 (receptor HMAC):** ordem obrigatória respeitada (UUID → linha/segredo → `AssinaturaWebhook::verificar` → `json_decode`); 401 uniforme sem oráculo; corpo lido 1×; limite 262144 antes do banco; `hash_equals`+`hash_hmac('sha256', t.'.'.corpo)`; janela ±300 s; `throttle:notaflows-webhook` por vínculo+IP em `AppServiceProvider::boot()`.
- **D13 (dedup durável):** `dedup_hash` sha256(origem|id|evento|referencia) com `unique`; insert primeiro; violação ⇒ 200 duplicado; corpo não persistido (só `dados_minimos.valido_ate`).
- **D7/D8 (estados e rank monotônico):** `FiscalNoteEstado` com 7 cases novos, `doProvedor()` fail-closed (null), `ranque()` 1..5, `terminalNestaFase`/`viva`/`podeReemitir`/`podeSincronizarManual`/`emSincronizacao`/`terminalDoProvedor` conforme contrato; `SincronizarFiscalNoteAction` aplica rank sob `lockForUpdate` com HTTP fora da transação.
- **D3 (registro/recriação):** `RegistrarWebhookNotaFlowsAction` com lock próprio (`block(5)`), `Idempotency-Key` por tentativa, segredo só junto com `Ativo` num update, replay sem segredo ⇒ recriar, `webhook_ja_existe` ⇒ desativa+recria 1×, allowlist ⇒ `BloqueadoAllowlist`, **nunca `reativar`**.
- **D5 (GET é a verdade):** `ProcessarWebhookNotaFlowsJob` extrai só `referencia` e reconsulta; evento desconhecido com `referencia` vira gatilho de consulta.
- **D6 (download proxy):** `NotaDocumentoController` sem persistência, sem expor URL assinada; `NotaFlowsClient::baixar` segue ≤2 redirects https sem reenviar `Authorization` a host diferente; valida `Content-Type` e ≤5 MiB.
- **D9 (polling):** dica saas + por nota, lote 20/15, backoff exponencial com tetos, `notaflows:notas:sincronizar` minuto-a-minuto, `--reindexar`.
- **D10 (transferência com webhook):** `webhook_habilitado`, `webhook_url` só quando habilitado, `webhook_segredo` criptografado 1×, pedido legado preserva corpo do re-POST.
- **D11 (certificado):** `certificado.vencendo` marca alerta; reenvio restaura null.
- **D14 (corrida):** `release` 30/60/120/300 (máx 4) e depois `ignorado nota_desconhecida`.
- **Segurança:** segredos `encrypted`+`$hidden`; nunca em log/audit/props/resposta (4 testes de vazamento verdes).
- **Esquema:** 5 migrations `2026_12_31_*` idempotentes com `down()` real.

## 4. Próximos passos

- Smoke real (D-6): `vendor/bin/sail artisan notaflows:smoke-webhook <venue> --registrar --testar --nota=<id>` quando liberado (host público + allowlist) — gate humano da Sol.
- Dívidas D-1..D-10 permanecem como registradas na spec §10.

## 5. Validação das correções (2026-12-29)

| # | Status | Evidência / pendência |
|---|---|---|
| A1 | Corrigido | Spec §T6.2 corrigida para `nota_ja_existe_no_provedor` (2 linhas); código inalterado |
| A2 | Corrigido | Evidência registrada: suíte completa + `pint` substituem `composer qa` inexistente |

## Comandos executados (resultado)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` | `179c5f1…` (confere com branch da fase) |
| `git rev-parse epico/notaflows` | `6429d0a…` (baseline confere) |
| `git status --short` | limpo (antes/entre/depois dos experimentos) |
| `vendor/bin/sail artisan test --compact` | **pass** — 4 skipped, 1832 passed (14495 assertions), 172.28 s (+155 vs fase-5) |
| `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` | **pass** — 777 passed (7359 assertions), 76.39 s |
| `--filter=NotaFlowsWebhookControllerTest` | pass — 16 (61 assertions) ≥ 14 |
| `--filter=NotaDocumentoControllerTest` | pass — 14 (45 assertions) ≥ 11 |
| `--filter=RegistrarWebhookNotaFlowsActionTest\|VerificarWebhooksNotaFlowsActionTest` | pass — 16 (83 assertions) ≥ 11 |
| `--filter=test_duplicado…\|test_entrega_duplicada…` | pass — 2 |
| `--filter=test_webhook_leva…\|test_polling_recupera…` | pass — 2 |
| `--filter=test_nao_regride…\|test_conflito…\|test_duas_sincronizacoes…` | pass — 3 |
| `--filter=test_webhook_rejeitada…\|test_reemite_apos…` | pass — 2 (24 assertions) |
| `--filter=test_segredo_criptografado…\|test_resposta_nao_vaza…\|test_props_nao_vazam…\|test_saida_nao_vaza…` | pass — 4 |
| `--filter=test_corpo_do_post…\|test_segredo_do_202…\|test_evento_concluida…\|test_pedido_legado…` | pass — 4 |
| `--filter=test_certificado_vencendo_marca_alerta` | pass — 1 |
| `--filter=test_dispatch_sincrono…\|test_dispatch_sincrono_que_falha…` | pass — 2 |
| `--filter=AgendamentoNotaFlowsFase6Test` | pass — 1 |
| `--filter=FiscalNotesTraducoesTest` | pass — 2 (1074 assertions) |
| `--filter=NotaFlowsSmokeWebhookCommandTest` | pass — 6 |
| `--filter=MigrationsFase6Test` | pass — 2 |
| `vendor/bin/sail bin pint --dirty --format agent` | pass |
| `vendor/bin/sail npm run build` | pass — exit 0 (6.34 s) |
| `vendor/bin/sail artisan config:show notaflows.webhook.tolerancia_segundos` | `300` |
| `route:list --path=notaflows/webhooks` | 2 rotas POST, sem `auth*` |
| `route:list --name=fiscal-note.notas` | xml/pdf GET (`throttle:30,1`) + sincronizar POST (`throttle:10,1`), grupo `fiscal-note` |
| `schedule:list \| grep notaflows` | 3 comandos: `verificar` 30 6 * * * · `varrer` */2 · `sincronizar` * * * * * |
| `notaflows:smoke-webhook --help` | opções `--registrar`, `--testar`, `--nota` |
| `verificar_spec.py --testes` | 90 testes nomeados, 1 "ausente" = falso positivo (linha 847: comando grep, não teste) |
| **Experimento remoção HMAC** (`AssinaturaWebhook::verificar` → `true`) | `test_assinatura_valida_com_corpo_adulterado_401` etc. → **3 failed** (controle negativo OK); revertido, 2 passed |
| **Experimento remoção `Authorization` em redirect** (`$hostAtual === $origem` removido) | `test_redirect_para_outro_host_nao_reenvia_authorization` → **1 failed** (controle negativo OK); revertido, 2 passed |
| **Experimento remoção rank monotônico** (`ranque() > -999`) | `test_nao_regride_estado_terminal`/`test_conflito…` → **2 failed** (controle negativo OK); revertido, 2 passed |

**Nota sobre `composer qa`:** não existe script `qa` no `composer.json`; o critério "Suíte completa verde e sem regressão" é satisfeito pela suíte completa (`1832 passed`, +155 sobre a referência da fase-5, ≥ +80) e pelo `pint`.
