# fase-7 — Code review da implementação

> Revisão de 2026-12-29 do commit `1e19088` (branch `fase-7-cancelamento-nfce`) contra o [plano](fase-7-cancelamento-nfce.md). Baseline do épico: `epico/notaflows` @ `3ec49a3`. Modo: **fechamento de todos os achados** (Sol).

## 1. Resumo

Veredito: **aderente / aprovado** (sem achados `Crítica`/`Alta`/`Média` abertos). A implementação atende aos contratos, decisões (D1–D13) e critérios de saída do plano; cada tarefa T7.1–T7.7 tem artefato e teste nomeado existentes e verdes. Smoke real em homologação (D-6) permanece **pendência humana/externa declarada** (gate da Sol), como previsto na "Definição de pronto".

Limitações da revisão: (a) smoke real não reproduzido (exige certificado A1 ativo do venue em homologação — premissa externa do roadmap §10, D-6); (b) experimentos de remoção executados para 2 proteções críticas (fail-closed de `em_contingencia` e não-vazamento de justificativa), ambos confirmaram o controle negativo; as demais proteções do critério "controle negativo" são cobertas por testes de controle negativo presentes e verdes (mesma praxe das fases 5/6); (c) dois experimentos de remoção revelaram proteções em camada (revalidação de venue e `lockForUpdate` da decisão) cujos testes passam por mecanismo adjacente — registrados como observação sem severidade, pois a proteção está presente e o comportamento observável é provado; (d) `vendor/bin/sail composer qa` não existe no repositório (`composer.json` sem script `qa`) — critério satisfeito pelo equivalente (suíte completa + Pint + build + traduções + eslint).

## 2. Achados

| # | Severidade | Tarefa | Arquivo:linha | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| — | — | — | — | Nenhum achado `Crítica`/`Alta`/`Média`/`Baixa` aberto. | — | — |

Observações sem severidade (limitações de experimento, não defeitos):

1. **Revalidação de venue é defesa em profundidade não isolada pelo teste.** Removidas as duas checagens explícitas de `venue_id === tenant->id` em `SolicitarCancelamentoNfceAction::execute`/`decidir`, `test_nota_de_outro_venue_recusa` **continuou passando**: o escopo global `BelongsToVenue` (o mesmo que o route binding usa) já faz `where venue_id = tenant` e a nota de outro venue não é encontrada na conexão operacional. A revalidação existe no código e o isolamento entre venues é provado pelo comportamento (ação recusa, `requisicoes()` vazio; controller responde 404 em `test_nota_de_outro_venue_404`). Sem correção.
2. **`lockForUpdate` da decisão (Tx1) não isolado pelo teste.** Removido o `lockForUpdate` apenas do primeiro `SELECT` em `decidir`, `test_http_fora_da_transacao_e_decisao_sob_lock` **continuou passando**: `marcarSolicitado` (Tx2) e `SincronizarFiscalNoteAction` também aplicam `FOR UPDATE`, então o query log continua contendo `FOR UPDATE`. O teste prova `FOR UPDATE` presente + HTTP fora da transação + `solicitando` commitado antes do HTTP; todas as 4 gravações (`decidir`, `marcarSolicitado`, `marcarRecusado`, `reverterSolicitando`) usam `lockForUpdate` no código. Sem correção.

## 3. Pontos conformes

- **D1/T7.1 (cliente tipado):** `NotaFlowsCancelamentoApi::cancelar` final e sem estado; valida principal `Delegado`, referência UUID, justificativa (trim, 15–255 `mb_strlen`, sem `\r\n`) e chave `^[A-Za-z0-9._:-]{8,128}$` **antes** de qualquer HTTP; envia `POST /v1/nfce/{ref}/cancelamento` com corpo mínimo (`justificativa` apenas, sem `codigo_motivo`) e `Idempotency-Key`; devolve `['replay' => ehReplayIdempotente()]` sem ler `dados` (P1).
- **D2/D10 (idempotência):** chave `{venue}:{nota}:cancel:{n}` persistida antes do HTTP (Tx1); repetição `solicitando` com a mesma justificativa reusa a chave; `solicitado` é no-op; `solicitando` + justificativa diferente ⇒ `cancelamento_em_andamento`; `recusado`/`expirado`/`null` ⇒ nova tentativa com chave incrementada; decisão sob `lockForUpdate`.
- **D3 (coluna própria):** `cancelamento_estado` em coluna própria com enum `FiscalNoteCancelamentoEstado`; `FiscalNoteEstado` intocado em `ranque()`/`viva()`/`doProvedor()`/`terminalDoProvedor()` (testes da fase-6 verdes); `cancelamento_justificativa` e `cancelamento_chave_idempotencia` em `$hidden`.
- **D4/D5 (elegibilidade e aviso):** só `Autorizada` cancelável (`podeCancelar`); `em_contingencia` e os demais 12 estados ⇒ `409 nota_nao_cancelavel` **sem chamar o provedor**; `Cancelada` ⇒ `nota_ja_cancelada`; prazo SEFAZ só aviso (`prazo_aviso_ate = autorizada_em + 30 min`, `prazo_aviso_vencido`), botão nunca bloqueado.
- **D7 (sincronização):** `SincronizarFiscalNoteAction::agendamento` mantém polling para `autorizada` com cancelamento pendente (intervalo `min(15×2^n, 300)` s, vida máxima 86400 ⇒ `expirado`); `confirmarCancelamento` só marca `confirmado` quando `pendente()` (cancelamento externo não marca); `SincronizarNotasDoVenueJob` e `--reindexar` incluem `autorizada`+`solicitando|solicitado` no conjunto devido; `FiscalNote::podeSincronizarManual()` cobre `autorizada` pendente/expirado.
- **D8 (mapeamento de resposta):** 2xx ⇒ `solicitado`; 422/403-estável/404/409-definitivo ⇒ `recusado` com `motivo_codigo` sanitizado por `^[a-z0-9_]{1,60}$` (senão `desconhecido`) e `motivo_detalhe` truncado a 500; transitórios (429/5xx/conexão/401/409 `operacao_em_andamento|idempotencia_recurso_indisponivel`) ⇒ mantém `solicitando`, `503 provedor_indisponivel` (ou `409 cancelamento_em_andamento`); nunca rebaixa `confirmado`/`Cancelada`.
- **D9/D12 (erros e auditoria):** `CancelamentoNfceNaoPermitidaException` com allow-list fechada (código fora ⇒ `InvalidArgumentException`); mensagens em inglês em `NotaFlowsMensagensEmissao`; `AuditLogger` registra `cancelamento_solicitado`/`recusado`/`confirmado` sem justificativa (só `justificativa_tamanho`); `Log` sem justificativa/chave/corpo.
- **D11/T7.5 (rota/permissão):** `POST fiscal-note/notas/{fiscalNote}/cancelamento` no grupo `fiscal-note` (`RequireModule:fiscal_note` + `RequireRole:owner,general_manager`) + `throttle:5,1` + `SetVenueContext` + binding escopado por `BelongsToVenue`; controller `cancelar` trata Inertia (303) e JSON (`200`/`409`/`422`/`503`/`404`).
- **T7.6 (UI):** modal `AppConfirmModal` reusado com `confirmDisabled`; textarea 15–255 sem quebra; avisos fixo e âmbar de prazo; selo por `cancelamento.estado`; `usePoll` estendido a `solicitando|solicitado`; traduções en/es/pt completas (`FiscalNotesTraducoesTest` verde).
- **T7.7 (smoke):** `notaflows:smoke-cancelamento` só homologação, exige `--confirmar` (exit 2), imprime só estados/status/chaves (nunca valores/justificativa), restaura o contrato real em `finally`, exit 0 só com `confirmado`.
- **Migration T7.2:** idempotente (`hasColumn`/`hasTable`), índice com guarda em `pg_indexes`, `down()` remove índice e colunas existentes; nunca edita migration aplicada.

## 4. Próximos passos

- Smoke real (D-6): `vendor/bin/sail artisan notaflows:smoke-cancelamento <venue> <referencia> --confirmar` quando liberado (certificado A1 ativo) — gate humano da Sol; registrar P1 e códigos reais de recusa (D-7) no progress file/README.
- Dívidas D-1..D-9 permanecem como registradas na spec §10.

## 5. Validação das correções

N/A — primeira revisão; nenhum achado para re-validar.

## Comandos executados (resultado)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` | `1e19088b45a9589a6543b9ee0a6c11734c89e321` (confere com a branch da fase) |
| `git rev-parse epico/notaflows` | `3ec49a3236d70fcb7987e83062413b4c79705900` (baseline confere) |
| `git status --short` | limpo (antes/entre/depois dos experimentos) |
| `python3 …/verificar_spec.py fase-7-cancelamento-nfce.md --nivel grande --testes` | **pass** — 95 testes nomeados, 1 "ausente" = falso positivo (linha 594: comando `grep`, não teste) |
| `vendor/bin/sail artisan test --compact` | **pass** — 4 skipped, 1901 passed (15371 assertions), 178.02 s (+69 vs fase-6) |
| `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` | **pass** — 846 passed (8235 assertions), 84.20 s (+69) |
| `--filter='NotaFlowsCancelamentoApiTest\|NotaFlowsContratoPinadoTest'` | **pass** — 18 (198 assertions) — `assertCount(13, EXIGEM_CHAVE_IDEMPOTENCIA)` |
| `--filter='MigrationsFase7Test\|FiscalNoteCancelamentoEstadoTest\|FiscalNoteEstadoTest\|FiscalNoteModelTest'` | **pass** — 12 (93 assertions) |
| `--filter='SolicitarCancelamentoNfceActionTest\|CancelamentoNfceNaoPermitidaExceptionTest'` | **pass** — 19 (192 assertions) |
| `--filter='SincronizarFiscalNoteActionCancelamentoTest\|SincronizarNotasDoVenueJobCancelamentoTest\|NotaFlowsWebhookCancelamentoPontaAPontaTest\|SincronizarFiscalNoteManualActionTest\|NotaFlowsNotasSincronizarCommandTest'` | **pass** — 20 (80 assertions) |
| `--filter='NotasControllerCancelamentoTest\|FiscalNoteResourceTest\|PaymentControllerFiscalNoteTest'` | **pass** — 14 (200 assertions) |
| `--filter='FiscalNoteDashboardTest\|FiscalNotesTraducoesTest'` | **pass** — 17 (1606 assertions) |
| `--filter=NotaFlowsSmokeCancelamentoCommandTest` | **pass** — 5 (26 assertions) |
| `--filter='SincronizarFiscalNoteActionTest\|SincronizarNotasDoVenueJobTest'` (fase-6 sem regressão) | **pass** — 18 (82 assertions) |
| `vendor/bin/sail artisan route:list --name=fiscal-note.notas.cancelamento -v` | **pass** — 1 rota `POST` com `web` + `auth:sanctum` + `ThrottleRequests:5,1` + `SetVenueContext` + `RequireModule:fiscal_note` + `RequireRole:owner,general_manager` |
| `grep -rn "cancelamento_justificativa" app/ \| grep -c "Log::\|AuditLogger"` | **pass** — `0` |
| `grep -c "30 minutes" …/en …/es …/pt FiscalNotes.json` | **pass** — `1` em cada idioma |
| `grep -n "fase-7" contracts/README.md` | **pass** — seção "Rotas da fase-7 (cancelamento)" |
| `vendor/bin/sail bin pint --test --dirty` | **pass** — `{"tool":"pint","result":"passed"}` (sem alteração) |
| `vendor/bin/sail npm run build` | **pass** — exit 0 (6.71 s) |
| **Experimento remoção fail-closed** (`FiscalNoteEstado::podeCancelar()` liberando `EmContingencia`) | `test_estados_nao_cancelaveis_nao_chamam_o_provedor` → **1 failed** (controle negativo OK); revertido, verde |
| **Experimento remoção vazamento** (justificativa no payload do `AuditLogger`) | `test_auditoria_e_log_nao_vazam_justificativa` → **1 failed** (controle negativo OK); revertido, verde |
| **Experimento remoção revalidação de venue** (action) | `test_nota_de_outro_venue_recusa` → **ainda passa** (escopo global `BelongsToVenue` é a proteção efetiva; revalidação é defesa em profundidade) — observação sem severidade |
| **Experimento remoção `lockForUpdate` da decisão (Tx1)** | `test_http_fora_da_transacao_e_decisao_sob_lock` → **ainda passa** (Tx2 e sincronizador também usam `FOR UPDATE`; teste prova `FOR UPDATE` + HTTP fora da transação) — observação sem severidade |

## Veredito

**Aprovado.** Todos os critérios de saída com evidência executada (exceto o smoke real D-6, pendência humana declarada). Nenhum achado aberto. Spec e índice do roadmap atualizados para `Implementada` pela `venus-revisa-plano`.

## 6. Fechamento parcial do smoke real (D-6) — 2026-12-29

> Rodada de fechamento documental (Sol executou o smoke real em homologação; esta revisão registra a evidência). Sem mudança de estado da fase (`Implementada` mantida) nem de código.

**Evidência parcial (driver real, homologação):**

1. **Pré-requisito (GET real OK):** a nota do G2 (`01a2c231-17b4-732c-9a7f-3d611f2c04e5`, venue Cardinal `01a29da1-30c8-7232-9e41-cd425a93927f`) foi sincronizada via `SincronizarFiscalNoteAction` → estado local `autorizada` — o `GET /v1/nfce/{ref}` real funcionou de ponta a ponta.
2. **Solicitação aceita:** `notaflows:smoke-cancelamento <venue> <referencia> --justificativa=… --confirmar` → `estado: autorizada` · `cancelamento_estado: solicitado` · `status_http: 200` — o provedor **aceitou** o cancelamento (`200`, contrato sem `202`), confirmando a **premissa P1** ("2xx = pedido aceito"; a verdade vem do `GET`). Saída com as **chaves** da resposta (nunca valores/segredos), chave de idempotência única. Exit 1 porque o smoke exige `confirmado`.
3. **Desfecho pendente:** após ~2 min de sincronizações, o provedor mantém `solicitado` — a nota foi autorizada há horas e o prazo SEFAZ de 30 min provavelmente venceu; a **recusa final deve chegar depois**, via webhook/polling (que produção acompanha; em dev o scheduler não roda).

**Fechamento do critério:** a parte comprovável do critério D-6 está evidenciada (aceite do provedor = `200`/`solicitado`, sem vazamento, P1 confirmada); o desfecho `confirmado`/`recusado` permanece **pendência observável** com dono `operação` (o polling agendado acompanha em produção) — registrado na spec §8 (critério marcado como parcial) e §10 (D-6 atualizado; D-7 ganha a evidência real de `200` aceito, com o código de recusa por prazo SEFAZ ainda pendente).

**Veredito mantido:** `aprovado` (a fase segue `Implementada`; a pendência do desfecho do cancelamento não reabre implementação — é acompanhamento operacional do provedor).
