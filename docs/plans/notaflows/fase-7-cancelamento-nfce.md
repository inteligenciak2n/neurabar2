# fase-7 — Cancelamento de NFC-e (plano detalhado)

> **Status: Implementada** (2026-12-29, revisão da fase) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 11). Revisão: [fase-7-cancelamento-nfce-code-review.md](fase-7-cancelamento-nfce-code-review.md).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md). Depende de: fase-5 (`FiscalNote`, `EmitirNfceAction`), fase-6 (`SincronizarFiscalNoteAction`, webhook, polling, painel), fase-2 (credencial delegada). Decisões herdadas: RD6, RD7, RD10, RD13, RD14. Base normativa: [fase-5](fase-5-emissao-nfce.md), [fase-6](fase-6-sincronizacao-webhook.md) (D5 webhook é gatilho e o GET é a verdade; D8 transições monotônicas), `AGENTS.md` (conexão operacional em `DB::connection(...)->transaction`, i18n 100% frontend, mensagens de backend em inglês), contrato pinado `contracts/v1.yaml` 2.0.0 (`POST /v1/{tipo}/{referencia}/cancelamento`, schema `CancelamentoRequest`), guia `/docs/guias/emissao-nfe` §Contingência (`409 nota_nao_cancelavel`).

## 1. Objetivo e fora de escopo

**Objetivo.** Permitir que o operador (owner/general_manager) cancele uma NFC-e **autorizada** a partir do painel de notas: (1) action `SolicitarCancelamentoNfceAction` envia `POST /v1/nfce/{referencia}/cancelamento` com justificativa (15–255 caracteres) e `Idempotency-Key` própria por tentativa de cancelamento; (2) o estado do cancelamento é rastreado **localmente em coluna própria** (`cancelamento_estado`: `solicitando` → `solicitado` → `confirmado`, ou `recusado`/`expirado`) sem tocar no `estado` fiscal da nota, que continua refletindo só a verdade do provedor; (3) a confirmação chega pelo canal da fase-6 (webhook `nota.cancelada` como gatilho + `GET /v1/nfce/{referencia}` como verdade + polling de reconciliação), que passa a cobrir também a nota `autorizada` com cancelamento pendente; (4) restrições por estado: só `autorizada` é cancelável, `em_contingencia` e demais estados recusam com `409 nota_nao_cancelavel`; (5) UX: modal com justificativa e **aviso de prazo SEFAZ (30 min)**, estado do cancelamento visível no painel e no selo da comanda; (6) replay tolerado e sem cancelamento duplicado.

**Fora de escopo (com a fase/dívida que absorve):**

| Item excluído | Motivo / destino |
|---|---|
| CCe, inutilização, cancelamento de NFe/NFS-e | Fora do MLP (RD6). O contrato tem `/v1/nfse/{ref}/cancelamento`; não é usado. Dívida D-1. |
| Campo `codigo_motivo` (`1`, `2`, `9`) do `CancelamentoRequest` | Opcional no contrato; o MVP não o envia nem expõe na UI. Dívida D-2. |
| Reemissão de NFC-e após `cancelada` (nova venda fiscal da mesma comanda) | `FiscalNoteEstado::viva()` mantém `Cancelada` bloqueando nova emissão (fase-6 D8). Decisão de produto fica para fase futura. Dívida D-3. |
| Cancelamento de nota `em_contingencia` | O provedor recusa até autorizar (`409 nota_nao_cancelavel`); o Neurabar nem chama (D4). |
| Notificação ativa (e-mail/push) de cancelamento recusado/expirado | Sinalização é no painel; dívida D-4 (mesma da D-2 da fase-6). |
| Cancelamento por substituição, estorno financeiro/pagamento do pedido | Fora do escopo fiscal; o cancelamento fiscal não altera `Payment` nem `Attendance`. Dívida D-5. |
| Bloqueio local por prazo | O prazo da SEFAZ varia por UF; o provedor decide (D5). Só há aviso. |
| Smoke real em homologação | Premissa externa (certificado A1 ativo do venue); T7.7 entrega o comando e o roteiro, a evidência é humana (D-6). |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Contrato pinado: `POST /v1/{tipo}/{referencia}/cancelamento` (`tipo` ∈ `nfe`,`nfce`), escopo `notas:emitir`, **`Idempotency-Key` obrigatória** (`required: true`), corpo `CancelamentoRequest {justificativa (string 15–255, obrigatória), codigo_motivo (enum "1","2","9", nullable)}`, resposta `200 RespostaGenerica {dados: object}`, erros declarados `401`,`403`,`422`,`429`,`500` | Existe. **Não há `202` nem `409` no YAML**; o `409 nota_nao_cancelavel` vem só do guia | `sed -n 5084,5152p docs/plans/notaflows/contracts/v1.yaml`, `sed -n 6992,7005p` idem |
| Estado `cancelada` do provedor, `cancelada_em`, `documentos.situacao` (`normal`/`cancelada`), webhook `nota.cancelada` | Existe no contrato; **não existe** estado intermediário `cancelamento_solicitado` do provedor | `grep -n "cancelada\|nota.cancelada" docs/plans/notaflows/contracts/v1.yaml` |
| O formato da resposta do `POST` de cancelamento (`dados` genérico) e se o provedor devolve `cancelada` na hora ou só após processar o evento SEFAZ **não é especificado** | Lacuna de evidência → premissa P1 (D3/D7): a resposta 2xx significa "pedido aceito"; a verdade é o `GET`. Validada no smoke (T7.7) | contrato acima; guia sem seção de cancelamento além de `nota_nao_cancelavel` |
| Códigos de erro do `422` de cancelamento (fora de prazo, justificativa inválida, evento já registrado) **não estão documentados** | Lacuna → D8 mapeia qualquer 4xx definitivo para `cancelamento_recusado` guardando o `codigo` bruto sanitizado; os códigos reais entram na dívida D-7 após o smoke | contrato (`422` genérico `Problema`) |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` tem 12 padrões e **não** inclui `/v1/nfce/{ref}/cancelamento`; `NotaFlowsContratoPinadoTest` afirma `assertCount(12, …)` e só mapeia `/v1/nfce` → `/v1/{tipo}` | Precisa estender (T7.1) | `app/Services/NotaFlows/NotaFlowsRotas.php`, `tests/Feature/NotaFlows/NotaFlowsContratoPinadoTest.php:80-118` |
| `FiscalNote.estado` (enum `FiscalNoteEstado`, 14 cases): `Autorizada` ranque 4, `Cancelada` ranque 5 (transição `autorizada`→`cancelada` já aplica); `doProvedor('cancelada')` mapeado; `terminalDoProvedor()` inclui `Autorizada` e `Cancelada` | Existe | `app/Enums/FiscalNoteEstado.php` |
| `SincronizarFiscalNoteAction::agendamento()` zera `proxima_sincronizacao_em` para estado `terminalDoProvedor()` — nota `autorizada` **nunca** é re-consultada pelo polling | Lacuna: sem mudança, o cancelamento pendente só se confirmaria por webhook | `app/Actions/NotaFlows/SincronizarFiscalNoteAction.php` (`agendamento`) |
| `SincronizarNotasDoVenueJob` (3 queries) e `notaflows:notas:sincronizar --reindexar` selecionam só `pendente`/`em_contingencia`/`indeterminada` | Precisa incluir `autorizada` com `cancelamento_estado` em (`solicitando`,`solicitado`) | `app/Jobs/NotaFlows/SincronizarNotasDoVenueJob.php`, `app/Console/Commands/NotaFlowsNotasSincronizarCommand.php` |
| `FiscalNoteEstado::podeSincronizarManual()` é `emSincronizacao() \|\| Erro`; `autorizada` não atualiza manualmente | Precisa abrir exceção quando há cancelamento pendente | `app/Enums/FiscalNoteEstado.php`, `app/Actions/NotaFlows/SincronizarFiscalNoteManualAction.php` |
| `ProcessarWebhookNotaFlowsJob` já assina `nota.cancelada` (lista D4 da fase-6) e trata qualquer `nota.*` como gatilho do `GET` | Reuso sem mudança de roteamento; teste novo prova o ponta a ponta | `app/Jobs/NotaFlows/ProcessarWebhookNotaFlowsJob.php:155-200`, fase-6 D4/D5 |
| Painel: rotas em `routes/web/operational.php` grupo `fiscal-note` (`module:fiscal_note` + `role:owner,general_manager`); `NotasController` com `reenviar`/`reemitir`/`sincronizar`; `FiscalNoteResource::acoes`; `FiscalNote/Index.vue` com `router.post` por ação; selo no pagamento em `PaymentController::fiscalNotePayload` | Existe; padrão de erro `EmissaoNfceNaoPermitidaException` + `NotaFlowsMensagensEmissao` (mensagens em inglês, tradução no Vue em `resources/translations/{en,es,pt}/FiscalNotes.json`) | `routes/web/operational.php:185-192`, `app/Http/Controllers/FiscalNote/NotasController.php`, `app/Http/Resources/FiscalNoteResource.php`, `resources/js/Pages/FiscalNote/Index.vue`, `app/Http/Controllers/Payment/PaymentController.php:152-173` |
| `EmissaoNfceNaoPermitidaException::CODIGOS` é allow-list fechada; código desconhecido lança `InvalidArgumentException` | Cancelamento usa exceção própria com allow-list própria (D9) | `app/Exceptions/NotaFlows/EmissaoNfceNaoPermitidaException.php` |
| Cliente HTTP: `NotaFlowsContract::enviar(principal, método, caminho, corpo, chaveIdempotencia)`; erros tipados (`NotaFlowsValidacaoException` 422, `NotaFlowsConflitoException` 409 transitória, `NotaFlowsAcessoNegadoException` 403, `NotaFlowsNaoEncontradoException` 404, `NotaFlowsLimiteException` 429, `NotaFlowsServidorException`, `NotaFlowsConexaoException`); `NotaFlowsResposta::ehReplayIdempotente()` | Existe | `app/Services/NotaFlows/NotaFlowsClient.php`, `app/Exceptions/NotaFlows/*` |
| `FiscalNote` migration operacional: `solicitada_por uuid null`; última migration da fase-6 `2026_12_31_100000_add_sincronizacao_to_fiscal_notes_table.php` (colunas `cancelada_em`, `documento_*`, `proxima_sincronizacao_em`, `tentativas_sync`, `sincronizacao_expirada_em`) | Existe; nada de cancelamento | `database/migrations/operational/` |
| Suíte NotaFlows: 777 testes verdes na revisão da fase-6; completa 1832 | Contagem de partida (registrar a real no progress file) | [fase-6-code-review](fase-6-sincronizacao-webhook-code-review.md) |

## 3. Decisões

| ID | Decisão | Opções consideradas | Escolha e motivo | Consequência |
|---|---|---|---|---|
| D1 (RD6) | Rota `POST /v1/nfce/{referencia}/cancelamento` sob a credencial **delegada** do venue (`notas:emitir`, já concedida pelo RD16). Cliente tipado novo `NotaFlowsCancelamentoApi::cancelar` | reaproveitar `NotaFlowsEmissaoApi`; chamada direta ao contrato | Classe nova, pequena e sem estado, igual a `NotaFlowsNotasApi`; mantém a validação de principal e referência UUID num ponto só | Sem estado em memória; sem retry próprio (retry é do cliente HTTP e da repetição do operador com a mesma chave) |
| D2 (RD13) | **`Idempotency-Key` é obrigatória** (contrato). Formato `{venue_id}:{fiscal_note_id}:cancel:{cancelamento_tentativa}` (≈ 85 caracteres, compatível com `^[A-Za-z0-9._:-]{8,128}$`). `cancelamento_tentativa` começa em 1 e só **incrementa** quando a tentativa anterior terminou em `recusado` ou `expirado` | chave por clique (UUID aleatório); chave só por nota | Uma chave por tentativa lógica permite repetir a mesma tentativa (rede, timeout, duplo clique) sem cancelamento duplo e permite nova tentativa depois de recusa definitiva (corpo novo exige chave nova: `409 chave_idempotencia_reutilizada`) | Chave e justificativa persistidas **antes** da chamada HTTP; replay `200` + `Idempotent-Replay: true` é sucesso |
| D3 | **Estado do cancelamento em coluna própria, não em `estado`.** `FiscalNote.estado` continua refletindo só o provedor (fase-6 D7/D8). `cancelamento_estado` (string 16, null = nunca solicitado): `solicitando` (persistido antes do HTTP; ambíguo se a resposta se perder), `solicitado` (provedor aceitou o pedido), `confirmado` (provedor reporta `cancelada`), `recusado` (4xx definitivo), `expirado` (sem confirmação até a vida máxima D7) | novo case `cancelamento_solicitado` em `FiscalNoteEstado` | Evita mexer em `ranque()`, `viva()`, `doProvedor()`, `terminalDoProvedor()` e nos testes da fase-6; o estado `autorizada` permanece verdadeiro até o provedor dizer o contrário; o roadmap pede "estados de cancelamento", entregues pelo enum novo `FiscalNoteCancelamentoEstado` | A UI combina `estado` + `cancelamento_estado`; cancelamento feito **fora** do Neurabar leva `estado=cancelada` com `cancelamento_estado = null` (sem mentir sobre quem cancelou) |
| D4 (RD6) | **Elegibilidade local (fail-closed, sem chamar o provedor):** `estado = Autorizada`, `referencia` não nula, `tipo = 'nfce'` e `cancelamento_estado` ∈ {`null`, `recusado`, `expirado`, `solicitando`}. `solicitado` ⇒ idempotente sem nova chamada (D10). `Cancelada` ⇒ `409 nota_ja_cancelada`. Qualquer outro estado, incluindo `em_contingencia`, `pendente`, `rejeitada`, `denegada`, `erro`, `indeterminada`, `aguardando`, `enviando`, `bloqueada*`, `recusada`, `falhou` ⇒ `409 nota_nao_cancelavel` | deixar o provedor decidir tudo; liberar `em_contingencia` | O guia manda o provedor recusar contingência; barrar local economiza uma chamada e dá mensagem estável. O provedor segue como autoridade final (um `409 nota_nao_cancelavel` dele também vira `recusado`/mesma mensagem) | `em_contingencia` só fica cancelável depois que o polling da fase-6 a levar a `autorizada` |
| D5 | **Prazo SEFAZ é aviso, não bloqueio.** `config('notaflows.cancelamento.prazo_aviso_minutos')` = `30`. O Resource expõe `cancelamento.prazo_aviso_ate = autorizada_em + 30 min` e `cancelamento.prazo_aviso_vencido` (bool). A UI mostra, no modal, "SEFAZ costuma aceitar cancelamento de NFC-e até 30 minutos após a autorização" e, se vencido, destaca em âmbar que o provedor pode recusar; o botão continua habilitado | bloquear no Neurabar após 30 min; configurar prazo por UF | O prazo depende da UF e da regra do provedor, não documentado no contrato; bloquear local geraria falso negativo irreversível | A recusa por prazo vem do provedor e vira `recusado` com mensagem; dívida D-7 para mapear o código real depois do smoke |
| D6 | **Justificativa:** `required|string`, `trim`, 15–255 caracteres (`mb_strlen`), sem `\r`/`\n`; validada na FormRequest **e** de novo na action e no cliente tipado (defesa em profundidade). Texto livre do operador, persistido em `fiscal_notes.cancelamento_justificativa` (necessário para o replay D2) e **nunca** entra em log, AuditLog ou resposta de erro (AuditLog guarda só o tamanho) | confirmar no contrato apenas 15–255; permitir quebra de linha | 15–255 vem do contrato; a exclusão de quebra de linha segue a regra já documentada para justificativa de contingência e evita XML de evento rejeitado; o texto pode conter dado pessoal do cliente, por isso não vai a log | `422` com `erros.justificativa` (padrão FormRequest do Laravel) |
| D7 (RD7) | **Sincronização do cancelamento reusa o canal da fase-6.** Webhook `nota.cancelada` já dispara o `GET`; o `SincronizarFiscalNoteAction` passa a (a) gravar `cancelamento_estado = confirmado` quando aplica `cancelada` sobre `solicitando`/`solicitado`; (b) manter agendamento de polling para `autorizada` com `cancelamento_estado` ∈ {`solicitando`,`solicitado`}: intervalo `min(15 × 2^tentativas, 300)` s, primeira consulta imediata após o aceite (best-effort na própria requisição), vida máxima `config('notaflows.cancelamento.vida_maxima_segundos')` = `86400` contada de `cancelamento_solicitada_em`; vencida ⇒ `cancelamento_estado = expirado` e `proxima_sincronizacao_em = null`; (c) o `Update` manual passa a valer para `autorizada` com cancelamento pendente ou `expirado` | polling só por webhook; novo job de cancelamento | Sem nova infraestrutura de fila; o polling cobre webhook perdido; 24 h cobre atraso de processamento do evento na SEFAZ | `SincronizarNotasDoVenueJob`, `--reindexar` e `podeSincronizarManual()` ganham a condição; a dica de polling do vínculo (`notaflows_organizacoes.proxima_sincronizacao_em`) é recalculada com os dois conjuntos |
| D8 | **Mapeamento de resposta do `POST`:** 2xx (200 ou replay) ⇒ `solicitado`; **4xx definitivo** (`422`, `403` com código estável, `404`, `409` ≠ conflito de idempotência em andamento) ⇒ `recusado` com `cancelamento_motivo_codigo` = `codigo` do problem+json sanitizado por `^[a-z0-9_]{1,60}$` (senão `desconhecido`) e `cancelamento_motivo_detalhe` = `detalhe` truncado a 500; **transitório** (429, 5xx, conexão, `409 operacao_em_andamento`/`idempotencia_recurso_indisponivel`) ⇒ **mantém `solicitando`**, responde `503 provedor_indisponivel` (ou `409 cancelamento_em_andamento` no caso de conflito), repetir é seguro pela mesma chave; `401`/falha de credencial ⇒ mantém `solicitando`, `503 provedor_indisponivel` e log de aviso | tratar todo erro como recusa; tratar timeout como falha | Recusa definitiva precisa liberar nova tentativa com nova chave; erro ambíguo não pode liberar nova chave (risco de cancelamento duplo) | `solicitando` é o estado "incerto": só a repetição com **a mesma justificativa** ou a confirmação via `GET` o resolve |
| D9 (RD14) | **Erros locais:** exceção própria `CancelamentoNfceNaoPermitidaException` com allow-list `CODIGOS`: `nota_nao_cancelavel`, `nota_ja_cancelada`, `cancelamento_em_andamento`, `cancelamento_recusado`, `provedor_indisponivel`, `vinculo_indisponivel`, `acesso_negado`, `revendedor_suspenso`, `revendedor_encerrado`, `vinculo_sem_escopo`; mensagens em inglês em `NotaFlowsMensagensEmissao` (tradução no Vue, `FiscalNotes.json`) | reusar `EmissaoNfceNaoPermitidaException` | A allow-list da exceção de emissão é testada como conjunto fechado; misturar códigos quebra a regra "código desconhecido lança" | Controller devolve `409` (regra), `503` (provedor) ou `422` (validação) com `{codigo, message}` em JSON e `back()->withErrors(['fiscal' => …])` em Inertia |
| D10 | **Replay e duplo clique.** (a) `solicitado` ⇒ no-op idempotente (303 sem chamar o provedor); (b) `solicitando` + **mesma** justificativa ⇒ reenvia com a **mesma** chave; (c) `solicitando` + justificativa **diferente** ⇒ `409 cancelamento_em_andamento` sem chamar o provedor (corpo diferente com a mesma chave daria `409 chave_idempotencia_reutilizada`); (d) `recusado`/`expirado` ⇒ nova tentativa (`cancelamento_tentativa + 1`, chave nova) com a justificativa recebida. Toda decisão é tomada sob `lockForUpdate` da nota | liberar duas chamadas concorrentes | O lock serializa a decisão e a gravação de `solicitando`; o HTTP corre fora da transação (padrão fase-6 D5) | Duas requisições simultâneas: a segunda lê `solicitando` com a mesma chave e repete a chamada, o provedor responde replay ou `operacao_em_andamento` (D8) |
| D11 | **Permissão e escopo:** rota no grupo `fiscal-note` existente (`module:fiscal_note` + `role:owner,general_manager`), `throttle:5,1`; route model binding da `FiscalNote` já escopado por `BelongsToVenue` (nota de outro venue ⇒ 404). Sem rota JSON separada: a mesma rota atende Inertia e JSON (`expectsJson`) | permissão nova `fiscal.cancel`; só owner | Mesmo padrão das ações da fase-5/6 (owner/general_manager); cancelar é irreversível, por isso o `throttle` baixo | Sem migration de permissões |
| D12 (RD14) | **Auditoria:** `AuditLogger::record` em `notaflows.nfce.cancelamento_solicitado` (antes/depois do `cancelamento_estado`, `cancelamento_tentativa`, `justificativa_tamanho`), `notaflows.nfce.cancelamento_recusado` (`motivo_codigo`), `notaflows.nfce.cancelamento_confirmado` (no sincronizador); log `notaflows.cancelamento.*` com `fiscal_note_id`, `venue_id`, `tentativa`, sem justificativa, sem corpo | registrar o texto da justificativa | Texto livre pode ter dado pessoal; o tamanho basta para rastrear | Teste de vazamento (T7.3) |
| D13 | **Sem job, HTTP síncrono na requisição do operador.** A janela é curta (30 min) e o operador precisa de retorno imediato; o cliente HTTP já tem timeout e retry de transitórios. Falha transitória deixa `solicitando` e o operador repete (D10) | job com fila | Job assíncrono atrasaria o resultado dentro de uma janela de 30 min e criaria mais um estado sem ganho | Requisição pode durar até o timeout do cliente (`config('notaflows.http.timeout')`); sem estado em memória |

Perguntas ao usuário: **nenhuma bloqueante** (nenhuma decisão muda contrato existente ou exige decisão humana; premissas do provedor estão registradas como P1/D-7 e validadas no smoke). Pontos a **confirmar** na revisão do plano: (1) D3 estado em coluna própria em vez de novo case em `FiscalNoteEstado`; (2) D5 prazo só como aviso; (3) D4 `em_contingencia` barrada localmente; (4) D13 chamada síncrona sem job.

## 4. Modelo de dados / contratos externos

**Config** (`config/notaflows.php`, bloco novo `cancelamento`):

| Chave | Default | local/testing | produção/staging |
|---|---|---|---|
| `cancelamento.prazo_aviso_minutos` | `30` | `30` | `30` |
| `cancelamento.vida_maxima_segundos` | `86400` | `86400` | `86400` |
| `cancelamento.intervalo_base` | `15` | `15` | `15` |
| `cancelamento.teto_intervalo` | `300` | `300` | `300` |

**Migration nova** (nunca editar migration aplicada; idempotente com `Schema::hasColumn`/`hasTable`; `down()` remove as colunas e o índice de fato): `database/migrations/operational/2027_01_01_100000_add_cancelamento_to_fiscal_notes_table.php` — em `fiscal_notes`: `cancelamento_estado string(16) null`, `cancelamento_tentativa unsignedSmallInteger default 0`, `cancelamento_chave_idempotencia string(128) null`, `cancelamento_justificativa string(255) null`, `cancelamento_solicitada_por uuid null`, `cancelamento_solicitada_em timestamp null`, `cancelamento_motivo_codigo string(60) null`, `cancelamento_motivo_detalhe string(500) null`; `index(cancelamento_estado, proxima_sincronizacao_em)`.

**Enums:** novo `App\Enums\FiscalNoteCancelamentoEstado` (`Solicitando='solicitando'`, `Solicitado='solicitado'`, `Confirmado='confirmado'`, `Recusado='recusado'`, `Expirado='expirado'`) com `pendente(): bool` (`Solicitando`/`Solicitado`) e `permiteNovaTentativa(): bool` (`Recusado`/`Expirado`). `FiscalNoteEstado` ganha `podeCancelar(): bool` (só `Autorizada`) e `podeSincronizarManual()` continua como está (a condição de cancelamento pendente fica em `FiscalNote::podeSincronizarManual()`, D7).

**`FiscalNote` (modelo):** cast `cancelamento_estado => FiscalNoteCancelamentoEstado::class`, `cancelamento_tentativa => integer`, `cancelamento_solicitada_em => datetime`; `$hidden` ganha `cancelamento_justificativa` e `cancelamento_chave_idempotencia`; `$fillable` continua vazio. Método `podeSincronizarManual(): bool` = `estado->podeSincronizarManual() || (estado === Autorizada && (cancelamento_estado?->pendente() || cancelamento_estado === Expirado))`.

**Rota externa (NotaFlows)**, credencial delegada: `POST /v1/nfce/{referencia}/cancelamento` — cabeçalho `Idempotency-Key` (obrigatório), corpo `{"justificativa": "<15–255>"}` (sem `codigo_motivo`), `200` (incluindo replay com `Idempotent-Replay: true`), erros `400 chave_idempotencia_ausente|invalida`, `403 vinculo_sem_escopo|acesso_negado|revendedor_suspenso|revendedor_encerrado`, `404`, `409 nota_nao_cancelavel|chave_idempotencia_reutilizada|operacao_em_andamento`, `422 validacao_falhou|<códigos de negócio não documentados>`, `429`, `5xx`.

**Rota interna (Neurabar):**

| Rota | Auth | Request | Resposta |
|---|---|---|---|
| `POST /fiscal-note/notas/{fiscalNote}/cancelamento` (name `fiscal-note.notas.cancelamento`) | grupo `fiscal-note` (`module:fiscal_note` + `role:owner,general_manager`) + `throttle:5,1` | `{justificativa: string}` (FormRequest `CancelarNfceRequest`) | Inertia: `303` para `fiscal-note.index`; JSON: `200 {"cancelamento_estado": "solicitado\|solicitando\|confirmado"}`; `409 {"codigo","message"}` (`nota_nao_cancelavel`,`nota_ja_cancelada`,`cancelamento_em_andamento`,`cancelamento_recusado`); `422` validação; `503 provedor_indisponivel`; `404` nota de outro venue |

**Artefatos de código (nomes exatos):** `App\Services\NotaFlows\NotaFlowsCancelamentoApi`; `App\Actions\NotaFlows\SolicitarCancelamentoNfceAction`; `App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException`; `App\Enums\FiscalNoteCancelamentoEstado`; `App\Http\Requests\FiscalNote\CancelarNfceRequest`; `NotasController::cancelar`; comando `notaflows:smoke-cancelamento`; alterações em `SincronizarFiscalNoteAction`, `SincronizarNotasDoVenueJob`, `NotaFlowsNotasSincronizarCommand`, `SincronizarFiscalNoteManualAction`, `FiscalNoteResource`, `PaymentController::fiscalNotePayload`, `FiscalNote/Index.vue`, `NotaFlowsRotas`, `NotaFlowsMensagensEmissao`, `FiscalNotes.json` (en/es/pt).

**Resource (`FiscalNoteResource`) — chaves novas:** `acoes.cancelar` (bool: `estado->podeCancelar()` e `referencia` não nula e `cancelamento_estado` ≠ `Solicitado`), `cancelamento` = `{estado: ?string, tentativa: int, solicitada_em: ?iso8601, motivo_codigo: ?string, motivo: ?string, mensagem: ?string, prazo_aviso_ate: ?iso8601, prazo_aviso_vencido: bool}`. **Nunca** `cancelamento_justificativa` nem `cancelamento_chave_idempotencia`.

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP (operador) | Job de polling / webhook (worker) | Job `sync` dentro de requisição | CLI (smoke/reindexar) | Teste |
|---|---|---|---|---|---|
| Conexão operacional do venue (`OperationalConnection::current()`) | `SetVenueContext` define; `DB::connection(OperationalConnection::current())->transaction` nas duas gravações; **nunca** `DB::transaction()` pura | `ExecutarNoContextoDoVenue` define e restaura o anterior; mesma conexão explícita | já na requisição; restaura o valor da requisição | smoke usa `ExecutarNoContextoDoVenue` | `RefreshAllDatabases` |
| Lock da linha `fiscal_notes` (`lockForUpdate`) | action: lock curto na decisão + lock curto na aplicação do resultado; **HTTP fora de ambos** | `SincronizarFiscalNoteAction` mantém lock na aplicação | idem HTTP | N/A | transação do teste |
| Idempotency-Key de cancelamento | gerada e persistida na 1ª tentativa; reusada em reenvio; nova só após `recusado`/`expirado` | N/A (job não envia cancelamento) | N/A | smoke gera a própria chave `…:smoke:…` não persistida | `FakeNotaFlowsClient::requisicoes()` |
| `cancelamento_estado` | action define `solicitando`/`solicitado`/`recusado`; sincronizador define `confirmado`/`expirado` | sincronizador define `confirmado`/`expirado` sob lock; nunca regride `confirmado` | idem | N/A | testes T7.3/T7.4 |
| `proxima_sincronizacao_em` (dica de polling) | action grava a primeira consulta (`now()`) ao aceitar | sincronizador recalcula; job recalcula a dica do vínculo | idem | `--reindexar` resgata notas pendentes de cancelamento sem dica | testes T7.4 |

**Interações:**

- Action de cancelamento × `SincronizarFiscalNoteAction` (polling/webhook): ambas gravam a mesma linha. O HTTP do cancelamento corre fora do lock; se o webhook `nota.cancelada` chegar antes de a action gravar `solicitado`, o sincronizador aplica `cancelada` e marca `confirmado` (D7a); a action, ao reabrir o lock, **não rebaixa**: se `estado` já é `Cancelada`/`cancelamento_estado = confirmado`, mantém e não grava `solicitado`. Teste: `test_confirmacao_chegando_antes_do_aceite_nao_e_rebaixada`.
- `agendamento()` × cancelamento pendente: o ramo "terminal zera a agenda" passa a respeitar `cancelamento_estado->pendente()` em `Autorizada`; sem isso a nota autorizada nunca seria consultada. Teste: `test_autorizada_com_cancelamento_pendente_continua_agendada`.
- Polling do venue × expiração: o job que expira (`expirado`) e a action de nova tentativa lidam com a mesma linha; `expirado` é lido sob lock na decisão D10(d). Teste: `test_nova_tentativa_apos_expirado_usa_nova_chave`.
- Webhook (gatilho) × justificativa: o corpo do webhook não é persistido (fase-6 D13); a justificativa nunca transita pelo receptor. Sem interação.
- Sem interações com a emissão (fase-5): `EmitirNfceAction` e `ReemitirNfceAction` não leem colunas de cancelamento; `Cancelada` continua `viva()` (D-3).

## 6. Tarefas

### T7.1 — Cliente tipado de cancelamento, regra de idempotência e contrato pinado

**Objetivo:** existe `NotaFlowsCancelamentoApi::cancelar` que chama `POST /v1/nfce/{referencia}/cancelamento` com chave obrigatória, e a suíte de contrato prova que a rota exige `Idempotency-Key`.

**Depende de:** D1, D2, D6.

**Contrato:**
- `App\Services\NotaFlows\NotaFlowsCancelamentoApi::__construct(NotaFlowsContract $cliente)` (final, sem estado).
- `cancelar(NotaFlowsPrincipal $principal, string $referencia, string $justificativa, string $chaveIdempotencia): array{replay: bool}` — valida principal `Delegado`, `referencia` UUID, justificativa (`trim`, 15–255 por `mb_strlen`, sem `\r`/`\n`) e chave (`^[A-Za-z0-9._:-]{8,128}$`); envia `enviar($principal, 'POST', "/v1/nfce/{$referencia}/cancelamento", ['justificativa' => $justificativa], $chaveIdempotencia)`; devolve `['replay' => $resposta->ehReplayIdempotente()]`. Não lê campos do corpo da resposta (P1). Exceções: `NotaFlowsRequisicaoInvalidaException` (`principal_invalido`, `requisicao_invalida`, `validacao_falhou`, `chave_idempotencia_invalida`, `chave_idempotencia_ausente`) **antes** de qualquer HTTP; as exceções tipadas do cliente HTTP propagam.
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` ganha `'/v1/nfce/{ref}/cancelamento'` (13 padrões).
- `config/notaflows.php`: bloco `cancelamento` da seção 4.

**Comportamento por modo:** N/A: sem estado compartilhado (classe sem estado; a chave e o corpo entram por parâmetro).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| principal revendedor | exceção local, sem HTTP | N/A (local) | `principal_invalido` | `NotaFlowsCancelamentoApiTest::test_recusa_principal_revendedor_sem_http` |
| referência não UUID | exceção local | N/A | `requisicao_invalida` | `NotaFlowsCancelamentoApiTest::test_recusa_referencia_invalida_sem_http` |
| justificativa com 14 / 256 caracteres, com `\n`, só espaços | exceção local | N/A | `validacao_falhou` | `NotaFlowsCancelamentoApiTest::test_recusa_justificativa_fora_do_contrato_sem_http` |
| chave vazia ou com caractere fora do padrão | exceção local | N/A | `chave_idempotencia_ausente`/`chave_idempotencia_invalida` | `NotaFlowsCancelamentoApiTest::test_recusa_chave_invalida_sem_http` |
| provedor 200 com `Idempotent-Replay: true` | sucesso com `replay = true` | 200 | N/A | `NotaFlowsCancelamentoApiTest::test_replay_200_e_sucesso` |
| provedor 422/409 | exceção tipada propaga | 422/409 | do problem+json | `NotaFlowsCancelamentoApiTest::test_erros_tipados_propagam` |

**Segurança e privilégio:** só credencial delegada (`notas:emitir`). A justificativa nunca entra em mensagem de exceção, log nem `requisicoes()` serializado em saída de teste.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsCancelamentoApiTest::test_envia_post_com_chave_e_corpo_minimo` | caminho `/v1/nfce/{ref}/cancelamento`, método POST, corpo só `justificativa`, cabeçalho `Idempotency-Key` | `FakeNotaFlowsClient` via contrato | `testing` | falha se enviar `codigo_motivo` ou omitir a chave |
| `NotaFlowsCancelamentoApiTest::test_recusa_principal_revendedor_sem_http` | sem HTTP com principal errado | idem | idem | falha se a validação for removida (requisição aparece em `requisicoes()`) |
| `NotaFlowsCancelamentoApiTest::test_recusa_referencia_invalida_sem_http` | UUID obrigatório | idem | idem | idem |
| `NotaFlowsCancelamentoApiTest::test_recusa_justificativa_fora_do_contrato_sem_http` | 14/256/`\n`/espaços | idem | idem | idem |
| `NotaFlowsCancelamentoApiTest::test_recusa_chave_invalida_sem_http` | formato da chave | idem | idem | idem |
| `NotaFlowsCancelamentoApiTest::test_replay_200_e_sucesso` | replay devolve `replay=true` | idem | idem | falha se `ehReplayIdempotente()` for ignorado |
| `NotaFlowsCancelamentoApiTest::test_erros_tipados_propagam` | 422 vira `NotaFlowsValidacaoException`, 409 `NotaFlowsConflitoException` | idem | idem | falha se a API engolir a exceção |
| `NotaFlowsContratoPinadoTest::test_rotas_com_chave_idempotencia_cobrem_cancelamento` | `/v1/nfce/{ref}/cancelamento` existe no YAML (`/v1/{tipo}/{referencia}/cancelamento`, `tipo` com `nfce`) com parâmetro `IdempotencyKey` obrigatório; `assertCount(13, EXIGEM_CHAVE_IDEMPOTENCIA)` atualizado | lê `contracts/v1.yaml` | `testing` | falha se o padrão for removido da lista |
| `NotaFlowsContratoPinadoTest::test_cancelamento_request_tem_limites_pinados` | `CancelamentoRequest.justificativa` `minLength 15`/`maxLength 255` | lê YAML | idem | falha se o contrato pinado mudar sem atualizar o plano |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsCancelamentoApiTest'` → 7 testes verdes.
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsContratoPinadoTest'` → verde, incluindo os dois testes novos.

**Não fazer:**
- Não enviar `codigo_motivo` — fora do MVP (D-2) e o contrato o aceita ausente.
- Não repetir a chamada dentro da classe — retry é do cliente HTTP; um segundo POST no mesmo método esconderia falha e quebraria a leitura de `replay`.
- Não interpretar `dados.estado` da resposta (P1) — o estado vem do `GET` (fase-6 D5).

**Armadilhas:** contrato dependente do lado do provedor (resposta `RespostaGenerica` sem campos fixos); o teste de contrato precisa mapear `/v1/nfce/{ref}/cancelamento` para `/v1/{tipo}/{referencia}/cancelamento` como já faz para `/v1/nfce`.

### T7.2 — Migration, enum `FiscalNoteCancelamentoEstado` e modelo

**Objetivo:** a `FiscalNote` guarda o estado e os dados da tentativa de cancelamento sem alterar `estado`.

**Depende de:** D3, D6, D10.

**Contrato:**
- Migration `2027_01_01_100000_add_cancelamento_to_fiscal_notes_table.php` (colunas e índice da seção 4), idempotente por `Schema::hasColumn`; `down()` remove índice e colunas existentes.
- `App\Enums\FiscalNoteCancelamentoEstado` com `pendente(): bool` e `permiteNovaTentativa(): bool`.
- `FiscalNoteEstado::podeCancelar(): bool` — `true` só para `Autorizada`.
- `FiscalNote`: casts, `$hidden` e `podeSincronizarManual(): bool` da seção 4.
- `SincronizarFiscalNoteManualAction` passa a usar `$nota->podeSincronizarManual()` em vez de `$nota->estado->podeSincronizarManual()`.

**Comportamento por modo:** N/A: sem estado compartilhado (schema e enum).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| migration rodada duas vezes | segunda execução não falha | N/A | N/A | `MigrationsFase7Test::test_migration_e_idempotente` |
| `down()` | remove colunas e índice | N/A | N/A | `MigrationsFase7Test::test_down_reverte` |
| valor de `cancelamento_estado` fora do enum | `ValueError` no cast (nunca valor silencioso) | N/A | N/A | `FiscalNoteCancelamentoEstadoTest::test_valor_desconhecido_lanca` |
| mass assignment de `cancelamento_estado` | ignorado (`$fillable` vazio) | N/A | N/A | `FiscalNoteModelTest::test_cancelamento_fora_do_fillable` |

**Segurança e privilégio:** `cancelamento_justificativa` e `cancelamento_chave_idempotencia` em `$hidden`; `toArray()`/JSON da nota não os contêm.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `MigrationsFase7Test::test_migration_e_idempotente` | 2× `up` sem erro, colunas existem | `Schema` na conexão operacional | `RefreshAllDatabases` | falha se a migration criar coluna sem `hasColumn` |
| `MigrationsFase7Test::test_down_reverte` | `down` remove colunas e índice | idem | idem | falha se `down()` ficar vazio |
| `FiscalNoteCancelamentoEstadoTest::test_pendente_e_nova_tentativa` | `pendente()` = solicitando/solicitado; `permiteNovaTentativa()` = recusado/expirado | enum | `testing` | falha se `confirmado` for tratado como pendente |
| `FiscalNoteCancelamentoEstadoTest::test_valor_desconhecido_lanca` | `tryFrom`/cast com valor novo não vira estado válido | enum | idem | N/A (controle é o próprio teste) |
| `FiscalNoteEstadoTest::test_pode_cancelar_so_autorizada` | os 14 cases: só `Autorizada` ⇒ `true` | enum | idem | falha se `EmContingencia` retornar `true` |
| `FiscalNoteModelTest::test_cancelamento_fora_do_fillable_e_hidden` | `fill()` não grava; `toArray()` sem justificativa/chave | modelo | `RefreshAllDatabases` | falha se os campos entrarem em `$fillable`/saírem de `$hidden` |
| `FiscalNoteModelTest::test_pode_sincronizar_manual_com_cancelamento_pendente` | `Autorizada` + `solicitado` ⇒ `true`; `Autorizada` sem cancelamento ⇒ `false`; `Cancelada` ⇒ `false` | modelo | idem | falha se `Autorizada` comum ficar atualizável |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='MigrationsFase7Test|FiscalNoteCancelamentoEstadoTest|FiscalNoteEstadoTest|FiscalNoteModelTest'` → ≥ 7 verdes.
- `vendor/bin/sail artisan migrate:status | grep -c 2027_01_01_100000` → `1` (após `migrate`).

**Não fazer:**
- Não editar a migration `2026_12_31_100000…` nem a de criação — migration aplicada é imutável.
- Não criar case `cancelamento_solicitado` em `FiscalNoteEstado` — alteraria `ranque()`, `viva()` e os testes da fase-6 (D3).
- Não persistir a justificativa em coluna `json` junto do `payload` — o `payload` tem verificação de integridade (`payload_adulterado`) da fase-5.

**Armadilhas:** P-migrations (down vazio); tenant (a migration é da conexão operacional, não `saas`).

### T7.3 — `SolicitarCancelamentoNfceAction`

**Objetivo:** o operador consegue pedir o cancelamento de uma NFC-e autorizada com repetição segura e estados corretos.

**Depende de:** T7.1, T7.2, D2, D4, D6, D8, D9, D10, D12, D13.

**Contrato:**
- `App\Actions\NotaFlows\SolicitarCancelamentoNfceAction::__construct(NotaFlowsCredencialResolver $credencialResolver, NotaFlowsCancelamentoApi $api, SincronizarFiscalNoteAction $sincronizar)`.
- `execute(FiscalNote $nota, string $justificativa, string $usuarioId): FiscalNote` — fluxo exato:
  1. **Tx 1** (`DB::connection(OperationalConnection::current())->transaction`): `lockForUpdate` da nota; recusas D4 (`nota_ja_cancelada`, `nota_nao_cancelavel`); `solicitado` ⇒ devolve a nota sem chamar o provedor (D10a); `solicitando` com justificativa diferente ⇒ `cancelamento_em_andamento` (D10c); caso contrário grava `cancelamento_estado = solicitando`, `cancelamento_tentativa` (incrementa só se o estado anterior era `recusado`/`expirado`/`null`; mantém se era `solicitando`), `cancelamento_chave_idempotencia = "{venue}:{nota}:cancel:{tentativa}"`, `cancelamento_justificativa` (trim), `cancelamento_solicitada_por`, `cancelamento_solicitada_em` (só na primeira tentativa de uma sequência), zera `cancelamento_motivo_*` (define `null`; o valor anterior de recusa é descartado de propósito).
  2. **Fora de transação:** `principal = $credencialResolver->principalDoVenue($venue)`; `$api->cancelar(...)`.
  3. **Tx 2** (lock da nota): se `estado === Cancelada` ou `cancelamento_estado === Confirmado` ⇒ mantém (não rebaixa); senão aplica D8: sucesso ⇒ `solicitado`, `proxima_sincronizacao_em = now()`, `tentativas_sync = 0`, `sincronizacao_expirada_em = null`; recusa definitiva ⇒ `recusado` + `cancelamento_motivo_codigo`/`_detalhe`; transitório ⇒ mantém `solicitando`.
  4. Após sucesso, **fora de transação**, chama `$sincronizar->execute($referencia, 'cancelamento')` dentro de `try/catch (NotaFlowsException)` (falha só gera `Log::warning`, nunca desfaz o `solicitado`).
- Exceções: `CancelamentoNfceNaoPermitidaException` (códigos D9). `NotaFlowsProvisionamentoException` do resolver ⇒ `vinculo_indisponivel`. Transitórios ⇒ `provedor_indisponivel` (conflito de idempotência em andamento ⇒ `cancelamento_em_andamento`). Recusa definitiva ⇒ `cancelamento_recusado`; `403` com `codigo` ∈ {`acesso_negado`,`revendedor_suspenso`,`revendedor_encerrado`,`vinculo_sem_escopo`} propaga esse código (D9). Em todas as recusas definitivas o estado gravado é `recusado`.
- `App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException::__construct(string $codigo)` e `codigo(): string`, com `CODIGOS` da D9; código fora da lista lança `InvalidArgumentException`.
- `NotaFlowsMensagensEmissao::CODIGOS`/`MENSAGENS` ganham: `nota_nao_cancelavel` ("This NFC-e cannot be cancelled in its current state."), `nota_ja_cancelada` ("This NFC-e is already cancelled."), `cancelamento_em_andamento` ("A cancellation is already in progress for this NFC-e."), `cancelamento_recusado` ("The fiscal provider refused the cancellation.").
- Auditoria e log (D12).

**Comportamento por modo:**
- HTTP: operador aguarda a resposta; o HTTP ao provedor corre fora das duas transações.
- Job `sync` dentro de requisição / worker: N/A: a action só é chamada por requisição HTTP e pelo smoke (CLI), nunca por job.
- Erro no meio: queda entre Tx 1 e HTTP deixa `solicitando` (resolvido por repetição com a mesma chave); queda entre HTTP e Tx 2 também deixa `solicitando` (replay do provedor devolve sucesso na repetição).
- Contexto do venue: `app('tenant')` presente (middleware); no smoke usa `ExecutarNoContextoDoVenue`.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| nota `em_contingencia`, `pendente`, `rejeitada` ou qualquer estado ≠ `autorizada` | sem HTTP | 409 | `nota_nao_cancelavel` | `SolicitarCancelamentoNfceActionTest::test_estados_nao_cancelaveis_nao_chamam_o_provedor` (dataset com todos os 13 estados ≠ `Autorizada`) |
| nota `cancelada` | sem HTTP | 409 | `nota_ja_cancelada` | `SolicitarCancelamentoNfceActionTest::test_cancelada_recusa_sem_http` |
| `referencia` nula | sem HTTP | 409 | `nota_nao_cancelavel` | `SolicitarCancelamentoNfceActionTest::test_sem_referencia_recusa` |
| `solicitado` + novo pedido | no-op | 200/303 | N/A | `SolicitarCancelamentoNfceActionTest::test_solicitado_e_idempotente_sem_http` |
| `solicitando` + mesma justificativa | reenvia com a mesma chave | 200/303 | N/A | `SolicitarCancelamentoNfceActionTest::test_repeticao_mesma_justificativa_reusa_a_chave` |
| `solicitando` + justificativa diferente | recusa sem HTTP | 409 | `cancelamento_em_andamento` | `SolicitarCancelamentoNfceActionTest::test_justificativa_diferente_em_andamento_recusa` |
| provedor 200 | `solicitado` + consulta imediata | 200/303 | N/A | `SolicitarCancelamentoNfceActionTest::test_sucesso_marca_solicitado_e_agenda_consulta` |
| provedor 200 + `GET` mostra `cancelada` | `confirmado`, `estado=cancelada` | 200/303 | N/A | `SolicitarCancelamentoNfceActionTest::test_consulta_imediata_confirma_quando_provedor_ja_cancelou` |
| `GET` imediato falha (5xx) | continua `solicitado`, log de aviso | 200/303 | N/A | `SolicitarCancelamentoNfceActionTest::test_falha_da_consulta_imediata_nao_desfaz_o_aceite` |
| provedor 422 / 409 `nota_nao_cancelavel` / 404 / 403 com código estável | `recusado` + motivo; nova tentativa usa chave nova | 409 | `cancelamento_recusado` (ou o código de 403 de D9) | `SolicitarCancelamentoNfceActionTest::test_recusa_definitiva_grava_recusado_e_libera_nova_chave` |
| provedor 5xx/429/conexão | continua `solicitando` | 503 | `provedor_indisponivel` | `SolicitarCancelamentoNfceActionTest::test_transitorio_mantem_solicitando_e_reusa_chave` |
| `409 operacao_em_andamento` | continua `solicitando` | 409 | `cancelamento_em_andamento` | `SolicitarCancelamentoNfceActionTest::test_conflito_de_idempotencia_em_andamento` |
| vínculo indisponível | sem HTTP, estado volta a `null`/anterior | 409 | `vinculo_indisponivel` | `SolicitarCancelamentoNfceActionTest::test_vinculo_indisponivel_nao_deixa_solicitando` |
| `codigo` do problem+json fora de `^[a-z0-9_]{1,60}$` | grava `desconhecido` | 409 | `cancelamento_recusado` | `SolicitarCancelamentoNfceActionTest::test_codigo_do_provedor_e_sanitizado` |

**Segurança e privilégio:** a action não verifica papel (o middleware do grupo `fiscal-note` faz); a nota vem de binding escopado por `BelongsToVenue`; a action **revalida** `$nota->venue_id === app('tenant')->id` e lança `nota_nao_cancelavel` se divergir (defesa em profundidade contra uso por comando). Justificativa, chave e corpo **não** vão a log, AuditLog, exceção ou resposta.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `SolicitarCancelamentoNfceActionTest::test_sucesso_marca_solicitado_e_agenda_consulta` | `solicitado`, chave `{venue}:{nota}:cancel:1`, POST registrado com corpo mínimo | action com `FakeNotaFlowsClient` | `RefreshAllDatabases`, vínculo ativo | falha se a chave não for persistida antes do HTTP |
| `SolicitarCancelamentoNfceActionTest::test_http_fora_da_transacao_e_decisao_sob_lock` | durante o POST `DB::transactionLevel()` da conexão operacional é 0 e o estado `solicitando` já está **commitado**; Tx 2 usa `lockForUpdate` | callback do Fake lê a conexão | idem | falha se o HTTP for movido para dentro da transação |
| `SolicitarCancelamentoNfceActionTest::test_estados_nao_cancelaveis_nao_chamam_o_provedor` | os 13 estados ≠ `Autorizada` recusam, `requisicoes()` vazio, estado intacto | action | idem | falha se `EmContingencia` for liberada |
| `SolicitarCancelamentoNfceActionTest::test_cancelada_recusa_sem_http` | `nota_ja_cancelada` | action | idem | falha se cair em `nota_nao_cancelavel` |
| `SolicitarCancelamentoNfceActionTest::test_sem_referencia_recusa` | referência nula | action | idem | falha se chamar o provedor |
| `SolicitarCancelamentoNfceActionTest::test_solicitado_e_idempotente_sem_http` | 2ª chamada não gera POST | action ×2 | idem | falha se reenviar |
| `SolicitarCancelamentoNfceActionTest::test_repeticao_mesma_justificativa_reusa_a_chave` | `solicitando` → 2 POSTs com a **mesma** chave e corpo | action após falha transitória | idem | falha se gerar chave nova |
| `SolicitarCancelamentoNfceActionTest::test_justificativa_diferente_em_andamento_recusa` | `cancelamento_em_andamento` sem POST | action | idem | falha se enviar corpo diferente com a mesma chave |
| `SolicitarCancelamentoNfceActionTest::test_consulta_imediata_confirma_quando_provedor_ja_cancelou` | confirmação pelo `GET` | Fake programado com `cancelada` | idem | falha se confiar em `dados.estado` do POST |
| `SolicitarCancelamentoNfceActionTest::test_falha_da_consulta_imediata_nao_desfaz_o_aceite` | `solicitado` mantido | Fake com 503 no GET | idem | falha se o `catch` for removido |
| `SolicitarCancelamentoNfceActionTest::test_recusa_definitiva_grava_recusado_e_libera_nova_chave` | `recusado`; 2ª tentativa usa `cancel:2` | Fake 422 depois 200 | idem | falha se a chave for reusada com justificativa nova |
| `SolicitarCancelamentoNfceActionTest::test_transitorio_mantem_solicitando_e_reusa_chave` | 503 ⇒ `solicitando`, `provedor_indisponivel` | Fake 503 | idem | falha se virar `recusado` |
| `SolicitarCancelamentoNfceActionTest::test_conflito_de_idempotencia_em_andamento` | `409 operacao_em_andamento` | Fake 409 | idem | falha se virar `recusado` |
| `SolicitarCancelamentoNfceActionTest::test_vinculo_indisponivel_nao_deixa_solicitando` | sem vínculo ⇒ nenhum estado gravado | resolver real sem vínculo | idem | falha se `solicitando` ficar gravado |
| `SolicitarCancelamentoNfceActionTest::test_codigo_do_provedor_e_sanitizado` | `Bad Code!` ⇒ `desconhecido` | Fake 422 | idem | falha se gravar valor cru |
| `SolicitarCancelamentoNfceActionTest::test_confirmacao_chegando_antes_do_aceite_nao_e_rebaixada` | nota vira `cancelada/confirmado` entre HTTP e Tx 2 ⇒ permanece | callback do Fake aplica sincronização | idem | falha se Tx 2 gravar `solicitado` sobre `confirmado` |
| `SolicitarCancelamentoNfceActionTest::test_nota_de_outro_venue_recusa` | `venue_id` ≠ tenant ⇒ recusa sem HTTP | action com nota de outro venue | duas venues | falha se a revalidação for removida |
| `SolicitarCancelamentoNfceActionTest::test_auditoria_e_log_nao_vazam_justificativa` | `AuditLog` e `Log` sem texto da justificativa nem chave; com `justificativa_tamanho` | action com `Log::spy()` | idem | falha se a justificativa entrar no payload do audit |
| `CancelamentoNfceNaoPermitidaExceptionTest::test_codigo_fora_da_lista_lanca` | allow-list fechada; todos os `CODIGOS` têm mensagem | exceção | `testing` | falha se um código ficar sem mensagem em `NotaFlowsMensagensEmissao` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='SolicitarCancelamentoNfceActionTest|CancelamentoNfceNaoPermitidaExceptionTest'` → ≥ 19 verdes.
- `grep -rn "cancelamento_justificativa" app/ | grep -c "Log::\|AuditLogger"` → `0`.

**Não fazer:**
- Não chamar o provedor dentro da transação — segura o lock durante a latência (fase-6 D5).
- Não gerar a chave de idempotência a cada clique — duplo clique viraria dois cancelamentos.
- Não tratar timeout como recusa — liberaria nova chave sobre uma operação possivelmente aceita.
- Não usar `DB::transaction()` sem conexão — usa a conexão `saas`, não a operacional (AGENTS.md).
- Não alterar `estado` da nota na action — só o sincronizador aplica `cancelada` (D3).

**Armadilhas:** P-idempotência (retry com corpo diferente), P-transação (HTTP dentro do lock), P-segredo/PII em log (justificativa).

### T7.4 — Sincronização: confirmação, polling e expiração do cancelamento

**Objetivo:** o cancelamento solicitado chega a `confirmado` por webhook ou polling, e nunca fica pendente indefinidamente.

**Depende de:** T7.2, T7.3, D7.

**Contrato:**
- `SincronizarFiscalNoteAction::aplicar`: ao aplicar `Cancelada` (ou ao reencontrar `Cancelada` igual) com `cancelamento_estado` ∈ {`solicitando`,`solicitado`}, grava `cancelamento_estado = confirmado`, `cancelamento_motivo_* = null` e registra `AuditLogger::record('notaflows.nfce.cancelamento_confirmado', …)`; cancelamento feito fora do Neurabar não grava `cancelamento_estado`.
- `SincronizarFiscalNoteAction::agendamento`: para `Autorizada` com `cancelamento_estado->pendente()`, **não** zera a agenda; intervalo `min(cancelamento.intervalo_base × 2^tentativas, cancelamento.teto_intervalo)`; se `now() > cancelamento_solicitada_em + vida_maxima` ⇒ grava `cancelamento_estado = expirado`, `proxima_sincronizacao_em = null`, `tentativas_sync = 0`.
- `SincronizarNotasDoVenueJob` (as 3 queries) e `NotaFlowsNotasSincronizarCommand` (`--reindexar` e seleção de vínculos): conjunto devido = (`estado` ∈ {`pendente`,`em_contingencia`,`indeterminada`}) **ou** (`estado = autorizada` e `cancelamento_estado` ∈ {`solicitando`,`solicitado`}); o resgate de notas órfãs do `--reindexar` define `proxima_sincronizacao_em = now()` para as `autorizada` pendentes de cancelamento sem dica.
- `FiscalNote::podeSincronizarManual()` (T7.2) é usado por `SincronizarFiscalNoteManualAction` (já alterado em T7.2) e pelo Resource.
- Nenhuma mudança em `ProcessarWebhookNotaFlowsJob`: o evento `nota.cancelada` dispara o `GET` e a sincronização aplica D7a.

**Comportamento por modo:**
- Worker (polling/webhook): `ExecutarNoContextoDoVenue` já define e restaura o contexto; a aplicação continua sob `lockForUpdate`.
- Job `sync` dentro de requisição: preserva o contexto da requisição (teste existente da fase-6 cobre; não regredir).
- Erro no meio: falha do `GET` mantém `solicitado` e reagenda com o backoff do cancelamento (o job existente já reagenda 429/5xx/conexão).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `GET` devolve `cancelada` | `estado=cancelada`, `cancelamento_estado=confirmado`, agenda zerada | N/A | N/A | `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_confirma_cancelamento_solicitado` |
| `GET` devolve `autorizada` com cancelamento pendente | mantém `solicitado`, reagenda com `intervalo_base` do cancelamento | N/A | N/A | `SincronizarFiscalNoteActionCancelamentoTest::test_autorizada_com_cancelamento_pendente_continua_agendada` |
| passou a vida máxima sem confirmação | `expirado`, sem agenda; `Update` manual continua permitido | N/A | N/A | `SincronizarFiscalNoteActionCancelamentoTest::test_expira_apos_vida_maxima` |
| cancelamento feito fora do Neurabar | `estado=cancelada`, `cancelamento_estado = null` | N/A | N/A | `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_externa_nao_marca_confirmado` |
| `GET` volta a `autorizada` depois de `cancelada` | não regride (ranque 5 > 4) | N/A | N/A | `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_nao_regride_para_autorizada` |
| webhook `nota.cancelada` duplicado | segundo evento é no-op | N/A | N/A | `NotaFlowsWebhookCancelamentoPontaAPontaTest::test_evento_duplicado_nao_reaplica` |

**Segurança e privilégio:** o sincronizador roda com a credencial delegada do venue do contexto; consulta só `GET`. Sem escrita em nota de outro venue (`where venue_id`, já existente).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_confirma_cancelamento_solicitado` | `confirmado` + `cancelada_em` do provedor | action com Fake `GET cancelada` | `RefreshAllDatabases` | falha se o ramo `confirmado` for removido |
| `SincronizarFiscalNoteActionCancelamentoTest::test_autorizada_com_cancelamento_pendente_continua_agendada` | `proxima_sincronizacao_em` ≈ `now()+15 s·2^n`, nunca nulo | action | idem | falha se `agendamento()` zerar a agenda de `Autorizada` |
| `SincronizarFiscalNoteActionCancelamentoTest::test_expira_apos_vida_maxima` | `Carbon::setTestNow` +24 h ⇒ `expirado`, agenda nula | action | idem | falha se a expiração for removida (agenda infinita) |
| `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_externa_nao_marca_confirmado` | `cancelamento_estado` permanece `null` | action | idem | falha se marcar `confirmado` sem pedido |
| `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_nao_regride_para_autorizada` | rank monotônico | action | idem | falha se o rank for removido |
| `SincronizarNotasDoVenueJobCancelamentoTest::test_polling_confirma_cancelamento_com_webhook_perdido` | polling seleciona `autorizada`+`solicitado` e leva a `confirmado` | `SincronizarNotasDoVenueJob::dispatch` na fila `sync` | idem | falha se a query não incluir `autorizada` pendente |
| `SincronizarNotasDoVenueJobCancelamentoTest::test_polling_ignora_autorizada_sem_cancelamento` | `autorizada` comum não é consultada (zero GET) | job | idem | falha se a query incluir toda `autorizada` |
| `SincronizarNotasDoVenueJobCancelamentoTest::test_dispatch_sincrono_preserva_contexto_da_requisicao` | contexto do venue idêntico antes/depois | `dispatch` `sync` dentro da requisição | idem | falha se o job limpar o contexto |
| `NotaFlowsNotasSincronizarCommandTest::test_reindexar_resgata_autorizada_com_cancelamento_pendente` | `--reindexar` define a dica | comando artisan | idem | falha se o resgate ignorar `autorizada` pendente |
| `NotaFlowsWebhookCancelamentoPontaAPontaTest::test_webhook_nota_cancelada_confirma_cancelamento` | rota pública assinada → job → `GET` → `confirmado` | `POST /api/notaflows/webhooks/vinculos/{id}` com HMAC válido, fila `sync` | idem | falha se o evento `nota.cancelada` não disparar o `GET` |
| `NotaFlowsWebhookCancelamentoPontaAPontaTest::test_evento_duplicado_nao_reaplica` | dedup da fase-6 vale para `nota.cancelada` | idem ×2 | idem | falha se `unique(dedup_hash)` for removido |
| `SincronizarFiscalNoteManualActionTest::test_manual_permitido_com_cancelamento_pendente_ou_expirado` | `Autorizada`+`solicitado`/`expirado` ⇒ permitido; `Autorizada` comum ⇒ `sincronizacao_nao_permitida` | action | idem | falha se `Autorizada` comum for liberada |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='SincronizarFiscalNoteActionCancelamentoTest|SincronizarNotasDoVenueJobCancelamentoTest|NotaFlowsWebhookCancelamentoPontaAPontaTest|SincronizarFiscalNoteManualActionTest|NotaFlowsNotasSincronizarCommandTest'` → todos verdes (≥ 12 novos).
- `vendor/bin/sail artisan test --compact --filter='SincronizarFiscalNoteActionTest|SincronizarNotasDoVenueJobTest'` → verdes (fase-6 sem regressão).

**Não fazer:**
- Não incluir **todas** as `autorizada` no polling — multiplicaria o custo de consultas por venue (a fase-6 D9 limita o orçamento a 15 GET/venue/min).
- Não confiar no corpo do webhook para marcar `confirmado` — o `GET` é a verdade (fase-6 D5).
- Não mover `estado` para trás nem apagar `cancelada_em` ao ressincronizar.
- Não esquecer o `Update` manual após `expirado` — é a saída do operador sem suporte.

**Armadilhas:** P-agendamento (listener/agenda que desfaz a outra); a regressão cara da fase-6 foi sync dentro de requisição — o teste `…preserva_contexto_da_requisicao` repete a prova para o caminho novo.

### T7.5 — Rota, FormRequest, controller e Resource

**Objetivo:** o painel tem uma rota única de cancelamento que respeita papel, venue, validação e padrão de erro do módulo.

**Depende de:** T7.3, T7.4, D6, D9, D11.

**Contrato:**
- `App\Http\Requests\FiscalNote\CancelarNfceRequest::rules(): array` — `justificativa`: `required`, `string`, `min:15`, `max:255` após `prepareForValidation()` que aplica `trim` e remove `\r\n` **não** (rejeita com `regex:/^[^\r\n]+$/`); `authorize()` devolve `true` (papel pelo middleware).
- `NotasController::cancelar(FiscalNote $fiscalNote, CancelarNfceRequest $request, SolicitarCancelamentoNfceAction $action): RedirectResponse|JsonResponse` — chama `execute($fiscalNote, $request->validated('justificativa'), (string) $request->user()->id)`; `CancelamentoNfceNaoPermitidaException` ⇒ JSON `409`/`503` (`provedor_indisponivel` e `vinculo_indisponivel` ⇒ `503`/`409`) com `{codigo, message}` ou `back()->withErrors(['fiscal' => message])->with('codigo', codigo)` em Inertia; sucesso ⇒ `redirect()->route('fiscal-note.index', [], 303)` ou JSON `200 {"cancelamento_estado": …}`.
- Rota `POST /fiscal-note/notas/{fiscalNote}/cancelamento` (name `fiscal-note.notas.cancelamento`) em `routes/web/operational.php`, dentro do grupo `fiscal-note`, com `->middleware('throttle:5,1')`.
- `FiscalNoteResource`: `acoes.cancelar` e `cancelamento` conforme seção 4 (mensagem em inglês via `NotaFlowsMensagensEmissao` para `cancelamento_motivo_codigo`; `prazo_aviso_ate` = `autorizada_em + prazo_aviso_minutos`, `null` sem `autorizada_em`).
- `PaymentController::fiscalNotePayload` devolve também `cancelamento_estado` (string ou `null`).
- `DashboardController`: props sem alteração de contrato além do Resource (nenhuma coluna nova exposta além das listadas).

**Comportamento por modo:**
- HTTP: Inertia (303) e JSON (`expectsJson`) tratados no mesmo método, como `reenviar`.
- Job/CLI: N/A: sem estado compartilhado (controller sem estado).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem justificativa / < 15 / > 255 / com quebra de linha | validação | 422 | `erros.justificativa` | `NotasControllerCancelamentoTest::test_justificativa_invalida_422` (dataset) |
| usuário `waiter`/`cashier`/`kitchen` | bloqueado pelo middleware | 403 | N/A | `NotasControllerCancelamentoTest::test_papeis_sem_permissao_recebem_403` |
| usuário não autenticado | redirect ao login | 302/401 | N/A | `NotasControllerCancelamentoTest::test_guest_nao_acessa` |
| nota de outro venue | binding escopado | 404 | N/A | `NotasControllerCancelamentoTest::test_nota_de_outro_venue_404` |
| módulo `fiscal_note` inativo | bloqueio do middleware `module` | 403 (padrão do middleware) | N/A | `NotasControllerCancelamentoTest::test_modulo_inativo_bloqueia` |
| `em_contingencia` | recusa | 409 | `nota_nao_cancelavel` | `NotasControllerCancelamentoTest::test_em_contingencia_responde_409_nota_nao_cancelavel` |
| 6ª requisição no minuto | throttle | 429 | N/A | `NotasControllerCancelamentoTest::test_throttle_cinco_por_minuto` |
| provedor indisponível | mensagem estável | 503 | `provedor_indisponivel` | `NotasControllerCancelamentoTest::test_provedor_indisponivel_503` |

**Segurança e privilégio:** allow-list nominal de papéis: `owner`, `general_manager` (grupo existente). Excluídos: `waiter`, `cashier`, `kitchen`, `manager` quando existir fora da allow-list, e qualquer papel de `saas`/guest. Resposta JSON e props Inertia **nunca** trazem `cancelamento_justificativa`, `cancelamento_chave_idempotencia` nem a mensagem crua do provedor além de `motivo` (texto do problem+json já truncado).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotasControllerCancelamentoTest::test_owner_cancela_e_redireciona_303` | caminho feliz, estado `solicitado`, POST registrado | `post(route('fiscal-note.notas.cancelamento'))` | `RefreshAllDatabases`, usuário `owner` | falha se a rota sair do grupo com `role:` |
| `NotasControllerCancelamentoTest::test_general_manager_cancela` | segundo papel permitido | idem | `general_manager` | idem |
| `NotasControllerCancelamentoTest::test_papeis_sem_permissao_recebem_403` | `waiter`/`cashier`/`kitchen` ⇒ 403, nenhum POST ao provedor | idem | cada papel | falha se o middleware de papel for removido |
| `NotasControllerCancelamentoTest::test_justificativa_invalida_422` | dataset (vazia, 14, 256, `\n`) | idem | owner | falha se a FormRequest for removida |
| `NotasControllerCancelamentoTest::test_nota_de_outro_venue_404` | ruído: nota de venue B com usuário do venue A | idem | 2 venues | falha se o escopo `BelongsToVenue` do binding for removido |
| `NotasControllerCancelamentoTest::test_em_contingencia_responde_409_nota_nao_cancelavel` | JSON `{codigo, message}` | `postJson` | owner | falha se contingência for liberada |
| `NotasControllerCancelamentoTest::test_throttle_cinco_por_minuto` | 6ª ⇒ 429 | 6 posts | owner | falha se o `throttle` sair |
| `NotasControllerCancelamentoTest::test_resposta_e_props_nao_vazam_justificativa_nem_chave` | corpo JSON e props Inertia sem `cancelamento_justificativa`/`chave` | `getJson` do dashboard + `postJson` | owner | falha se `$hidden` ou o Resource expuserem |
| `FiscalNoteResourceTest::test_acao_cancelar_e_bloco_cancelamento` | `acoes.cancelar` só em `autorizada` não `solicitado`; `prazo_aviso_ate = autorizada_em + 30 min`; `prazo_aviso_vencido` com `setTestNow` | Resource | `RefreshAllDatabases` | falha se `em_contingencia` expuser a ação |
| `PaymentControllerFiscalNoteTest::test_selo_traz_cancelamento_estado` | selo na comanda mostra `solicitado`/`confirmado` | `get(route('payment.show'))` | idem | falha se o campo sair do payload |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotasControllerCancelamentoTest|FiscalNoteResourceTest|PaymentControllerFiscalNoteTest'` → ≥ 14 verdes.
- `vendor/bin/sail artisan route:list --name=fiscal-note.notas.cancelamento` → 1 rota `POST` com middleware `throttle:5,1`.

**Não fazer:**
- Não criar permissão nova nem rota fora do grupo `fiscal-note` — o papel é imposto pelo grupo (D11).
- Não usar `findOrFail` manual por id no controller — o binding escopado é a proteção entre venues.
- Não devolver `message` do provedor no JSON — só mensagens estáveis do mapa `NotaFlowsMensagensEmissao`.

**Armadilhas:** P-autorização (teste com papel de maior privilégio mascara bug — o teste de 403 roda por papel); Inertia v2 (`back()->withErrors` e `303` para POST).

### T7.6 — Painel: modal de justificativa, aviso de prazo e estado do cancelamento

**Objetivo:** o operador cancela pelo painel, vê o aviso de prazo SEFAZ e acompanha `solicitado`/`confirmado`/`recusado`/`expirado`.

**Depende de:** T7.5.

**Contrato:**
- `resources/js/Pages/FiscalNote/Index.vue`: botão "Cancel NFC-e" (`acoes.cancelar`) abre o modal de confirmação (componente existente `AppConfirmModal`, ou o padrão de modal já usado na página — reusar, não criar componente novo); textarea `justificativa` (contador 0/255, mínimo 15, sem quebra de linha), aviso fixo `"SEFAZ usually accepts NFC-e cancellation up to 30 minutes after authorization."` e, quando `cancelamento.prazo_aviso_vencido`, aviso âmbar `"The usual 30-minute window has passed; the provider may refuse the cancellation."`; envia `router.post(route('fiscal-note.notas.cancelamento', nota.id), {justificativa}, {preserveScroll: true})`; exibe `errors.justificativa` e `errors.fiscal`.
- Estado visível por nota: selo para `cancelamento.estado` (`solicitando` "Cancellation requested – confirming…", `solicitado` "Cancellation requested – waiting for confirmation", `confirmado`/`estado=cancelada` "Cancelled", `recusado` com `cancelamento.motivo`/`mensagem`, `expirado` "Cancellation not confirmed – update or try again"); botão "Update" já existente cobre `acoes.sincronizar`.
- Polling de tela: a página já usa `usePoll`; mantém ativo enquanto houver nota com `cancelamento.estado` ∈ {`solicitando`,`solicitado`} (mesma regra dos estados não-terminais).
- `resources/translations/{en,es,pt}/FiscalNotes.json`: todas as strings novas (chave = frase em inglês) com tradução; backend segue em inglês (`AGENTS.md`).
- `FiscalNotesTraducoesTest` passa a incluir os códigos novos de `NotaFlowsMensagensEmissao` e os estados de cancelamento.

**Comportamento por modo:** N/A: sem estado compartilhado (componente Vue; o estado vive no servidor).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| justificativa < 15 no cliente | botão de confirmar desabilitado; o servidor valida de novo | N/A | N/A | `FiscalNoteDashboardTest::test_props_trazem_bloco_cancelamento` (contrato de props) + `npm run build` |
| erro do servidor | mensagem traduzida no modal; modal permanece aberto | 409/422/503 | do servidor | `FiscalNotesTraducoesTest::test_todos_os_codigos_de_cancelamento_tem_traducao` |
| tradução ausente em es/pt | teste falha | N/A | N/A | `FiscalNotesTraducoesTest::test_strings_do_cancelamento_existem_nos_tres_idiomas` |

**Segurança e privilégio:** o botão só aparece com `acoes.cancelar` (conveniência de UX; a autorização real é do servidor, T7.5). Textarea sem `v-html`; texto da justificativa nunca renderizado de volta na página (não vem nas props).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalNoteDashboardTest::test_props_trazem_bloco_cancelamento` | props das notas com `acoes.cancelar`, `cancelamento.*`, sem justificativa/chave | `get(route('fiscal-note.index'))` Inertia | `RefreshAllDatabases`, owner | falha se o Resource omitir o bloco |
| `FiscalNoteDashboardTest::test_aviso_de_prazo_vencido_na_prop` | `prazo_aviso_vencido = true` após 31 min | idem + `setTestNow` | idem | falha se o cálculo usar `created_at` em vez de `autorizada_em` |
| `FiscalNotesTraducoesTest::test_strings_do_cancelamento_existem_nos_tres_idiomas` | cada chave nova existe em en/es/pt | lê os JSON | `testing` | falha se uma chave faltar em um idioma |
| `FiscalNotesTraducoesTest::test_todos_os_codigos_de_cancelamento_tem_traducao` | `CODIGOS` novos têm tradução | lê JSON e `NotaFlowsMensagensEmissao` | idem | falha se um código novo ficar sem tradução |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest|FiscalNotesTraducoesTest'` → verdes.
- `vendor/bin/sail npm run build` → exit 0.
- `grep -c "30 minutes" resources/translations/pt/FiscalNotes.json resources/translations/es/FiscalNotes.json resources/translations/en/FiscalNotes.json` → ≥ 1 por arquivo (chave do aviso presente).

**Não fazer:**
- Não bloquear o botão por prazo vencido — só aviso (D5).
- Não recarregar a lista inteira a cada tecla; o polling existente da página basta.
- Não criar componente de modal novo se `AppConfirmModal`/padrão atual da página atender.

**Armadilhas:** frontend sem teste automatizado de componente no projeto — a prova da UI é `npm run build` + testes de props + revisão visual registrada no progress file (dívida declarada D-8).

### T7.7 — Smoke em homologação, comando e documentação do contrato

**Objetivo:** existe um roteiro reproduzível para cancelar uma NFC-e real em homologação e fechar as premissas P1/D-7.

**Depende de:** T7.1–T7.6.

**Contrato:**
- Comando `php artisan notaflows:smoke-cancelamento {venue} {referencia} {--justificativa=} {--confirmar}`: dentro de `ExecutarNoContextoDoVenue`, usa a credencial delegada do venue, **só roda** quando o ambiente do emitente é `homologacao` (nota com `ambiente = homologacao`, senão exit ≠ 0 `ambiente_nao_homologacao`) e exige `--confirmar` (sem a flag, imprime o plano e sai com exit 2). Executa `SolicitarCancelamentoNfceAction` e `GET`, imprime **só** `estado`, `cancelamento_estado`, `status HTTP`, `codigo` de erro e as **chaves** (nunca valores) do `dados` da resposta; exit 0 se a nota chegou a `confirmado`, exit 1 se `recusado`/`solicitado` após 3 consultas.
- `docs/plans/notaflows/contracts/README.md`: seção "Rotas da fase-7 (cancelamento)" com a rota, `Idempotency-Key` obrigatória, a premissa P1 (resposta genérica; o `GET` decide), o código `409 nota_nao_cancelavel` do guia, a lacuna dos códigos de recusa (D-7) e como validar com o smoke.

**Comportamento por modo:** CLI: contexto do venue via `ExecutarNoContextoDoVenue` (define e restaura o anterior); sem fila.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem `--confirmar` | não chama o provedor, exit 2 | N/A | N/A | `NotaFlowsSmokeCancelamentoCommandTest::test_sem_confirmar_nao_cancela` |
| nota de `producao` | recusa, exit 1 | N/A | `ambiente_nao_homologacao` | `NotaFlowsSmokeCancelamentoCommandTest::test_recusa_producao` |
| venue/nota inexistente | exit 1 | N/A | `nota_inexistente` | `NotaFlowsSmokeCancelamentoCommandTest::test_nota_inexistente` |
| saída | sem justificativa, chave, segredo, corpo | N/A | N/A | `NotaFlowsSmokeCancelamentoCommandTest::test_saida_nao_vaza_justificativa_nem_corpo` |

**Segurança e privilégio:** comando só de operação (CLI); sem rota HTTP. Nunca imprime justificativa nem valores do `dados`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSmokeCancelamentoCommandTest::test_sem_confirmar_nao_cancela` | exit 2, zero POST | `artisan(...)` | `RefreshAllDatabases` | falha se o comando cancelar sem a flag |
| `NotaFlowsSmokeCancelamentoCommandTest::test_cancela_em_homologacao_e_confirma` | exit 0 com Fake (`POST 200`, `GET cancelada`) | `artisan(...)` | idem | falha se o comando não consultar o `GET` |
| `NotaFlowsSmokeCancelamentoCommandTest::test_recusa_producao` | exit 1 e zero POST | idem | idem | falha se faltar a checagem de ambiente |
| `NotaFlowsSmokeCancelamentoCommandTest::test_nota_inexistente` | exit 1 | idem | idem | N/A (controle é o próprio teste) |
| `NotaFlowsSmokeCancelamentoCommandTest::test_saida_nao_vaza_justificativa_nem_corpo` | saída sem texto da justificativa nem valores | idem | idem | falha se imprimir `dados` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeCancelamentoCommandTest` → 5 verdes.
- `grep -n "fase-7" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha.
- Smoke real (evidência humana, D-6): `vendor/bin/sail artisan notaflows:smoke-cancelamento <venue> <referencia> --confirmar` → exit 0 com nota em `cancelada`; registrar a saída e os códigos reais de recusa (D-7) no progress file.

**Não fazer:**
- Não rodar o smoke contra produção — cancelamento fiscal real é irreversível.
- Não gravar a saída do smoke com a justificativa no repositório.

**Armadilhas:** P1 do provedor (formato da resposta) e D-7 (códigos de recusa) só se fecham com o smoke.

## 7. Ordem de execução e dependências

```
T7.1 (cliente + contrato) ─┐
T7.2 (migration/enum/model) ┼─▶ T7.3 (action) ─▶ T7.4 (sincronização) ─▶ T7.5 (rota/controller/Resource) ─▶ T7.6 (UI) ─▶ T7.7 (smoke/docs)
```

- T7.1 e T7.2 são independentes e podem andar em paralelo.
- T7.4 depende da action (T7.3) só nos testes de ponta a ponta; o código do sincronizador pode começar após T7.2.
- T7.6 e T7.7 podem andar em paralelo depois de T7.5.

## 8. Critérios de saída

- [x] Suíte completa verde e sem regressão — verificação: `vendor/bin/sail composer qa` → exit 0, contagem ≥ contagem de partida + 60 (registrar a de partida no progress file).
- [x] Suíte NotaFlows verde — verificação: `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → 0 falhas.
- [x] Rota de cancelamento exige `Idempotency-Key` e contrato pinado conferido — verificação: `vendor/bin/sail artisan test --compact --filter='NotaFlowsContratoPinadoTest|NotaFlowsCancelamentoApiTest'` → verdes, `assertCount(13, EXIGEM_CHAVE_IDEMPOTENCIA)`.
- [x] Só `autorizada` é cancelável; `em_contingencia` recusa com `409 nota_nao_cancelavel` sem chamar o provedor — verificação: `vendor/bin/sail artisan test --compact --filter='test_estados_nao_cancelaveis_nao_chamam_o_provedor|test_em_contingencia_responde_409_nota_nao_cancelavel'` → 2 verdes.
- [x] Chave por tentativa, repetição sem duplicar, nova chave só após recusa — verificação: `vendor/bin/sail artisan test --compact --filter='test_sucesso_marca_solicitado_e_agenda_consulta|test_repeticao_mesma_justificativa_reusa_a_chave|test_recusa_definitiva_grava_recusado_e_libera_nova_chave|test_solicitado_e_idempotente_sem_http'` → 4 verdes.
- [x] HTTP fora da transação e decisão sob lock — verificação: `vendor/bin/sail artisan test --compact --filter=test_http_fora_da_transacao_e_decisao_sob_lock` → 1 verde.
- [x] Erros transitórios não liberam nova chave e recusas definitivas viram `recusado` — verificação: `vendor/bin/sail artisan test --compact --filter='test_transitorio_mantem_solicitando_e_reusa_chave|test_conflito_de_idempotencia_em_andamento|test_codigo_do_provedor_e_sanitizado'` → 3 verdes.
- [x] Cancelamento chega a `confirmado` por webhook e por polling; expira em 24 h — verificação: `vendor/bin/sail artisan test --compact --filter='test_webhook_nota_cancelada_confirma_cancelamento|test_polling_confirma_cancelamento_com_webhook_perdido|test_expira_apos_vida_maxima'` → 3 verdes.
- [x] Polling não consulta `autorizada` comum e a fase-6 não regride — verificação: `vendor/bin/sail artisan test --compact --filter='test_polling_ignora_autorizada_sem_cancelamento|SincronizarFiscalNoteActionTest|SincronizarNotasDoVenueJobTest'` → verdes.
- [x] Estado nunca regride e cancelamento externo não vira `confirmado` — verificação: `vendor/bin/sail artisan test --compact --filter='test_cancelada_nao_regride_para_autorizada|test_cancelada_externa_nao_marca_confirmado|test_confirmacao_chegando_antes_do_aceite_nao_e_rebaixada'` → 3 verdes.
- [x] Papéis, venue e validação — verificação: `vendor/bin/sail artisan test --compact --filter=NotasControllerCancelamentoTest` → ≥ 11 verdes, incluindo `test_papeis_sem_permissao_recebem_403` e `test_nota_de_outro_venue_404`.
- [x] Justificativa e chave fora de log, AuditLog, props e resposta — verificação: `vendor/bin/sail artisan test --compact --filter='test_auditoria_e_log_nao_vazam_justificativa|test_resposta_e_props_nao_vazam_justificativa_nem_chave|test_saida_nao_vaza_justificativa_nem_corpo'` → 3 verdes.
- [x] Contexto do venue restaurado no job `sync` — verificação: `vendor/bin/sail artisan test --compact --filter=SincronizarNotasDoVenueJobCancelamentoTest::test_dispatch_sincrono_preserva_contexto_da_requisicao` → 1 verde.
- [x] Migration idempotente e reversível — verificação: `vendor/bin/sail artisan test --compact --filter=MigrationsFase7Test` → 2 verdes; `vendor/bin/sail artisan migrate:status | grep -c 2027_01_01_100000` → `1`.
- [x] Aviso de prazo e estados do cancelamento nas props; front compila e traduzido — verificação: `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest|FiscalNotesTraducoesTest'` → verdes; `vendor/bin/sail npm run build` → exit 0.
- [x] **Controle negativo:** a suíte falha sem a regra de `em_contingencia`, sem a chave persistida antes do HTTP, com o HTTP dentro da transação, sem o `lockForUpdate`, sem a inclusão de `autorizada` pendente no polling, sem o `throttle`/papel da rota e sem o escopo do binding — verificação: experimentos de remoção (protocolo item 3) com `test_estados_nao_cancelaveis_nao_chamam_o_provedor`, `test_sucesso_marca_solicitado_e_agenda_consulta`, `test_http_fora_da_transacao_e_decisao_sob_lock`, `test_polling_confirma_cancelamento_com_webhook_perdido`, `test_papeis_sem_permissao_recebem_403`, `test_nota_de_outro_venue_404`, `test_throttle_cinco_por_minuto` falhando.
- [x] Formatação — verificação: `vendor/bin/sail bin pint --dirty --format agent` → sem alterações pendentes após a execução.
- [x] Documentação do contrato atualizada — verificação: `grep -n "fase-7" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha.
- [ ] **Smoke real em homologação (evidência humana, premissa externa D-6):** cancelamento de uma NFC-e autorizada chega a `cancelada` e as premissas P1/D-7 ficam registradas — verificação: saída de `vendor/bin/sail artisan notaflows:smoke-cancelamento <venue> <referencia> --confirmar` → exit 0. **Parcial (2026-12-29, Sol):** solicitação **ACEITA** — `estado: autorizada` · `cancelamento_estado: solicitado` · `status_http: 200` (confirma P1: 2xx = "pedido aceito", contrato sem `202`), chave de idempotência única, saída só com chaves/sem segredos; pré-requisito: o `GET` real levou a nota do G2 a `autorizada` (ponta a ponta). Exit 1 (o smoke exige `confirmado`). Desfecho `confirmado`/`recusado` **pendente do provedor** (prazo SEFAZ de 30 min vencido — nota autorizada há horas; a recusa deve chegar por webhook/polling, acompanhado em produção; dev não roda o scheduler). Pendência observável registrada na seção 10 (D-6/D-7).

**Definição de pronto:** todos os critérios acima marcados pela revisão com evidência (o smoke pode permanecer como pendência humana declarada), spec e índice do roadmap com `Status` atualizado só pela `venus-revisa-plano`, nenhum teste existente removido (o `assertCount(12…)` é **atualizado** para 13, não removido) e nenhuma dependência de pacote nova.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Resposta do `POST` de cancelamento é genérica e pode devolver 200 antes do evento SEFAZ (P1) | Estado só vira `confirmado` pelo `GET`; `solicitado` + polling | `test_consulta_imediata_confirma_quando_provedor_ja_cancelou`, `test_autorizada_com_cancelamento_pendente_continua_agendada` |
| Timeout após o provedor aceitar leva a cancelamento duplo | Chave e justificativa persistidas antes do HTTP; `solicitando` reusa a mesma chave; replay do provedor é sucesso | `test_repeticao_mesma_justificativa_reusa_a_chave`, `test_transitorio_mantem_solicitando_e_reusa_chave` |
| Duplo clique/concorrência | Decisão sob `lockForUpdate`; a 2ª requisição reusa a chave | `test_http_fora_da_transacao_e_decisao_sob_lock`, `test_justificativa_diferente_em_andamento_recusa` |
| Cancelamento fora do prazo (UF) | Aviso na UI; o provedor recusa; `recusado` com motivo | `test_recusa_definitiva_grava_recusado_e_libera_nova_chave`, `test_aviso_de_prazo_vencido_na_prop` |
| Evento SEFAZ rejeitado depois do aceite do provedor (não visível na API conhecida) | Expiração em 24 h (`expirado`) + `Update` manual + nova tentativa; dívida D-7 | `test_expira_apos_vida_maxima` |
| Nota autorizada nunca era re-consultada (agenda zerada) | `agendamento()` respeita cancelamento pendente; conjunto do job estendido | `test_autorizada_com_cancelamento_pendente_continua_agendada`, `test_polling_ignora_autorizada_sem_cancelamento` |
| Aumento de consultas ao provedor | Só `autorizada` com cancelamento pendente; teto 300 s; vida 24 h; ≤ `lote_notas` | `test_polling_ignora_autorizada_sem_cancelamento` |
| Justificativa com dado pessoal em log/auditoria | Só tamanho em AuditLog; coluna `$hidden`; Resource sem o campo | `test_auditoria_e_log_nao_vazam_justificativa`, `test_resposta_e_props_nao_vazam_justificativa_nem_chave` |
| Códigos de erro de recusa não documentados | `cancelamento_recusado` genérico + código bruto sanitizado; mapear após o smoke (D-7) | `test_codigo_do_provedor_e_sanitizado` |
| Mudança do contrato 2.x (a rota passa a responder 202 ou muda o corpo) | `NotaFlowsContratoPinadoTest` falha ao atualizar o YAML sem atualizar o plano | `test_cancelamento_request_tem_limites_pinados` |
| Operador cancela nota errada | Modal com número/chave da nota e aviso de irreversibilidade (strings traduzidas); auditoria com usuário | `FiscalNotesTraducoesTest::test_strings_do_cancelamento_existem_nos_tres_idiomas` |

Armadilhas do catálogo (`references/armadilhas.md`) que se aplicam: transação com HTTP dentro (T7.3), retry com corpo diferente em idempotência (T7.3), estado que regride por webhook fora de ordem (T7.4), agenda que zera estado ainda pendente (T7.4), mascaramento por papel de maior privilégio em teste de autorização (T7.5), segredo/PII em log (T7.3, T7.5), migration com `down()` vazio (T7.2).

## 10. Dívidas e pendências

| ID | Dívida / pendência | Dono / fase |
|---|---|---|
| D-1 | Cancelamento de NFe/NFS-e, CCe e inutilização | fases futuras (RD6) |
| D-2 | `codigo_motivo` (`1`,`2`,`9`) no cancelamento | fase futura, se o fiscal exigir |
| D-3 | Reemissão de NFC-e para a comanda após `cancelada` (hoje `viva()` bloqueia) | decisão de produto, fase futura |
| D-4 | Notificação ativa (e-mail/push) de cancelamento recusado/expirado | fase futura |
| D-5 | Efeitos financeiros do cancelamento fiscal (estorno do pagamento/pedido) | fora do escopo fiscal; decisão de produto |
| D-6 | Smoke real em homologação — **parcial (2026-12-29):** solicitação aceita (`status_http: 200` → `cancelamento_estado: solicitado`, chave de idempotência única, saída sem segredos); desfecho `confirmado`/`recusado` pendente do provedor (prazo SEFAZ de 30 min vencido) | operação / G3 (polling agendado acompanha em produção) |
| D-7 | Códigos reais de recusa do `POST` (prazo, evento já registrado) e confirmação de P1 (formato da resposta, `eventos[]` do `GET`). **P1 confirmada no smoke:** `POST` responde **200** (sem `202`) = pedido aceito; código real de recusa por prazo SEFAZ **ainda pendente** — chega por webhook/polling após o desfecho do provedor | smoke T7.7; atualizar `NotaFlowsMensagensEmissao` e o `contracts/README.md` quando a recusa real chegar |
| D-8 | Sem teste automatizado de componente Vue no projeto: a prova da UI é build + props + revisão visual | dívida geral do front |
| D-9 | Regra só documentada: "não logar a justificativa" é imposta por testes de log/AuditLog (T7.3/T7.5), não por análise estática | aceita (cobertura por teste) |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato (arquivo/classe) | Teste | Evidência |
|---|---|---|---|---|
| Cliente tipado `POST /v1/nfce/{ref}/cancelamento` com chave obrigatória | T7.1 | `NotaFlowsCancelamentoApi::cancelar` | `NotaFlowsCancelamentoApiTest::test_envia_post_com_chave_e_corpo_minimo` | ✓ verde (2026-12-29) |
| Validação local de principal, referência, justificativa e chave sem HTTP | T7.1 | `NotaFlowsCancelamentoApi` | `NotaFlowsCancelamentoApiTest::test_recusa_justificativa_fora_do_contrato_sem_http`, `test_recusa_chave_invalida_sem_http`, `test_recusa_principal_revendedor_sem_http`, `test_recusa_referencia_invalida_sem_http` | ✓ verde (2026-12-29) |
| Replay `200` tolerado | T7.1 | `NotaFlowsCancelamentoApi` | `NotaFlowsCancelamentoApiTest::test_replay_200_e_sucesso` | ✓ verde (2026-12-29) |
| Rota registrada como exigente de `Idempotency-Key` e conferida no YAML pinado | T7.1 | `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` | `NotaFlowsContratoPinadoTest::test_rotas_com_chave_idempotencia_cobrem_cancelamento`, `test_cancelamento_request_tem_limites_pinados` | ✓ verde (2026-12-29) |
| Colunas de cancelamento idempotentes e reversíveis | T7.2 | migration `2027_01_01_100000_add_cancelamento_to_fiscal_notes_table` | `MigrationsFase7Test::test_migration_e_idempotente`, `MigrationsFase7Test::test_down_reverte` | ✓ verde (2026-12-29) |
| Estados do cancelamento em enum próprio | T7.2 | `FiscalNoteCancelamentoEstado` | `FiscalNoteCancelamentoEstadoTest::test_pendente_e_nova_tentativa` | ✓ verde (2026-12-29) |
| Só `autorizada` é cancelável | T7.2, T7.3 | `FiscalNoteEstado::podeCancelar` | `FiscalNoteEstadoTest::test_pode_cancelar_so_autorizada`, `SolicitarCancelamentoNfceActionTest::test_estados_nao_cancelaveis_nao_chamam_o_provedor` | ✓ verde (2026-12-29) |
| Justificativa/chave fora de `$fillable` e ocultas | T7.2 | `FiscalNote` | `FiscalNoteModelTest::test_cancelamento_fora_do_fillable_e_hidden` | ✓ verde (2026-12-29) |
| Atualização manual com cancelamento pendente | T7.2, T7.4 | `FiscalNote::podeSincronizarManual` | `FiscalNoteModelTest::test_pode_sincronizar_manual_com_cancelamento_pendente`, `SincronizarFiscalNoteManualActionTest::test_manual_permitido_com_cancelamento_pendente_ou_expirado` | ✓ verde (2026-12-29) |
| Cancelar com chave por tentativa persistida antes do HTTP | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_sucesso_marca_solicitado_e_agenda_consulta` | ✓ verde (2026-12-29) |
| HTTP fora da transação, decisão sob lock | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_http_fora_da_transacao_e_decisao_sob_lock` | ✓ verde (2026-12-29) |
| `em_contingencia`/outros estados ⇒ `409 nota_nao_cancelavel`; `cancelada` ⇒ `nota_ja_cancelada` | T7.3, T7.5 | `SolicitarCancelamentoNfceAction`, `NotasController::cancelar` | `SolicitarCancelamentoNfceActionTest::test_cancelada_recusa_sem_http`, `test_sem_referencia_recusa`, `NotasControllerCancelamentoTest::test_em_contingencia_responde_409_nota_nao_cancelavel` | ✓ verde (2026-12-29) |
| Replay/duplo clique sem cancelamento duplo | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_solicitado_e_idempotente_sem_http`, `test_repeticao_mesma_justificativa_reusa_a_chave`, `test_justificativa_diferente_em_andamento_recusa` | ✓ verde (2026-12-29) |
| Recusa definitiva libera nova chave; transitório não | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_recusa_definitiva_grava_recusado_e_libera_nova_chave`, `test_transitorio_mantem_solicitando_e_reusa_chave`, `test_conflito_de_idempotencia_em_andamento`, `test_vinculo_indisponivel_nao_deixa_solicitando`, `test_codigo_do_provedor_e_sanitizado` | ✓ verde (2026-12-29) |
| Confirmação via `GET`, nunca via corpo do POST; consulta imediata tolerante | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_consulta_imediata_confirma_quando_provedor_ja_cancelou`, `test_falha_da_consulta_imediata_nao_desfaz_o_aceite`, `test_confirmacao_chegando_antes_do_aceite_nao_e_rebaixada` | ✓ verde (2026-12-29) |
| Isolamento entre venues na action | T7.3 | `SolicitarCancelamentoNfceAction` | `SolicitarCancelamentoNfceActionTest::test_nota_de_outro_venue_recusa` | ✓ verde (2026-12-29) |
| Justificativa fora de log/AuditLog; auditoria registrada | T7.3 | `AuditLogger`, `Log` | `SolicitarCancelamentoNfceActionTest::test_auditoria_e_log_nao_vazam_justificativa` | ✓ verde (2026-12-29) |
| Allow-list de códigos de erro de cancelamento | T7.3 | `CancelamentoNfceNaoPermitidaException`, `NotaFlowsMensagensEmissao` | `CancelamentoNfceNaoPermitidaExceptionTest::test_codigo_fora_da_lista_lanca` | ✓ verde (2026-12-29) |
| `confirmado` por `GET cancelada`, sem regressão | T7.4 | `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_confirma_cancelamento_solicitado`, `test_cancelada_nao_regride_para_autorizada` | ✓ verde (2026-12-29) |
| Cancelamento externo não marca `confirmado` | T7.4 | `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionCancelamentoTest::test_cancelada_externa_nao_marca_confirmado` | ✓ verde (2026-12-29) |
| Polling cobre `autorizada` com cancelamento pendente e só ela | T7.4 | `SincronizarNotasDoVenueJob`, `agendamento()` | `SincronizarFiscalNoteActionCancelamentoTest::test_autorizada_com_cancelamento_pendente_continua_agendada`, `SincronizarNotasDoVenueJobCancelamentoTest::test_polling_confirma_cancelamento_com_webhook_perdido`, `test_polling_ignora_autorizada_sem_cancelamento` | ✓ verde (2026-12-29) |
| Expiração em 24 h | T7.4 | `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionCancelamentoTest::test_expira_apos_vida_maxima` | ✓ verde (2026-12-29) |
| Webhook `nota.cancelada` leva a `confirmado`; dedup | T7.4 | rota pública + `ProcessarWebhookNotaFlowsJob` (sem mudança) | `NotaFlowsWebhookCancelamentoPontaAPontaTest::test_webhook_nota_cancelada_confirma_cancelamento`, `test_evento_duplicado_nao_reaplica` | ✓ verde (2026-12-29) |
| Contexto do venue restaurado no job `sync` | T7.4 | `SincronizarNotasDoVenueJob` | `SincronizarNotasDoVenueJobCancelamentoTest::test_dispatch_sincrono_preserva_contexto_da_requisicao` | ✓ verde (2026-12-29) |
| `--reindexar` resgata cancelamento pendente | T7.4 | `NotaFlowsNotasSincronizarCommand` | `NotaFlowsNotasSincronizarCommandTest::test_reindexar_resgata_autorizada_com_cancelamento_pendente` | ✓ verde (2026-12-29) |
| Rota restrita a owner/general_manager, escopo de venue, validação e throttle | T7.5 | `routes/web/operational.php`, `CancelarNfceRequest`, `NotasController::cancelar` | `NotasControllerCancelamentoTest::test_owner_cancela_e_redireciona_303`, `test_general_manager_cancela`, `test_papeis_sem_permissao_recebem_403`, `test_justificativa_invalida_422`, `test_nota_de_outro_venue_404`, `test_throttle_cinco_por_minuto` | ✓ verde (2026-12-29) |
| Erros de provedor com mensagem estável | T7.5 | `NotasController::cancelar` | `NotasControllerCancelamentoTest::test_provedor_indisponivel_503` | ✓ verde (2026-12-29) |
| Props/resposta sem justificativa nem chave | T7.5 | `FiscalNoteResource` | `NotasControllerCancelamentoTest::test_resposta_e_props_nao_vazam_justificativa_nem_chave` | ✓ verde (2026-12-29) |
| Ação e bloco de cancelamento no Resource, com aviso de prazo | T7.5, T7.6 | `FiscalNoteResource` | `FiscalNoteResourceTest::test_acao_cancelar_e_bloco_cancelamento`, `FiscalNoteDashboardTest::test_props_trazem_bloco_cancelamento`, `test_aviso_de_prazo_vencido_na_prop` | ✓ verde (2026-12-29) |
| Estado do cancelamento visível na comanda | T7.5 | `PaymentController::fiscalNotePayload` | `PaymentControllerFiscalNoteTest::test_selo_traz_cancelamento_estado` | ✓ verde (2026-12-29) |
| Painel traduzido (en/es/pt) | T7.6 | `FiscalNote/Index.vue`, `FiscalNotes.json` | `FiscalNotesTraducoesTest::test_strings_do_cancelamento_existem_nos_tres_idiomas`, `test_todos_os_codigos_de_cancelamento_tem_traducao` | ✓ verde (2026-12-29) |
| Smoke reproduzível, só homologação, sem vazar dados | T7.7 | `notaflows:smoke-cancelamento` | `NotaFlowsSmokeCancelamentoCommandTest::test_sem_confirmar_nao_cancela`, `test_cancela_em_homologacao_e_confirma`, `test_recusa_producao`, `test_nota_inexistente`, `test_saida_nao_vaza_justificativa_nem_corpo` | ✓ verde (2026-12-29) |
| Contrato documentado (P1, D-7) | T7.7 | `contracts/README.md` | `grep -n "fase-7" docs/plans/notaflows/contracts/README.md` (comando do critério de saída) | ✓ verde (2026-12-29) |

## 12. Protocolo de revisão

1. `vendor/bin/sail composer qa` verde, com contagem ≥ contagem de partida + 60; `vendor/bin/sail npm run build` exit 0.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nomes conferidos com `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-7-cancelamento-nfce.md --nivel grande --testes`).
3. Experimentos de remoção (a suíte precisa falhar em cada um e voltar a passar ao restaurar): (a) liberar `EmContingencia` em `podeCancelar`; (b) gravar a chave só depois do HTTP; (c) mover o HTTP para dentro da transação; (d) remover o `lockForUpdate` da decisão; (e) remover `autorizada` pendente da query do polling; (f) fazer o `agendamento()` zerar a agenda de `Autorizada`; (g) remover o rank monotônico para aceitar `autorizada` depois de `cancelada`; (h) remover o middleware de papel ou o `throttle` da rota; (i) trocar o binding escopado por `findOrFail` global; (j) incluir a justificativa no payload do AuditLog.
4. Cada célula da matriz de modos de execução tem teste pelo caminho real (rota HTTP autenticada, rota pública assinada, job na fila `sync` dentro de requisição, comando artisan).
5. Smoke real (D-6): aceito só com evidência humana (saída de `notaflows:smoke-cancelamento`, confirmação de P1 e dos códigos de recusa); sem ela a fase fica com a pendência declarada.
6. Os critérios de saída são marcados somente com evidência; o status do plano muda só aqui (`venus-revisa-plano`).
