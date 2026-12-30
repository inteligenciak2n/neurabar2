# fase-6 — Sincronização por webhook (status, XML, PDF) (plano detalhado)

> **Status: Implementada** (2026-12-29, revisão da fase) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 11). Revisão: [fase-6-sincronizacao-webhook-code-review.md](fase-6-sincronizacao-webhook-code-review.md).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md). Depende de: fase-1, fase-2, fase-3, fase-4, fase-5 e fase-9 (todas implementadas e integradas ao épico). Decisões herdadas: RD7, RD10, RD11, RD14, RD16, RD17. Base normativa: [fase-2](fase-2-provisionamento-ponta-a-ponta.md) (vínculo saas, credencial delegada, lock por venue), [fase-5](fase-5-emissao-nfce.md) (`FiscalNote`, `EmitirNfceAction`, `ExecutarNoContextoDoVenue`), [fase-9](fase-9-transferencia-organizacao-existente.md) (D6 e dívida D-5: esta fase habilita `webhook_url`), `AGENTS.md` (conexão `saas`, `DB::connection(...)->transaction`, i18n 100% frontend, backend em inglês), guias públicos `/docs/guias/webhooks`, `/docs/guias/emissao-nfe` §Consulta e download, `/docs/changelog` 2026-12-23 (webhook de transferência), contratos pinados `contracts/v1.yaml` 2.0.0 e `v1-revendedor.yaml` 2.1.0.

## 1. Objetivo e fora de escopo

**Objetivo.** Fechar o ciclo de vida da NFC-e dentro do Neurabar: (1) cada organização NotaFlows (vínculo) registra, via credencial delegada (`webhooks:gerir`), um webhook apontando para o host público único do Neurabar, com segredo HMAC por organização guardado criptografado; (2) um **receptor público** valida a assinatura HMAC, deduplica a entrega at-least-once e enfileira o processamento; (3) um job reconsulta a nota (`GET /v1/nfce/{referencia}`, fonte autoritativa) e leva a `FiscalNote` ao estado terminal (`autorizada`/`rejeitada`/`denegada`/`cancelada`/`erro`) ou mantém `em_contingencia`/`indeterminada` não-terminais; (4) um **polling de reconciliação** com backoff recupera eventos perdidos; (5) o operador baixa **XML e PDF** pelo Neurabar (proxy sob demanda); (6) `certificado.vencendo` vira alerta no painel do venue; (7) o receptor passa a aceitar `transferencia.concluida`/`recusada`, e o POST de transferência da fase-9 passa a enviar `webhook_url` e a guardar o segredo devolvido uma única vez (fecha a dívida D-5 da fase-9 e o ponto de extensão de RD17).

**Fora de escopo (com a fase/dívida que absorve):**

| Item excluído | Motivo / destino |
|---|---|
| Cancelamento de NFC-e (`POST /v1/nfce/{referencia}/cancelamento`) | fase-7. Esta fase só **recebe** `nota.cancelada` (inclusive cancelamento feito fora do Neurabar) e mostra o estado `cancelada`. |
| Evento `evento.registrado` (CCe/inutilização) | Fora do MLP (RD6); não é assinado no registro do webhook. Dívida D-1. |
| Persistir XML/PDF no Neurabar | D6: proxy sob demanda; a NotaFlows é a guarda fiscal. Dívida D-9 se o produto exigir cópia local. |
| Notificação ativa por e-mail/push de rejeição, falha de webhook ou certificado | Sinalização é no painel; notificação ativa é dívida D-2. |
| Reemissão após `denegada`/`erro` | D8: só `rejeitada` reemite; os outros exigem decisão fiscal (dívida D-3). |
| Rotação do segredo de webhook | A NotaFlows não oferece rotação ("não há rotação nesta fase"); a recuperação é desativar e recriar (D3). |
| Reativação do webhook remoto desativado | A reativação manual é do titular (changelog 2026-12-23); o Neurabar recria (D3). |
| Cancelamento de pedido de transferência pela UI (D-1 da fase-9) | Continua fora; esta fase só habilita o webhook de resultado (D-5 da fase-9). |
| Smoke real com URL pública | Exige host público e allowlist (premissa externa, roadmap §10); T6.11 entrega o comando e o roteiro, a evidência é humana (D-6). |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| `FiscalNote` (operacional) termina em `pendente` com `referencia`/`ambiente`/`status_provedor`; sem estados do provedor, sem chave de acesso, sem motivo SEFAZ | Existe; `terminalNestaFase()` trata `pendente` como terminal | `app/Models/Fiscal/FiscalNote.php`, `app/Enums/FiscalNoteEstado.php`, `database/migrations/operational/2026_12_30_100000_create_fiscal_notes_table.php` |
| `terminalNestaFase()` é testado como `true` para `Pendente` | Teste existente que esta fase altera | `tests/Feature/NotaFlows/FiscalNoteModelTest.php:107-110` |
| `ReemitirNfceAction` recusa quando alguma nota da comanda tem `referencia`; `viva()` bloqueia nova emissão | Existe; dívida D-3 da fase-5 delega a reemissão após rejeição à fase-6 | `app/Actions/NotaFlows/ReemitirNfceAction.php:57-65`, `docs/plans/notaflows/fase-5-emissao-nfce.md` §10 D-3 |
| `EmitirNfceAction` grava `referencia`+`Pendente` só após o `POST /v1/nfce` 202 (corrida possível com webhook rápido) | Existe | `app/Actions/NotaFlows/EmitirNfceAction.php:187-196` |
| Vínculo `NotaFlowsOrganizacao` (saas): `credencial_secret` criptografado (`encrypted`), `$hidden`, `limparCredencialLocal()`; **sem** colunas de webhook | Existe | `app/Models/NotaFlowsOrganizacao.php`, migration `2026_12_22_000000_create_notaflows_organizacoes_table.php` |
| `NotaFlowsTransferencia` (saas): sem `webhook_url`/segredo; `IniciarTransferenciaNotaFlowsAction::criarPedido` cria a linha e `NotaFlowsTransferenciasApi::solicitar` envia só `documento` e `escopos` e **descarta** `segredo_assinatura` | Existe (D6 da fase-9) | `app/Services/NotaFlows/NotaFlowsTransferenciasApi.php:13-45`, `app/Actions/NotaFlows/IniciarTransferenciaNotaFlowsAction.php` |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` já contém `/v1/webhooks` | Existe; o `POST /v1/webhooks/{ref}/desativar` **não** exige chave | `app/Services/NotaFlows/NotaFlowsRotas.php:16-29` |
| `NotaFlowsContract::enviar(...)` devolve `NotaFlowsResposta` JSON; **não há** método para corpo binário (XML/PDF) | Existe; download exige novo método no contrato e no Fake | `app/Contracts/NotaFlows/NotaFlowsContract.php`, `app/Services/NotaFlows/NotaFlowsResposta.php` |
| Contrato pinado `v1.yaml` 2.0.0: `POST /v1/webhooks` (`url`, `eventos`; 201 com `segredo_assinatura` 1×; replay 200 `segredo_disponivel:false`; 409 `webhook_ja_existe`; 422 `webhook_dominio_nao_permitido`), `GET /v1/webhooks`, `POST /v1/webhooks/{referencia}/desativar|reativar|testar`, `GET /v1/{tipo}/{referencia}` (schema `Nota` com `estado`, `chave_acesso`, `numero`, `protocolo`, `motivo`, `codigo_status`, `autorizada_em`, `cancelada_em`, `documentos.{xml,pdf}`), `GET /v1/{tipo}/{referencia}/xml\|pdf` (200 binário `application/xml`/`application/pdf`, escopo `notas:consultar`) | Existe | `grep -n "webhooks\|/xml\|/pdf" docs/plans/notaflows/contracts/v1.yaml` |
| **O corpo do evento entregue não está especificado** no contrato nem no guia (só: HMAC `t.corpo`, dedup por `referencia`, at-least-once, 410 expira sem retry, backoff) | Lacuna de evidência → premissa P1 (D5) validada no smoke (T6.11) | `/docs/guias/webhooks`, `contracts/v1.yaml` (sem schema de entrega) |
| Download: o guia diz "URL assinada de curta duração" mas o contrato descreve **200 binário** direto no `GET .../xml\|pdf` | Ambiguidade → D6 (cliente segue redirect https sem repassar `Authorization`); fechada no smoke | `/docs/guias/emissao-nfe` §Consulta e download vs `contracts/v1.yaml:5216-5360` |
| Padrão de webhook público existente: rota em `routes/api.php`, `throttle:300,1`, tabela `GatewayWebhookEvent` (saas) + `ProcessGatewayWebhookJob` + varredor `SweepStaleGatewayWebhookEventsJob` | Existe; **token por header**, não HMAC | `routes/api.php:54-57`, `app/Http/Controllers/Api/PaymentWebhookController.php`, `app/Jobs/Subscription/ProcessGatewayWebhookJob.php` |
| `ExecutarNoContextoDoVenue::executar(Venue, Closure)` define e **restaura** `tenant`/`operational_connection`/`operational_is_dedicated` | Existe | `app/Support/NotaFlows/ExecutarNoContextoDoVenue.php` |
| Agendamentos NotaFlows: `notaflows:reconciliar` (06:00), `transferencias:acompanhar` (5 min), `retomar-emissoes` (5 min), todos `onOneServer()->withoutOverlapping()` | Existe | `routes/console.php:31-33` |
| `VenueFiscalSettings` guarda `certificado_valido_ate` (date) e `certificado_referencia`; sem campo de alerta | Existe | `app/Models/Settings/VenueFiscalSettings.php`, migration `2026_12_22_100000_create_venue_fiscal_settings_table.php` |
| Painel `FiscalNote/Index.vue` + `FiscalNoteResource` + `DashboardController` (contagens por `FiscalNoteEstado::cases()`); rotas em `routes/web/operational.php:184-188` com `module:fiscal_note` + `role:owner,general_manager` | Existe | arquivos citados |
| `config/notaflows.php` sem bloco `webhook`/`sincronizacao` | Inexistente | `config/notaflows.php` |
| Dívidas herdadas | D-3 fase-5 (reemissão após rejeição), D-5 e ponto de extensão RD17 da fase-9; sem pendência bloqueante nas revisões 1–5 e 9 | `docs/plans/notaflows/fase-*-code-review.md` |
| Suíte NotaFlows de partida | **Registrar** na implementação: `vendor/bin/sail composer qa` e `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` antes de começar (contagem de partida no progress file) | comando (executado na implementação) |

Mascaramento a evitar: (a) a fila de teste é `sync` — o receptor despacha o job **dentro** da requisição (modo "job sync dentro de requisição"), enquanto em produção é worker; ambos têm teste (seção 5); (b) o `FakeNotaFlowsClient` não valida HMAC nem assinatura de URL: os testes de HMAC usam o `POST` real ao receptor com assinatura calculada no teste (`hash_hmac`), nunca uma peça interna; (c) lock real (`Cache::lock`) e `Schedule` precisam de teste dedicado — o store `array` do teste não prova exclusão entre processos, então o teste usa duas aquisições no mesmo store e prova a recusa.

## 3. Decisões

| ID | Decisão | Opções consideradas | Escolha e motivo | Consequência |
|---|---|---|---|---|
| D1 (RD7, RD10) | **Roteamento por URL por vínculo.** O webhook de cada organização é registrado com `url = {NOTA_FLOWS_WEBHOOK_BASE_URL}/api/notaflows/webhooks/vinculos/{vinculo_id}`; o transferência usa `.../transferencias/{transferencia_id}`. O segredo HMAC de **aquela** linha valida a entrega | (a) um único URL e achar a org pelo corpo; (b) tentar todos os segredos; (c) URL por vínculo | (c). O formato do corpo não é especificado (P1) e (b) é O(N) e vaza timing. Com o id na URL a verificação é O(1), fail-closed e independente do corpo. Continua um **host único** (allowlist por host, roadmap §7) | `vinculo_id`/`transferencia_id` são UUID (formato validado na rota); desconhecido, sem segredo ou assinatura inválida ⇒ a **mesma** resposta 401 (não revela existência) |
| D2 (RD10) | Segredo de webhook **no vínculo** (saas), coluna `webhook_segredo` com cast `encrypted`, `$hidden`; segredo de transferência na linha da transferência | tabela separada | Mesmo padrão de `credencial_secret` (D8 da fase-2); lido só pelo receptor e pelo registrador, nunca serializado | Nenhum log/resposta/Inertia/AuditLog recebe o segredo (teste de vazamento) |
| D3 (RD7) | **Registro idempotente e recuperação por recriação.** `Idempotency-Key = neurabar:webhook:{vinculo_id}:{webhook_tentativa}`; corpo `{url, eventos}` com os 7 eventos da D4; 201 ⇒ grava `webhook_referencia` + segredo + `webhook_estado = ativo` num único update; replay 200 sem segredo local ⇒ `webhook_estado = recriar`, `webhook_tentativa + 1`, tenta `POST /v1/webhooks/{ref}/desativar` do remoto e refaz **uma vez**; webhook remoto ausente/`desativado` na verificação diária ⇒ `recriar`. **Nunca** `reativar` (a URL pode ter sido revisada por outro representante após transferência) | reativar o webhook desativado; rotacionar (não existe) | Recriar é o único caminho oficial ("perdeu o segredo → desativa e cria outro") e também cobre a org transferida (D-5 da fase-9) | Estados do webhook no vínculo (D2 da seção 4): `ausente`, `ativo`, `recriar`, `bloqueado_allowlist`, `falhou` |
| D4 (RD7, roadmap §8) | Eventos assinados: `nota.autorizada`, `nota.rejeitada`, `nota.denegada`, `nota.cancelada`, `nota.erro`, `nota.em_contingencia`, `certificado.vencendo` (lista em `config('notaflows.webhook.eventos')`). **Sem** `evento.registrado` | incluir `evento.registrado` | Fora do MLP (RD6); evento não tratado só geraria ruído | Evento fora da lista que chegue mesmo assim vira `ignorado` com 202 (D5) |
| D5 | **O webhook é gatilho; a verdade é o `GET`.** O job de `nota.*` ignora o conteúdo de estado do corpo: extrai só `referencia` e consulta `GET /v1/nfce/{referencia}` com a credencial delegada. Premissa P1 (corpo): JSON objeto; `referencia` em `referencia` ou `dados.referencia` (UUID); nome do evento em `evento`, `tipo` ou `event` (primeiro presente) com formato `^[a-z_]+(\.[a-z_]+)?$`. Sem `referencia` válida ⇒ evento `ignorado` (`corpo_sem_referencia`), 202. Evento desconhecido com `referencia` ⇒ tratado como gatilho de consulta | confiar no estado do corpo | Elimina dependência de campos não documentados e a corrupção por entrega fora de ordem; o custo é 1 GET por evento (≤ 1 por nota por transição) | P1 é validada pelo `POST /v1/webhooks/{ref}/testar` no smoke (T6.11); se o corpo real divergir, só o extrator (`ExtratorEventoWebhook`) muda |
| D6 (RD7, roadmap §8) | **Download = proxy sob demanda, sem persistência.** `GET /fiscal-note/notas/{fiscalNote}/xml\|pdf` baixa da NotaFlows com a credencial delegada (`notas:consultar`) e devolve ao operador com `Content-Disposition: attachment`. O cliente HTTP segue **no máximo 2 redirects https** e **não reenvia `Authorization` a outro host** (URL assinada); resposta ≤ 5 MiB; `Content-Type` do provedor precisa ser `application/xml`/`text/xml` (XML) ou `application/pdf` (PDF) | (a) baixar e armazenar no Neurabar; (b) devolver a URL assinada ao navegador | (b) expõe URL que contorna escopo/venue e expira em segundos; (a) cria guarda fiscal duplicada, retenção de 5 anos e armazenamento por venue (fora do MLP). Proxy mantém autorização por venue/papel e zero armazenamento | Cada download faz 1 requisição ao provedor (throttle 30/min por usuário). Disponibilidade depende da NotaFlows (503 amigável). Dívida D-9 para cópia local |
| D7 (RD14) | **Estados novos da `FiscalNote`** (value = texto do provedor quando existe): `autorizada`, `rejeitada`, `denegada`, `cancelada`, `erro`, `em_contingencia`, `indeterminada`. Mapeamento do provedor: `pendente`/`em_processamento` ⇒ `pendente` (valor bruto em `status_provedor`); `autorizada`⇒`autorizada`; `rejeitada`⇒`rejeitada`; `denegada`⇒`denegada`; `cancelada`⇒`cancelada`; `erro`⇒`erro`; `em_contingencia`⇒`em_contingencia`; `indeterminada`⇒`indeterminada`; **qualquer outro valor ⇒ não altera o estado** e grava `sincronizacao_erro_codigo = estado_provedor_desconhecido` (fail-closed) | mapear desconhecido para `pendente` | Valor novo do provedor não pode virar "pendente" silencioso (nem "autorizada") | Enum `FiscalNoteEstado` ganha 7 cases; `Recusada` (recusa local antes de enviar) e `Falhou` (falha de envio) permanecem distintos de `rejeitada`/`erro` (decisão do provedor) |
| D8 | **Transições monotônicas.** Rank: `pendente`=1 < `em_contingencia`=2 < `indeterminada`=3 < {`autorizada`,`rejeitada`,`denegada`,`erro`}=4 < `cancelada`=5. Aplica-se só rank maior; mesmo estado = no-op (atualiza campos); rank 4 → outro rank 4 **não** aplica (conflito: `Log::critical('notaflows.sincronizacao.conflito_terminal')`, mantém o estado local); `autorizada`→`cancelada` aplica. Reemissão: só `rejeitada` (e `recusada`/`bloqueada` como hoje) pode reemitir; `viva()` passa a ser `true` para todos os estados de nota com `referencia` exceto `rejeitada` (bloqueia nova emissão da comanda) | permitir regressão (confiar na última entrega); reemitir `erro`/`denegada` | Entrega fora de ordem e polling concorrente não podem regredir uma nota autorizada; `erro`/`denegada` são decisões fiscais que o operador resolve (dívida D-3) | Aplicação sempre sob `lockForUpdate` na linha da nota |
| D9 (RD7) | **Polling de reconciliação** em 2 níveis para não varrer todos os bancos de venue a cada tick: coluna saas `notaflows_organizacoes.proxima_sincronizacao_em` (dica = mínimo das notas devidas do venue) + coluna operacional `fiscal_notes.proxima_sincronizacao_em`. Comando `notaflows:notas:sincronizar` (a cada minuto, `onOneServer`, `withoutOverlapping`) seleciona ≤ `lote_venues` (20) vínculos `ativo` com dica vencida e despacha 1 `SincronizarNotasDoVenueJob` por venue; o job consulta ≤ `lote_notas` (15) notas devidas. Intervalo = `min(intervalo_base × 2^tentativas_sync, teto)`; `intervalo_base` 60 s; primeira consulta `enviada_em + 120 s`; teto 300 s sem webhook `ativo`, 3600 s com webhook `ativo`, `em_contingencia` 1800 s, `indeterminada` 3600 s; `tentativas_sync` zera na mudança de estado; vida máxima 7 dias (`sincronizacao_expirada_em`, contingência EPEC = 168 h do guia) | polling por nota em job com `release`; varrer todos os venues | Orçamento ≤ 15 GET/venue/min, abaixo do limite por credencial; custo de scan = 1 consulta saas indexada. 429/5xx/conexão ⇒ para o venue no tick e agenda `min(60×2^falhas, 3600)` | Nota sem `proxima_sincronizacao_em` e não-terminal é "órfã": coberta por T6.7 (`notaflows:notas:sincronizar --reindexar`) |
| D10 (RD17) | **Transferência com webhook.** A partir desta fase `criarPedido` grava `webhook_habilitado = true` quando `config('notaflows.webhook.base_url')` está definido (pedidos antigos ficam `false` e seguem só no polling — o corpo do re-POST com a mesma chave não pode mudar, senão `409 chave_idempotencia_reutilizada`). O POST envia `webhook_url` (`.../transferencias/{id}`) só quando `webhook_habilitado`. O `segredo_assinatura` do **202 inicial** é gravado criptografado em `notaflows_transferencias.webhook_segredo` no mesmo update de `persistirAceite`; replay (`segredo_disponivel:false`) com segredo local nulo ⇒ continua sem segredo (polling cobre; nunca erro). `503 webhooks_chave_ausente` do provedor ⇒ falha transitória existente (backoff do pedido) | enviar `webhook_url` em todos os pedidos; fail-soft removendo `webhook_url` no 503 | Corpo estável por chave (D5 da fase-9). Fail-soft no 503 mudaria o corpo | O evento `transferencia.*` só **acelera** o polling (D5: o GET decide); o polling da fase-9 permanece como reconciliação |
| D11 (RD14) | **`certificado.vencendo` ⇒ alerta, sem renovar.** O job grava `venue_fiscal_settings.certificado_alerta_vencimento_em = now()` e, se o corpo trouxer `dados.valido_ate` (`Y-m-d`), atualiza `certificado_valido_ate`. Envio bem-sucedido de novo certificado (`EnviarCertificadoNotaFlowsAction`) restaura `certificado_alerta_vencimento_em = null`. O painel mostra banner enquanto o campo for não-nulo | atualizar via `GET /v1/certificados` | A renovação é fora do MLP (roadmap §3); o alerta basta e não depende de campo desconhecido | Banner em `FiscalNote/Index` e na aba fiscal de Settings |
| D12 | **Receptor: resposta e limites.** `POST` apenas; corpo cru lido uma vez (`$request->getContent()`), ≤ 262144 bytes (413); assinatura `t=<unix>,v1=<hex>` com `hash_equals` sobre `hash_hmac('sha256', t.'.'.corpo, segredo)`; janela ±300 s; `v1` pode repetir (aceita se algum bater); JSON inválido com assinatura válida ⇒ 400 `corpo_invalido` (o provedor reenvia); persistido ⇒ 202; duplicado ⇒ 200 `duplicado:true`; falha de banco ⇒ 503 (o provedor reenvia). `throttle:notaflows-webhook` 600/min por `{rota+IP}` | `throttle:300,1` fixo do webhook de pagamento | O egress da NotaFlows é poucos IPs com volume por org; chave por vínculo evita que uma org ruidosa bloqueie as outras | `RateLimiter::for('notaflows-webhook')` em `AppServiceProvider::boot()` |
| D13 | **Dedup durável**: `dedup_hash = sha256(origem_tipo|origem_id|evento|referencia)`, `unique(dedup_hash)` em `notaflows_webhook_eventos` (saas). Insert primeiro; violação de unicidade ⇒ duplicado. O corpo **não** é persistido (só `evento`, `referencia`, `dados_minimos` = `{valido_ate}` quando existir) | persistir o corpo | Minimiza dado fiscal/PII retido; o job reconsulta o provedor | Varredor reprocessa linhas `recebido` há > 120 s (dispatch perdido) |
| D14 | **Corrida webhook × `EmitirNfceAction`**: nota com a `referencia` ainda não encontrada ⇒ o job faz `release` (30, 60, 120, 300 s, no máximo 4 vezes) e então marca o evento `ignorado` (`nota_desconhecida`, `Log::warning`) — o polling não ajuda (a nota local nem tem `referencia`). Se depois a nota ganhar a `referencia`, a dica de polling criada pela `EmitirNfceAction` (T6.5) consulta o estado atual | confiar no webhook sozinho | O estado final nunca se perde porque o GET reflete o estado corrente | Teste de corrida em T6.6 |

Perguntas ao usuário: **nenhuma bloqueante**. Pontos a **confirmar** na revisão do plano: (1) D6 proxy sob demanda sem persistência de XML/PDF; (2) D8 reemitir só após `rejeitada`; (3) D5 o corpo do evento é só gatilho (premissa P1 validada no smoke); (4) D1 URL por vínculo (host único, id na rota) em vez de achar a org pelo corpo.

## 4. Modelo de dados / contratos externos

**Config** (`config/notaflows.php`, bloco novo; valores efetivos por ambiente):

| Chave | Default | local/testing | produção/staging |
|---|---|---|---|
| `webhook.base_url` (`NOTA_FLOWS_WEBHOOK_BASE_URL`) | `null` | `https://neurabar.test` (definido em `phpunit.xml`/`.env.testing`; registro usa o Fake) | **obrigatório** `https://` sem path; ausente ⇒ registro falha com `webhook_base_url_ausente` (não derruba o boot) e `webhook_habilitado` de transferência fica `false` |
| `webhook.eventos` | 7 eventos da D4 | idem | idem |
| `webhook.tolerancia_segundos` | `300` | `300` | `300` |
| `webhook.max_corpo_bytes` | `262144` | idem | idem |
| `webhook.limite_por_minuto` | `600` | idem | idem |
| `sincronizacao.lote_venues` / `lote_notas` | `20` / `15` | idem | idem |
| `sincronizacao.intervalo_base` / `primeira_consulta` | `60` / `120` | idem | idem |
| `sincronizacao.teto_sem_webhook` / `teto_com_webhook` / `teto_contingencia` / `teto_indeterminada` | `300` / `3600` / `1800` / `3600` | idem | idem |
| `sincronizacao.vida_maxima_segundos` | `604800` | idem | idem |
| `documentos.max_bytes` / `max_redirects` | `5242880` / `2` | idem | idem |

**Migrations novas** (nunca editar migration aplicada; todas idempotentes com `Schema::hasColumn`/`hasTable`; `down()` reverte de fato):

1. `database/migrations/saas/2026_12_31_000000_add_webhook_to_notaflows_organizacoes.php` — em `notaflows_organizacoes`: `webhook_referencia uuid null`, `webhook_segredo text null`, `webhook_estado string(24) default 'ausente'`, `webhook_tentativa unsignedSmallInteger default 1`, `webhook_registrado_em timestamp null`, `webhook_verificado_em timestamp null`, `webhook_ultima_entrega_em timestamp null`, `webhook_ultimo_erro_codigo string(64) null`, `proxima_sincronizacao_em timestamp null`; `index(webhook_estado)`, `index(proxima_sincronizacao_em)`.
2. `database/migrations/saas/2026_12_31_000100_add_webhook_to_notaflows_transferencias.php` — `webhook_habilitado boolean default false`, `webhook_segredo text null`.
3. `database/migrations/saas/2026_12_31_000200_create_notaflows_webhook_eventos_table.php` — `id uuid pk`, `origem_tipo string(16)` (`vinculo`|`transferencia`), `origem_id uuid`, `evento string(64) null`, `referencia uuid null`, `dedup_hash char(64) unique`, `status string(16)` (`recebido`|`processado`|`ignorado`|`falhou`), `erro_codigo string(64) null`, `dados_minimos json null`, `tentativas unsignedSmallInteger default 0`, `recebido_em`, `processado_em null`, timestamps; `index(status, recebido_em)`, `index(origem_tipo, origem_id)`.
4. `database/migrations/operational/2026_12_31_100000_add_sincronizacao_to_fiscal_notes_table.php` — em `fiscal_notes`: `chave_acesso char(44) null`, `numero unsignedInteger null`, `protocolo string(40) null`, `codigo_status unsignedSmallInteger null`, `motivo_provedor string(500) null`, `autorizada_em timestamp null`, `cancelada_em timestamp null`, `documento_xml boolean default false`, `documento_pdf boolean default false`, `sincronizada_em timestamp null`, `proxima_sincronizacao_em timestamp null`, `tentativas_sync unsignedSmallInteger default 0`, `sincronizacao_expirada_em timestamp null`, `sincronizacao_erro_codigo string(60) null`; `index(venue_id, referencia)`, `index(estado, proxima_sincronizacao_em)`.
5. `database/migrations/operational/2026_12_31_100100_add_certificado_alerta_to_venue_fiscal_settings_table.php` — `certificado_alerta_vencimento_em timestamp null`.

**Enums novos/alterados:** `App\Enums\NotaFlowsWebhookEstado` (`Ausente`, `Ativo`, `Recriar`, `BloqueadoAllowlist`, `Falhou`; valores `ausente|ativo|recriar|bloqueado_allowlist|falhou`); `App\Enums\NotaFlowsWebhookEventoStatus` (`Recebido`, `Processado`, `Ignorado`, `Falhou`); `FiscalNoteEstado` ganha `Autorizada`, `Rejeitada`, `Denegada`, `Cancelada`, `Erro`, `EmContingencia`, `Indeterminada`.

**Rotas externas (NotaFlows)**, todas com `Authorization` da credencial delegada: `POST /v1/webhooks` (`Idempotency-Key`), `GET /v1/webhooks`, `POST /v1/webhooks/{referencia}/desativar`, `POST /v1/webhooks/{referencia}/testar` (só smoke), `GET /v1/nfce/{referencia}`, `GET /v1/nfce/{referencia}/xml`, `GET /v1/nfce/{referencia}/pdf`. Erros mapeados: `400 chave_idempotencia_ausente|invalida`, `409 webhook_ja_existe|chave_idempotencia_reutilizada|operacao_em_andamento|idempotencia_recurso_indisponivel`, `422 webhook_url_invalida|webhook_evento_invalido|webhook_dominio_nao_permitido`, `403 vinculo_sem_escopo|escopo_insuficiente|revendedor_suspenso|revendedor_encerrado`, `404` da nota/webhook, `429`, `5xx`.

**Rotas internas (Neurabar):**

| Rota | Auth | Resposta |
|---|---|---|
| `POST /api/notaflows/webhooks/vinculos/{vinculo}` (name `api.notaflows.webhooks.vinculo`) | pública + HMAC | `202 {"recebido":true}` · `200 {"recebido":true,"duplicado":true}` · `400 corpo_invalido` · `401 assinatura_invalida` · `413 corpo_grande_demais` · `429` · `503 indisponivel` |
| `POST /api/notaflows/webhooks/transferencias/{transferencia}` (name `api.notaflows.webhooks.transferencia`) | pública + HMAC | idem |
| `GET /fiscal-note/notas/{fiscalNote}/xml` e `/pdf` (names `fiscal-note.notas.xml`/`.pdf`) | grupo `fiscal-note` (`module:fiscal_note` + `role:owner,general_manager`) + `throttle:30,1` | `200` binário · `409 documento_indisponivel` · `502 documento_resposta_invalida` · `503 documento_temporariamente_indisponivel` (+`Retry-After: 10`) |
| `POST /fiscal-note/notas/{fiscalNote}/sincronizar` (name `fiscal-note.notas.sincronizar`) | mesmo grupo + `throttle:10,1` | redirect 303 (Inertia) ou JSON `409 sincronizacao_nao_permitida`/`503 provedor_indisponivel` |

**Artefatos de código (nomes exatos):** `App\Services\NotaFlows\NotaFlowsWebhooksApi`, `NotaFlowsNotasApi`, `NotaFlowsArquivo`; `App\Support\NotaFlows\AssinaturaWebhook`, `ExtratorEventoWebhook`; `App\Models\NotaFlowsWebhookEvento`; `App\Actions\NotaFlows\RegistrarWebhookNotaFlowsAction`, `VerificarWebhooksNotaFlowsAction`, `ReceberWebhookNotaFlowsAction`, `SincronizarFiscalNoteAction`, `RegistrarAlertaCertificadoAction`; `App\Http\Controllers\Api\NotaFlowsWebhookController`, `App\Http\Controllers\FiscalNote\NotaDocumentoController`; jobs `App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob`, `ProcessarWebhookNotaFlowsJob`, `SincronizarNotasDoVenueJob`; comandos `notaflows:webhooks:verificar`, `notaflows:webhooks:varrer`, `notaflows:notas:sincronizar`, `notaflows:smoke-webhook`.

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP (receptor público / painel) | Worker assíncrono | Job `sync` dentro de requisição | CLI / schedule | Teste |
|---|---|---|---|---|---|
| Contexto do venue (`tenant`, `operational_connection`, `operational_is_dedicated`) | **Receptor não define** (só toca `saas`); controllers do painel já recebem o contexto de `SetVenueContext` | `ExecutarNoContextoDoVenue::executar` **define** e **restaura o valor anterior** no `finally` | idem; ao fim, o contexto da requisição é idêntico ao anterior (inclusive em exceção) | comandos não definem; despacham jobs (que definem) | `ProcessarWebhookNotaFlowsJobTest::test_dispatch_sincrono_preserva_contexto_da_requisicao` |
| Lock `notaflows:webhook:{vinculo_id}` (Cache, TTL 60 s) | N/A | registrador adquire com `block(5)`, libera o **próprio** lock no `finally` (nunca `forceRelease`); fora do lock do vínculo da fase-2 | idem | `verificar` usa `block(0)`: ocupado ⇒ pula | `RegistrarWebhookNotaFlowsActionTest::test_lock_ocupado_nao_registra_duas_vezes` |
| Linha da nota (`lockForUpdate` em transação na conexão operacional) | `sincronizar` manual aplica sob lock | job aplica sob lock; **HTTP ao provedor fora da transação** | idem | polling aplica sob lock | `SincronizarFiscalNoteActionTest::test_http_fora_da_transacao_e_aplicacao_sob_lock` |
| Dedup do evento (`unique(dedup_hash)` em `saas`) | insere primeiro; violação ⇒ 200 duplicado | N/A | insert acontece **antes** do dispatch | varredor reprocessa `recebido` > 120 s | `ReceberWebhookNotaFlowsActionTest::test_duplicado_nao_despacha_segunda_vez` |
| Estado do webhook no vínculo | N/A | registrador define por update único; erro no meio **mantém** o estado anterior e grava `webhook_ultimo_erro_codigo` | idem | `verificar` só muda para `recriar`/`ativo` | `RegistrarWebhookNotaFlowsActionTest` |
| Estado da `FiscalNote` | aplica só rank maior (D8) | idem | idem | idem | `SincronizarFiscalNoteActionTest::test_nao_regride_estado_terminal` |
| Dica `proxima_sincronizacao_em` (saas) × coluna da nota | `EmitirNfceAction` define `min(dica, enviada_em+120 s)`; restaura/recalcula no fim do job de venue (`min` das notas devidas ou `null`) | idem | idem | `--reindexar` recalcula todas | `SincronizarNotasDoVenueJobTest::test_dica_recalculada_ao_fim` |
| Cache de token delegado (fase-1) | consome | consome | consome | consome | herdado |
| Agendador | N/A | N/A | N/A | `onOneServer()->withoutOverlapping()` em 3 comandos novos | `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` |

**Interações:**
- Receptor (dispatch) × `ExecutarNoContextoDoVenue` na fila `sync`: o job define o contexto do venue **dentro** da requisição pública e deve restaurar o anterior; limpar apagaria o contexto de quem despachou. Teste: `test_dispatch_sincrono_preserva_contexto_da_requisicao`.
- Webhook × polling × `sincronizar` manual na mesma nota: os três chamam `SincronizarFiscalNoteAction` e cooperam pelo `lockForUpdate` + rank monotônico (D8); o último a chegar com o mesmo estado é no-op. Teste: `test_duas_sincronizacoes_concorrentes_nao_regridem`.
- Webhook rápido × `EmitirNfceAction`: o job só enxerga notas com `referencia`; sem ela faz `release` (D14); a dica de polling criada pela emissão cobre o resto. Teste: `test_webhook_antes_da_referencia_local_reprocessa`.
- Registro de webhook × `Provisionar` (lock do vínculo da fase-2): o registro é despachado **depois** de o `Provisionar` liberar o lock do vínculo e usa lock próprio; sem ordem de aquisição cruzada, sem deadlock. Teste: `test_provisionar_despacha_registro_apos_liberar_lock`.
- `transferencia.concluida` × `AcompanharTransferenciaNotaFlowsAction`: o job só zera `proxima_consulta_em` e chama a action com `block(5)`; a action solta o lock de transferência **antes** de `Retomar` (regra da fase-9). Teste: `test_evento_transferencia_aciona_acompanhar_e_retomada_fora_do_lock`.
- Org transferida (webhooks remotos desativados pela execução) × `verificar`: o `GET /v1/webhooks` não traz o nosso webhook ativo ⇒ `recriar` ⇒ novo webhook com URL do próprio vínculo; webhook de A **não** é reativado (D3). Teste: `test_verificar_recria_quando_remoto_desativado_e_nunca_reativa`.
- Download × `Authorization` em redirect: o cabeçalho não segue para outro host. Teste: `test_redirect_para_outro_host_nao_reenvia_authorization`.

## 6. Tarefas

### T6.1 — Cliente tipado de webhooks, notas e download + config

**Objetivo:** as rotas `/v1/webhooks`, `GET /v1/nfce/{ref}` e o download binário ficam encapsulados com validação de resposta e testáveis com o Fake.

**Depende de:** D3, D5, D6.

**Contrato:**
- `config/notaflows.php`: blocos `webhook`, `sincronizacao`, `documentos` conforme seção 4 (valores literais).
- `App\Contracts\NotaFlows\NotaFlowsContract::baixar(NotaFlowsPrincipal $principal, string $caminho, array $tiposAceitos, int $maxBytes): NotaFlowsArquivo` — `GET` binário com `Authorization` do principal; segue até `documentos.max_redirects` redirects **https** sem reenviar `Authorization` a host diferente; exceções do hierarquia `NotaFlowsException` (mesmo mapeamento de `enviar`); `NotaFlowsProtocoloException` com `codigo = documento_resposta_invalida` quando `Content-Type` não está em `$tiposAceitos` ou o corpo excede `$maxBytes`.
- `App\Services\NotaFlows\NotaFlowsArquivo` (`final readonly`): `string $conteudo`, `string $contentType`.
- `NotaFlowsClient::baixar(...)` (real) e `FakeNotaFlowsClient::baixar(...)` + `FakeNotaFlowsClient::responderArquivo(string $caminho, NotaFlowsArquivo|NotaFlowsException $resultado): self`.
- `App\Services\NotaFlows\NotaFlowsWebhooksApi`:
  - `criar(NotaFlowsPrincipal $principal, string $chave, string $url, array $eventos): array{referencia: string, estado: string, segredo: ?string, replay: bool}` — `segredo` só em 201; replay ⇒ `segredo = null`, `replay = true`; resposta 2xx sem `dados.referencia` UUID ⇒ `NotaFlowsProtocoloException` (`resposta_sem_referencia`); principal não delegado ⇒ `NotaFlowsRequisicaoInvalidaException` (`principal_invalido`).
  - `listar(NotaFlowsPrincipal $principal): list<array{referencia: string, url: string, estado: string}>`.
  - `desativar(NotaFlowsPrincipal $principal, string $referencia): void` — `404`/`409` são ignorados (já inexistente/desativado); referência não UUID ⇒ `NotaFlowsRequisicaoInvalidaException`.
- `App\Services\NotaFlows\NotaFlowsNotasApi::consultar(NotaFlowsPrincipal $principal, string $referencia): array{referencia: string, estado: string, ambiente: ?string, chave_acesso: ?string, numero: ?int, protocolo: ?string, codigo_status: ?int, motivo: ?string, autorizada_em: ?string, cancelada_em: ?string, documento_xml: bool, documento_pdf: bool}` — `GET /v1/nfce/{referencia}`; `referencia` da resposta diferente da pedida ⇒ `NotaFlowsProtocoloException` (`referencia_divergente`); `estado` ausente/não string ⇒ `NotaFlowsProtocoloException` (`resposta_sem_estado`).
- `NotaFlowsNotasApi::baixarXml(NotaFlowsPrincipal $principal, string $referencia): NotaFlowsArquivo` e `baixarPdf(...)` — aceitam `application/xml`,`text/xml` e `application/pdf`, respectivamente, e `max_bytes` da config.

**Comportamento por modo:** N/A: sem estado compartilhado (classes sem estado em memória; o token vem do `NotaFlowsTokenManager` existente).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `POST /v1/webhooks` sem chave | exceção antes de enviar | 400 local | `chave_idempotencia_ausente` | `NotaFlowsWebhooksApiTest::test_criar_exige_chave` |
| `201` sem `referencia` UUID | `NotaFlowsProtocoloException` | 2xx | `resposta_sem_referencia` | `NotaFlowsWebhooksApiTest::test_criar_resposta_sem_referencia` |
| `GET nfce` devolve outra `referencia` | `NotaFlowsProtocoloException` | 200 | `referencia_divergente` | `NotaFlowsNotasApiTest::test_consultar_referencia_divergente` |
| download com `Content-Type: text/html` | `NotaFlowsProtocoloException` | 200 | `documento_resposta_invalida` | `NotaFlowsNotasApiTest::test_download_content_type_invalido` |
| download acima de 5 MiB | `NotaFlowsProtocoloException` | 200 | `documento_resposta_invalida` | `NotaFlowsNotasApiTest::test_download_acima_do_limite` |
| principal revendedor | `NotaFlowsRequisicaoInvalidaException` | local | `principal_invalido` | `NotaFlowsWebhooksApiTest::test_exige_principal_delegado` |
| redirect para host diferente | requisição seguinte sem `Authorization` | 302 | — | `NotaFlowsClientDownloadTest::test_redirect_para_outro_host_nao_reenvia_authorization` |

**Segurança e privilégio:** só principal **delegado** (escopos `webhooks:gerir` e `notas:consultar`); a credencial revendedor nunca chama estas rotas. `segredo_assinatura` nunca entra em log, exceção ou `NotaFlowsResposta::__toString`; a URL do webhook não é segredo mas não entra em mensagens de erro. Redirects só `https`; nenhum redirect `http`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsWebhooksApiTest::test_criar_201_devolve_segredo_e_replay_nao` | 201 traz segredo; 200 com `Idempotent-Replay` ⇒ `segredo=null`, `replay=true` | `Http::fake` via `NotaFlowsClient` real | feature | falha se o segredo do replay fosse inventado ou o replay ignorado |
| `NotaFlowsWebhooksApiTest::test_criar_envia_url_e_eventos_na_ordem_da_config` | corpo exato `{url, eventos}` e `Idempotency-Key` | idem | feature | falha se faltar o header ou se `eventos` divergir da config |
| `NotaFlowsNotasApiTest::test_consultar_mapeia_campos` | mapeia `estado`, `chave_acesso`, `motivo`, `documentos.xml/pdf` | idem | feature | falha se o campo `documentos` for ignorado |
| `NotaFlowsClientDownloadTest::test_redirect_para_outro_host_nao_reenvia_authorization` | `Http::fake` com 302 para outro host: a 2ª requisição não tem `Authorization` | idem | feature | falha se `Authorization` for repassado |
| `NotaFlowsClientDownloadTest::test_redirect_http_e_recusado` | redirect para `http://` aborta | idem | feature | falha se aceitar `http` |
| `FakeNotaFlowsClientTest::test_baixar_devolve_arquivo_programado_ou_falha` | o Fake nunca devolve arquivo sem resposta programada | direto no Fake | unit | falha se devolver sucesso sem programação |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsWebhooksApiTest|NotaFlowsNotasApiTest|NotaFlowsClientDownloadTest|FakeNotaFlowsClientTest'` → todos verdes (≥ 14 testes).
- `vendor/bin/sail artisan config:show notaflows.webhook.tolerancia_segundos` → `300`.

**Não fazer:**
- Não colocar `baixar` fora do contrato (usar `Http::` direto no controller) — o Fake e a política de redirect/Authorization deixam de valer.
- Não reutilizar `enviar()` para binário — `NotaFlowsResposta::json()` assume JSON.
- Não aceitar `Content-Type` genérico (`application/octet-stream`) — o tipo é a única verificação de que o corpo é o documento esperado.

**Armadilhas:** P10 (nomes e assinaturas idênticos ao plano), P15 (mapeamento de erros completo), P19 (default do cliente HTTP seguir redirect repassando credencial).

### T6.2 — Migrations, enums, modelos e estados da `FiscalNote`

**Objetivo:** esquema e enums prontos; a `FiscalNote` conhece os estados do provedor com transições monotônicas e a regra de reemissão após `rejeitada`.

**Depende de:** D2, D7, D8, D9, D10, D13.

**Contrato:**
- As 5 migrations da seção 4, com os nomes e colunas exatos; cada `up()` usa `Schema::hasColumn`/`hasTable` (idempotente); cada `down()` remove as colunas/tabelas criadas.
- `App\Enums\FiscalNoteEstado`: novos cases da D7; `ranque(): int` (D8); `terminalDoProvedor(): bool` (`true` para `Autorizada`, `Rejeitada`, `Denegada`, `Cancelada`, `Erro`); `emSincronizacao(): bool` (`true` para `Pendente`, `EmContingencia`, `Indeterminada`); `terminalNestaFase()` passa a `true` para `Autorizada`, `Rejeitada`, `Denegada`, `Cancelada`, `Erro`, `Recusada`, `Bloqueada` e `false` para `Pendente`; `viva()` passa a `true` para `Aguardando`, `Enviando`, `Pendente`, `BloqueadaProvedor`, `Falhou`, `Autorizada`, `Denegada`, `Cancelada`, `Erro`, `EmContingencia`, `Indeterminada` (só `Rejeitada`, `Recusada`, `Bloqueada` são não-vivos); `podeReemitir()` passa a `true` para `Bloqueada`, `Recusada`, `Rejeitada`; `podeSincronizarManual(): bool` (`true` para `emSincronizacao()` e `Erro`); `static doProvedor(string $valor): ?self` (D7; `null` para desconhecido).
- `App\Enums\NotaFlowsWebhookEstado` e `NotaFlowsWebhookEventoStatus` (valores da seção 4).
- `App\Models\NotaFlowsOrganizacao`: `webhook_segredo` com cast `encrypted`, em `$hidden`; `webhook_estado` com cast `NotaFlowsWebhookEstado`; datas com cast `datetime`; nenhum campo novo em `$fillable` além de `webhook_estado` e `webhook_tentativa` (os demais só por `forceFill` das actions).
- `App\Models\NotaFlowsTransferencia`: `webhook_segredo` `encrypted` + `$hidden`; `webhook_habilitado` `boolean`.
- `App\Models\NotaFlowsWebhookEvento` (saas, `HasUuids`, `$fillable = []`, casts de `status`, `dados_minimos` array).
- `App\Models\Fiscal\FiscalNote`: casts das colunas novas; `$fillable` continua vazio.
- `ReemitirNfceAction::execute`: a recusa por `referencia` passa a valer só para notas com `referencia` cujo estado **não** é `Rejeitada` (código `nota_ja_existe_no_provedor`, inalterado — nome real usado desde a fase-5); `FiscalNoteResource::acoes.reemitir` passa a `podeReemitir() && (referencia === null || estado === Rejeitada)`.
- Fábricas: `NotaFlowsOrganizacaoFactory` ganha estados `comWebhookAtivo(string $segredo)`; `FiscalNoteFactory` ganha `pendenteComReferencia()`, `autorizada()`, `rejeitada()`.

**Comportamento por modo:** N/A: sem estado compartilhado (esquema e enums puros).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `FiscalNoteEstado::doProvedor('xyz')` | `null` | N/A | N/A | `FiscalNoteEstadoSincronizacaoTest::test_valor_desconhecido_do_provedor_retorna_null` |
| migration rodada duas vezes | segunda execução não falha | N/A | N/A | `MigrationsFase6Test::test_migrations_sao_idempotentes` |
| `down()` | colunas/tabela removidas | N/A | N/A | `MigrationsFase6Test::test_down_reverte` |
| reemitir nota `autorizada` | recusa | 409 | `nota_ja_existe_no_provedor` | `ReemitirNfceActionTest::test_recusa_quando_ha_nota_com_referencia` (ajustado para `Autorizada`) |

**Segurança e privilégio:** `webhook_segredo` criptografado em repouso nas duas tabelas, oculto na serialização; teste prova que `toArray()`/`toJson()` e o `DB::table` bruto não mostram o texto claro (o bruto é o payload cifrado).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalNoteEstadoSincronizacaoTest::test_ranque_e_mapeamento_do_provedor` | D7/D8: mapeamento e ranque dos 7 estados | enum | unit | falha se `Cancelada` tiver ranque ≤ `Autorizada` |
| `FiscalNoteEstadoSincronizacaoTest::test_viva_e_reemitir_apos_rejeitada` | só `Rejeitada` é não-viva e reemitível entre os estados com `referencia` | enum | unit | falha se `Erro`/`Denegada` forem não-vivos |
| `FiscalNoteModelTest::test_terminal_nesta_fase` (ajuste do existente: `Pendente` ⇒ `false`) | o teste antigo é atualizado, não removido | enum | feature | falha se `Pendente` voltar a ser terminal |
| `ReemitirNfceActionTest::test_reemite_apos_rejeitada_com_referencia` | nota `rejeitada` com `referencia` permite reemissão (nova tentativa/chave) | `ReemitirNfceAction::execute` | feature | falha se a recusa por `referencia` voltar a ser incondicional |
| `NotaFlowsOrganizacaoWebhookTest::test_segredo_criptografado_e_oculto` | `webhook_segredo` não aparece em `toArray()` nem em claro no banco | modelo + `DB::connection('saas')->table` | feature | falha se o cast `encrypted` for removido |
| `MigrationsFase6Test::test_migrations_sao_idempotentes`, `test_down_reverte` | idempotência e `down()` real | `Artisan::call('migrate')` | feature | falha se faltar `hasColumn` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalNoteEstadoSincronizacaoTest|FiscalNoteModelTest|ReemitirNfceActionTest|NotaFlowsOrganizacaoWebhookTest|MigrationsFase6Test'` → todos verdes (≥ 12 testes).
- `vendor/bin/sail artisan migrate:status | grep -c "2026_12_31"` → `5` (todas as migrations desta fase listadas e aplicadas).

**Não fazer:**
- Não editar migrations aplicadas (`create_fiscal_notes_table`, `create_notaflows_organizacoes_table`) — criar as novas.
- Não colocar `webhook_segredo`, `chave_acesso` ou `motivo_provedor` em `$fillable`.
- Não mapear estado desconhecido do provedor para `pendente` (D7).
- Não apagar o teste `test_terminal_nesta_fase`: ele é ajustado (regra do repositório).

**Armadilhas:** P16 (editar migration aplicada), P17 (`down()` que não reverte), P10 (renomear a semântica de `terminalNestaFase` sem atualizar os testes).

### T6.3 — Registro e verificação do webhook por organização

**Objetivo:** todo vínculo `ativo` tem um webhook ativo no provedor com segredo local criptografado; perda de segredo, desativação remota e org transferida convergem para recriação.

**Depende de:** T6.1, T6.2, D1, D3, D4.

**Contrato:**
- `App\Actions\NotaFlows\RegistrarWebhookNotaFlowsAction::execute(NotaFlowsOrganizacao $vinculo): NotaFlowsOrganizacao` — passos: (1) adquire `Cache::lock('notaflows:webhook:'.$vinculo->id, 60)->block(5)`; ocupado ⇒ devolve o vínculo sem escrever; (2) recarrega o vínculo; sem-op se `!estado->operavel()` ou `webhook_estado` ∉ {`Ausente`, `Recriar`, `Falhou`, `BloqueadoAllowlist`}; (3) `config('notaflows.webhook.base_url')` vazio ⇒ `webhook_estado = Falhou`, `webhook_ultimo_erro_codigo = webhook_base_url_ausente`; (4) `Recriar` com `webhook_referencia` ⇒ `NotaFlowsWebhooksApi::desativar` (best-effort); (5) `criar` com chave `neurabar:webhook:{id}:{webhook_tentativa}` e URL `{base_url}/api/notaflows/webhooks/vinculos/{id}`; (6) 201 ⇒ **um único** `forceFill` (`webhook_referencia`, `webhook_segredo`, `webhook_estado = Ativo`, `webhook_registrado_em = now()`, `webhook_ultimo_erro_codigo = null`); replay com `webhook_segredo` local presente ⇒ `Ativo`; replay sem segredo local ⇒ `Recriar`, `webhook_tentativa + 1`, grava `webhook_referencia` do replay e refaz **uma** vez na mesma execução; (7) `NotaFlowsConflitoException` `webhook_ja_existe` ⇒ lista, desativa o de mesma URL, `webhook_tentativa + 1`, refaz uma vez; segunda falha ⇒ `Falhou` com o código; (8) `NotaFlowsValidacaoException` `webhook_dominio_nao_permitido` ⇒ `BloqueadoAllowlist`; (9) `NotaFlowsAcessoNegadoException`/`vinculo_sem_escopo` ⇒ `Falhou` com o `codigo()`; (10) exceção transitória (`ehTransitoria()`) ⇒ mantém o estado e relança (o job tenta de novo).
- `App\Actions\NotaFlows\VerificarWebhooksNotaFlowsAction::execute(int $limite = 100): array{verificados: int, recriados: int, despachados: int}` — vínculos `Ativo` ordenados por `webhook_verificado_em` (nulos primeiro): `ativo` ⇒ `GET /v1/webhooks`; sem webhook com `referencia == webhook_referencia` e `estado == ativo` ⇒ `Recriar`; `webhook_verificado_em = now()`; vínculos em `Ausente`/`Recriar`/`Falhou`/`BloqueadoAllowlist` ⇒ despacha `RegistrarWebhookNotaFlowsJob`. Erro transitório num vínculo não interrompe os demais (não atualiza `webhook_verificado_em` dele).
- `App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob(string $vinculoId)`: `tries = 5`, `backoff() = [30, 120, 300, 900, 1800]`, `WithoutOverlapping('webhook:'.$vinculoId)`; chama a action; `failed()` grava `webhook_estado = Falhou` e `Log::error('notaflows.webhook.registro_falhou', ['vinculo_id', 'codigo'])` sem segredo.
- Comando `notaflows:webhooks:verificar {--limite=100}` agendado `dailyAt('06:30')->onOneServer()->withoutOverlapping()`.
- `ProvisionarOrganizacaoNotaFlowsAction`: ao concluir o vínculo `Ativo` (inclusive na retomada pós-transferência) **depois de liberar o lock do vínculo** despacha `RegistrarWebhookNotaFlowsJob`.
- `EncerrarVinculoNotaFlowsAction`: ao encerrar, `forceFill` define `webhook_estado = Ausente`, `webhook_segredo = null`, `webhook_referencia = null` e `proxima_sincronizacao_em = null`.
- `RotacionarCredencialNotaFlowsAction`: sem alteração (o webhook não depende da credencial).

**Comportamento por modo:**
- HTTP (backoffice `Provisionar`): só despacha o job; não chama o provedor de webhook dentro da requisição.
- Job em worker: define/restaura nada de contexto de venue (só `saas`); lock próprio.
- Job `sync` dentro de requisição (fila de teste): roda inline; o lock é liberado no `finally`.
- CLI: `verificar` não bloqueia (`block(0)` por vínculo).
- Erro no meio: o estado persistido não regride; segredo só é gravado junto com `Ativo` no mesmo update.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `base_url` ausente | `Falhou`, nada enviado ao provedor | N/A | `webhook_base_url_ausente` | `RegistrarWebhookNotaFlowsActionTest::test_base_url_ausente_falha_sem_chamar_provedor` |
| vínculo não `ativo` | sem-op | N/A | N/A | `test_vinculo_nao_operavel_nao_registra` |
| 422 allowlist | `BloqueadoAllowlist` | 422 | `webhook_dominio_nao_permitido` | `test_allowlist_bloqueia_e_sinaliza` |
| replay sem segredo local | `Recriar`, tentativa+1, desativa o remoto, recria 1× | 200 | N/A | `test_replay_sem_segredo_recria_com_nova_chave` |
| 409 `webhook_ja_existe` | desativa o de mesma URL e recria 1× | 409 | `webhook_ja_existe` | `test_webhook_ja_existe_desativa_e_recria` |
| 403 `vinculo_sem_escopo` | `Falhou` com o código | 403 | `vinculo_sem_escopo` | `test_sem_escopo_marca_falhou` |
| 5xx | relança e mantém o estado | 5xx | N/A | `test_erro_transitorio_mantem_estado_e_relanca` |
| remoto desativado na verificação | `Recriar` + job | 200 | N/A | `VerificarWebhooksNotaFlowsActionTest::test_remoto_desativado_vira_recriar_e_nunca_reativa` |

**Segurança e privilégio:** só o principal delegado (`webhooks:gerir`); o segredo vai direto do 201 para o `forceFill` e nunca passa por log, `AuditLog`, exceção ou Inertia; `AuditLogger::record('notaflows.webhook_registrado', $vinculo)` grava só `webhook_referencia`, `webhook_tentativa` e `webhook_estado` (allow-list nominal; **sem** segredo e **sem** URL).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `RegistrarWebhookNotaFlowsActionTest::test_registra_201_grava_segredo_criptografado_e_ativo` | referência, segredo (decifrável) e `Ativo` num update; corpo/URL/chave corretos | `Action::execute` com `FakeNotaFlowsClient` | feature | falha se a URL não contiver o `vinculo_id` ou a chave divergir |
| `RegistrarWebhookNotaFlowsActionTest::test_lock_ocupado_nao_registra_duas_vezes` | segunda execução com lock retido não chama o provedor | `Cache::lock` real no store de teste | feature | falha se o lock for removido |
| `RegistrarWebhookNotaFlowsJobTest::test_provisionar_despacha_registro_apos_liberar_lock` | `Provisionar` despacha o job e o lock do vínculo já foi liberado | `Queue::fake` + `Provisionar` | feature | falha se o despacho ocorrer dentro do lock |
| `RegistrarWebhookNotaFlowsJobTest::test_failed_marca_falhou_sem_vazar_segredo` | `failed()` grava estado e log sem segredo | job + `Log::spy` | feature | falha se o log contiver o segredo |
| `EncerrarVinculoNotaFlowsActionTest::test_encerrar_limpa_webhook_local` | segredo/referência zerados | `Action::execute` | feature | falha se `webhook_segredo` permanecer |
| `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | `notaflows:webhooks:verificar` agendado `06:30` com `onOneServer` e `withoutOverlapping` | `Schedule` real | feature | falha se `onOneServer` for removido |
| `NotaFlowsWebhooksVerificarCommandTest::test_comando_respeita_limite` | `--limite=1` verifica 1 vínculo | `artisan` | feature | falha se o limite for ignorado |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='RegistrarWebhookNotaFlowsActionTest|RegistrarWebhookNotaFlowsJobTest|VerificarWebhooksNotaFlowsActionTest|NotaFlowsWebhooksVerificarCommandTest|AgendamentoNotaFlowsFase6Test|EncerrarVinculoNotaFlowsActionTest'` → todos verdes (≥ 16 testes).
- `vendor/bin/sail artisan schedule:list | grep notaflows:webhooks:verificar` → 1 linha com `30 6 * * *`.

**Não fazer:**
- Não chamar `POST /v1/webhooks/{ref}/reativar` em nenhum caminho (D3).
- Não gravar o segredo antes do `Ativo` num update separado — um crash entre os dois deixaria `ativo` sem segredo.
- Não registrar o webhook dentro do lock do vínculo da fase-2 (risco de deadlock, interação da seção 5).
- Não reusar `Idempotency-Key` ao recriar (a tentativa **sempre** incrementa).
- Não incluir o segredo nem a URL no `AuditLog`.

**Armadilhas:** P1/P2 (estado compartilhado e dois mecanismos que se anulam: lock do vínculo × lock do webhook), P12 (entrada ausente em silêncio: `base_url` vazio), P18 (segredo em log/SQL).

### T6.4 — Receptor público com HMAC, dedup e despacho

**Objetivo:** entregas assinadas da NotaFlows são validadas por organização, deduplicadas e enfileiradas; qualquer outra coisa é recusada sem revelar existência.

**Depende de:** T6.2, D1, D5, D12, D13.

**Contrato:**
- `App\Support\NotaFlows\AssinaturaWebhook::verificar(string $cabecalho, string $corpo, string $segredo, int $agora, int $tolerancia): bool` — parse de `t=<unix>,v1=<hex>[,v1=<hex>...]`; `t` inteiro positivo; `abs($agora - $t) <= $tolerancia`; aceita se algum `v1` satisfaz `hash_equals(hash_hmac('sha256', $t.'.'.$corpo, $segredo), $v1)`; qualquer defeito de formato ⇒ `false` (sem exceção).
- `App\Support\NotaFlows\ExtratorEventoWebhook::extrair(array $corpo): array{evento: ?string, referencia: ?string, valido_ate: ?string}` — regras da premissa P1 (D5); `referencia` só se UUID; `valido_ate` só `Y-m-d` válido de `dados.valido_ate`.
- `App\Actions\NotaFlows\ReceberWebhookNotaFlowsAction::execute(string $origemTipo, string $origemId, string $corpoCru, ?string $cabecalhoAssinatura, int $agora): array{http: int, corpo: array<string, mixed>}` — **ordem obrigatória**: (1) `origemId` UUID (senão 401); (2) carrega a linha (vínculo ou transferência) e o segredo; segredo ausente/linha inexistente ⇒ 401; (3) verifica a assinatura (senão 401 + `Log::warning('notaflows.webhook.assinatura_invalida', ['origem_tipo','origem_id'])` sem corpo nem cabeçalho); (4) só então `json_decode` (inválido ou não-objeto ⇒ 400 `corpo_invalido`); (5) extrai evento/referência; (6) calcula `dedup_hash` e insere `NotaFlowsWebhookEvento` (violação de unicidade ⇒ 200 duplicado); (7) evento fora de `config('notaflows.webhook.eventos')` mais `transferencia.concluida|transferencia.recusada` (só origem `transferencia`) ou sem `referencia` ⇒ insere com `status = ignorado` e `erro_codigo` (`evento_nao_assinado`|`corpo_sem_referencia`|`evento_de_outra_origem`), 202, sem despacho; (8) caso contrário `status = recebido`, atualiza `webhook_ultima_entrega_em` (vínculo) e despacha `ProcessarWebhookNotaFlowsJob($evento->id)` **após** o insert; (9) 202.
- `App\Http\Controllers\Api\NotaFlowsWebhookController::vinculo(Request $request, string $vinculo): JsonResponse` e `::transferencia(Request $request, string $transferencia): JsonResponse` — chamam a action com `$request->getContent()` (única leitura do corpo) e `$request->header('X-Notaflows-Assinatura')`; corpo acima de `max_corpo_bytes` ⇒ 413 antes de qualquer consulta ao banco.
- Rotas em `routes/api.php`: `Route::post('/notaflows/webhooks/vinculos/{vinculo}', ...)->whereUuid('vinculo')->middleware('throttle:notaflows-webhook')->name('api.notaflows.webhooks.vinculo')` e análoga `transferencias/{transferencia}`; `RateLimiter::for('notaflows-webhook', ...)` em `AppServiceProvider::boot()` com `Limit::perMinute(config('notaflows.webhook.limite_por_minuto'))->by($request->route('vinculo') ?? $request->route('transferencia').'|'.$request->ip())`. Rota com UUID malformado cai em 404 do roteador (`whereUuid`) — o teste prova que o corpo da 404 é o do framework, sem consulta ao banco.
- Rotas excluídas do CSRF (já são `api`) e **sem** `auth`.

**Comportamento por modo:**
- HTTP: lê o corpo cru uma única vez; não define contexto de venue.
- Job `sync` dentro de requisição: o dispatch ocorre depois do insert; se o job lançar, o receptor **ainda** responde 202 (o evento já está durável e o varredor/retry cuidam); nunca devolve 500 por falha do job.
- Worker: o job roda depois da resposta.
- Erro no meio: falha ao inserir (exceção de banco que não seja unicidade) ⇒ 503 `indisponivel` sem despacho; o provedor reenvia.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem cabeçalho de assinatura | recusa | 401 | `assinatura_invalida` | `NotaFlowsWebhookControllerTest::test_sem_assinatura_401` |
| assinatura com segredo errado | recusa | 401 | `assinatura_invalida` | `test_segredo_errado_401` |
| timestamp fora da janela (replay antigo) | recusa | 401 | `assinatura_invalida` | `test_timestamp_fora_da_janela_401` |
| vínculo inexistente | mesma resposta e mesmo corpo do segredo errado | 401 | `assinatura_invalida` | `test_vinculo_inexistente_responde_igual_ao_segredo_errado` |
| vínculo sem segredo (encerrado) | idem | 401 | `assinatura_invalida` | `test_vinculo_sem_segredo_401` |
| corpo > 262144 bytes | recusa antes do banco | 413 | `corpo_grande_demais` | `test_corpo_grande_demais_413_sem_consultar_banco` |
| assinatura válida, JSON inválido | recusa | 400 | `corpo_invalido` | `test_json_invalido_com_assinatura_valida_400` |
| mesma entrega duas vezes | 2ª sem despacho | 200 | N/A | `ReceberWebhookNotaFlowsActionTest::test_duplicado_nao_despacha_segunda_vez` |
| assinatura de **outro** vínculo na URL deste | recusa | 401 | `assinatura_invalida` | `test_assinatura_de_outro_vinculo_401` |
| evento sem `referencia` | persiste `ignorado`, sem despacho | 202 | N/A | `test_evento_sem_referencia_ignorado` |
| erro de banco no insert | recusa sem despacho | 503 | `indisponivel` | `test_erro_de_banco_503_sem_despacho` |

**Segurança e privilégio:** rota pública sem sessão; a única autoridade é o HMAC por linha (D1). Comparação sempre `hash_equals`. O corpo, o cabeçalho de assinatura e o segredo **não** vão a log, `AuditLog` ou resposta; a resposta 401 é idêntica para todos os motivos (sem oráculo). Nenhum uso de `$request->all()` (não reparsear o corpo antes da assinatura).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsWebhookControllerTest::test_entrega_valida_202_persiste_e_despacha` | assinatura calculada no teste (`hash_hmac`) passa; evento `recebido`; `Queue::assertPushed(ProcessarWebhookNotaFlowsJob)` | `postJson` na rota pública | feature | falha se a verificação HMAC for removida (os testes 401 passam a falhar) |
| `NotaFlowsWebhookControllerTest::test_assinatura_valida_com_corpo_adulterado_401` | alterar 1 byte do corpo após assinar ⇒ 401 | `post` com corpo cru | feature | falha se o HMAC cobrir só o timestamp |
| `NotaFlowsWebhookControllerTest::test_assinatura_usa_timestamp_ponto_corpo` | `hash_hmac('sha256', t.'.'.corpo)` é o formato aceito; `corpo` sem o `t.` ⇒ 401 | idem | feature | falha se o prefixo `t.` for removido |
| `NotaFlowsWebhookControllerTest::test_throttle_por_vinculo_isolado` | estourar o limite do vínculo A não bloqueia o B | `postJson` repetido | feature | falha se a chave do limiter ignorar o vínculo |
| `NotaFlowsWebhookControllerTest::test_resposta_nao_vaza_segredo_nem_corpo` | resposta e `Log::spy` não contêm segredo/corpo | idem | feature | falha se o log incluir o cabeçalho |
| `AssinaturaWebhookTest::test_multiplos_v1_aceita_se_algum_bate_e_formato_ruim_false` | parse tolerante e fail-closed | unitário | unit | falha se formato ruim lançar exceção ou devolver `true` |
| `ExtratorEventoWebhookTest::test_formas_do_corpo` | `referencia` e `dados.referencia`; `evento`/`tipo`/`event`; UUID inválido ⇒ `null` | unitário | unit | falha se aceitar `referencia` não UUID |
| `NotaFlowsWebhookControllerTest::test_transferencia_usa_segredo_da_transferencia` | rota de transferência valida com o segredo da transferência e rejeita o do vínculo | `postJson` | feature | falha se as rotas compartilharem segredo |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsWebhookControllerTest|ReceberWebhookNotaFlowsActionTest|AssinaturaWebhookTest|ExtratorEventoWebhookTest'` → todos verdes (≥ 22 testes).
- `vendor/bin/sail artisan route:list --path=notaflows/webhooks` → exatamente 2 rotas `POST`, nenhuma com middleware `auth*`.

**Não fazer:**
- Não rotear a organização pelo corpo (D1) nem tentar todos os segredos.
- Não usar `==`/`strcmp` na assinatura; não verificar depois de `json_decode`.
- Não responder 404 para vínculo inexistente com UUID válido (revelaria existência); 404 só para UUID malformado pelo roteador.
- Não persistir o corpo cru nem logá-lo.
- Não reutilizar o limiter `throttle:300,1` do pagamento.
- Não devolver 500 se o `dispatch` falhar depois do insert; o varredor cobre (T6.6).

**Armadilhas:** P5 (testar a peça interna em vez da rota), P12 (entrada ausente em silêncio), P14 (UUID da rota sem formato), P7 (guard fraco: prova que 401 vale para todos os motivos com o mesmo corpo).

### T6.5 — `SincronizarFiscalNoteAction`: estado, dados fiscais e polling por nota

**Objetivo:** uma única action leva a nota ao estado correto do provedor com transições monotônicas, grava os dados fiscais e agenda a próxima consulta.

**Depende de:** T6.1, T6.2, D5, D7, D8, D9, D14.

**Contrato:**
- `App\Actions\NotaFlows\SincronizarFiscalNoteAction::execute(string $referencia, string $origem): ?FiscalNote` — pré-condição: contexto do venue definido (`app('tenant')`); `origem` ∈ {`webhook`, `polling`, `manual`}; devolve `null` quando a `referencia` não existe no venue (sem lançar). Passos: (1) lê a nota por `venue_id` + `referencia` (sem lock); (2) `principalDoVenue(app('tenant'))` via `NotaFlowsCredencialResolver`; (3) `NotaFlowsNotasApi::consultar` **fora de qualquer transação**; (4) abre `DB::connection(OperationalConnection::current())->transaction` com `lockForUpdate` na nota; (5) aplica a regra da D8 e a D7 (estado desconhecido ⇒ só `sincronizacao_erro_codigo`); (6) grava `chave_acesso`, `numero`, `protocolo`, `codigo_status`, `motivo_provedor` (cortado em 500), `autorizada_em`, `cancelada_em`, `documento_xml`, `documento_pdf`, `status_provedor`, `ambiente`, `sincronizada_em = now()`; (7) agenda: estado terminal ⇒ `proxima_sincronizacao_em = null`, `tentativas_sync = 0`; não-terminal ⇒ `tentativas_sync + 1` (zera se o estado mudou) e `proxima_sincronizacao_em = now() + min(intervalo_base × 2^tentativas_sync, teto)` com o teto da D9; nota mais velha que `vida_maxima_segundos` desde `enviada_em` ⇒ `sincronizacao_expirada_em = now()` e `proxima = null`; (8) registra `AuditLogger::record('fiscal_note.sincronizada', $nota)` com `before/after` só de `estado` e `status_provedor`; (9) `Log::info('notaflows.sincronizacao', [fiscal_note_id, venue_id, origem, estado_anterior, estado_novo])`.
- `EmitirNfceAction`: após gravar `Pendente`+`referencia`, define `fiscal_notes.proxima_sincronizacao_em = enviada_em + primeira_consulta` e `NotaFlowsOrganizacao.proxima_sincronizacao_em = LEAST(atual, mesmo valor)` (`whereNull` ou `>`).
- `App\Actions\NotaFlows\SincronizarFiscalNoteManualAction::execute(FiscalNote $nota, string $usuarioId): FiscalNote` — exige `estado->podeSincronizarManual()` (senão `EmissaoNfceNaoPermitidaException` com `codigo = sincronizacao_nao_permitida`); delega a `SincronizarFiscalNoteAction` com origem `manual`; `NotaFlowsException` transitória ⇒ `EmissaoNfceNaoPermitidaException` `provedor_indisponivel`.
- Rota `POST /fiscal-note/notas/{fiscalNote}/sincronizar` (name `fiscal-note.notas.sincronizar`, `throttle:10,1`) em `NotasController::sincronizar`.
- `FiscalNoteResource` ganha: `estado` (já), `numero`, `chave_acesso`, `protocolo`, `motivo_provedor`, `autorizada_em`, `cancelada_em`, `documentos: {xml: bool, pdf: bool}`, `acoes.sincronizar`, `acoes.baixar` (= `documento_xml||documento_pdf` e estado ∈ {`autorizada`,`cancelada`,`em_contingencia`}), `sincronizacao_expirada` (bool).

**Comportamento por modo:**
- HTTP (manual): transação curta; HTTP ao provedor fora dela.
- Job em worker / job `sync`: o contexto do venue é definido pelo chamador (`ExecutarNoContextoDoVenue`), a action não o define nem o altera (quem define também restaura o valor anterior).
- Polling: idem, em lote.
- Erro no meio: falha do provedor antes do passo 4 não altera nada; falha no passo 5-8 desfaz a transação; `NotaFlowsException` propaga (o chamador decide retry).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `referencia` inexistente no venue | devolve `null`, sem chamar o provedor | N/A | N/A | `SincronizarFiscalNoteActionTest::test_referencia_desconhecida_retorna_null_sem_http` |
| estado do provedor desconhecido | mantém o estado; grava erro | N/A | `estado_provedor_desconhecido` | `test_estado_desconhecido_nao_altera_estado` |
| terminal → outro terminal (rank 4) | mantém; `Log::critical` | N/A | N/A | `test_conflito_terminal_mantem_estado_e_loga_critico` |
| `autorizada` → `pendente` (entrega velha) | não regride | N/A | N/A | `test_nao_regride_estado_terminal` |
| vínculo sem credencial operável | propaga `NotaFlowsProvisionamentoException` | N/A | `vinculo_em_estado_invalido` | `test_vinculo_inoperavel_propaga_e_nao_altera` |
| sincronizar manual em `autorizada` | recusa | 409 | `sincronizacao_nao_permitida` | `SincronizarFiscalNoteManualActionTest::test_recusa_estado_terminal` |
| provedor 5xx no manual | recusa amigável | 503 | `provedor_indisponivel` | `test_provedor_indisponivel` |

**Segurança e privilégio:** o painel exige `owner`/`general_manager` (mesmo grupo da emissão); nota de outro venue ⇒ 404 pelo escopo `BelongsToVenue` do route model binding. `motivo_provedor` é texto do provedor mostrado ao operador: o Vue escapa (sem `v-html`).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `SincronizarFiscalNoteActionTest::test_pendente_vira_autorizada_com_dados_fiscais` | estado, `chave_acesso`, `numero`, `protocolo`, flags de documento, `proxima = null` | `Action::execute` + Fake | feature | falha se algum campo fiscal não for gravado |
| `SincronizarFiscalNoteActionTest::test_rejeitada_grava_motivo_e_codigo_status` | rejeição SEFAZ visível (`motivo_provedor`, `codigo_status`) | idem | feature | falha se o motivo for descartado |
| `SincronizarFiscalNoteActionTest::test_em_contingencia_nao_e_terminal_e_reagenda` | mantém `proxima` com teto de 1800 s | idem | feature | falha se virar terminal |
| `SincronizarFiscalNoteActionTest::test_http_fora_da_transacao_e_aplicacao_sob_lock` | nenhuma requisição ao provedor com transação aberta (`DB::transactionLevel()` do hook do Fake = 0) | Fake com callback | feature | falha se o GET for movido para dentro da transação |
| `SincronizarFiscalNoteActionTest::test_duas_sincronizacoes_concorrentes_nao_regridem` | resposta antiga aplicada depois da nova é no-op | duas chamadas sequenciais com respostas invertidas | feature | falha se o rank for removido |
| `SincronizarFiscalNoteActionTest::test_backoff_exponencial_e_tetos_por_estado` | intervalos 60,120,240… e teto 300/3600/1800/3600 | `Carbon::setTestNow` | feature | falha se o teto com webhook ativo for ignorado |
| `SincronizarFiscalNoteActionTest::test_vida_maxima_expira_polling` | após 7 dias `sincronizacao_expirada_em` e `proxima = null` | idem | feature | falha se continuar agendando |
| `EmitirNfceActionTest::test_emissao_define_dica_de_sincronizacao` | `proxima_sincronizacao_em` da nota e do vínculo definidos | `EmitirNfceAction::execute` | feature | falha se a dica do vínculo não for atualizada |
| `NotasControllerSincronizarTest::test_sincronizar_manual_http` | rota 303; outro venue 404; papel sem permissão 403 | `post` autenticado | feature | falha se a rota ignorar o papel |
| `FiscalNoteResourceTest::test_campos_e_acoes_apos_sincronizacao` | `acoes.reemitir` só para `rejeitada`; `acoes.baixar` só com documento | `FiscalNoteResource` via Inertia | feature | falha se `reemitir` aparecer para `autorizada` |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='SincronizarFiscalNoteActionTest|SincronizarFiscalNoteManualActionTest|NotasControllerSincronizarTest|FiscalNoteResourceTest|EmitirNfceActionTest'` → todos verdes (≥ 20 testes).
- `vendor/bin/sail artisan route:list --name=fiscal-note.notas.sincronizar` → 1 rota `POST`.

**Não fazer:**
- Não fazer o `GET` dentro da transação nem sem `lockForUpdate` na aplicação (corrida com o webhook).
- Não aplicar o estado do corpo do webhook (D5): a action só aceita o resultado do `GET`.
- Não regredir estado (rank) nem mapear desconhecido para `pendente`.
- Não gravar `Pendente` em estado terminal pelo caminho de `EmitirNfceAction` (a emissão só escreve `Pendente` a partir de `Enviando`, como hoje).
- Não manter polling de nota `autorizada`/`rejeitada`/`denegada`/`cancelada`/`erro` (consome orçamento; D-4 cobre cancelamento externo perdido).

**Armadilhas:** P1/P2 (estado compartilhado: estado local × webhook × polling), P5 (testar via action e rota), P8 (controle negativo do rank), P24 (cobertura só unitária: o teste de manual usa HTTP).

### T6.6 — Processamento do evento (nota, certificado, transferência) e varredor

**Objetivo:** cada evento persistido é consumido uma vez com efeito idempotente: sincroniza a nota, sinaliza o certificado ou acelera o polling da transferência.

**Depende de:** T6.3, T6.4, T6.5, D5, D11, D13, D14.

**Contrato:**
- `App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob(string $eventoId)`: `tries = 6`, `backoff() = [30, 120, 300, 900, 1800]`, `WithoutOverlapping($eventoId)`; `handle(...)`: carrega o evento (inexistente ou `processado`/`ignorado` ⇒ retorna); incrementa `tentativas`; por tipo:
  - `origem_tipo = vinculo`, evento `nota.*` ou desconhecido com `referencia`: resolve `Venue` do vínculo (vínculo sem venue ⇒ `ignorado` `venue_inexistente`), `ExecutarNoContextoDoVenue::executar` ⇒ `SincronizarFiscalNoteAction::execute($referencia, 'webhook')`; `null` ⇒ `release()` com 30, 60, 120, 300 s (máximo 4 `release`, contados por `tentativas`) e depois `ignorado` `nota_desconhecida` + `Log::warning`;
  - `certificado.vencendo`: `RegistrarAlertaCertificadoAction::execute(Venue $venue, ?string $validoAte): void` dentro do contexto do venue;
  - `origem_tipo = transferencia`, evento `transferencia.concluida|transferencia.recusada`: zera `proxima_consulta_em` e chama `AcompanharTransferenciaNotaFlowsAction::execute($transferencia, 5)`; qualquer outro evento nessa origem ⇒ `ignorado` `evento_de_outra_origem`; evento `nota.*` em origem `transferencia` idem;
  - sucesso ⇒ `status = processado`, `processado_em = now()`.
  - exceção transitória (`NotaFlowsException::ehTransitoria()` ou conexão) ⇒ relança (retry da fila); exceção não transitória ⇒ `status = falhou` com `erro_codigo` estável e **não** relança.
  - `failed(Throwable $e)`: `status = falhou`, `Log::critical('notaflows.webhook.falha_permanente', ['evento_id', 'origem_tipo', 'erro_codigo'])` sem corpo.
- `App\Actions\NotaFlows\RegistrarAlertaCertificadoAction::execute(Venue $venue, ?string $validoAte): void` — `forceFill('certificado_alerta_vencimento_em', now())` e, com `validoAte` no formato `Y-m-d`, `certificado_valido_ate`; venue sem `VenueFiscalSettings` ⇒ no-op com `Log::warning`.
- `EnviarCertificadoNotaFlowsAction`: em sucesso, `certificado_alerta_vencimento_em = null` (restaura o estado sem alerta).
- Comando `notaflows:webhooks:varrer` (a cada 2 minutos, `onOneServer`, `withoutOverlapping`): eventos `recebido` com `recebido_em < now() - 120 s` e `tentativas = 0` ⇒ redespacha o job (no máximo 100 por execução); eventos `falhou` não são reprocessados automaticamente.
- Banner de certificado: `VenueFiscalController` (aba fiscal) e `DashboardController` passam `certificadoAlerta: ?string` (ISO) ao Inertia.

**Comportamento por modo:**
- Worker: define o contexto do venue com `executar` e restaura o anterior no `finally`.
- Job `sync` dentro de requisição (receptor em teste): ao final o contexto da requisição é idêntico ao inicial, inclusive quando a action lança.
- CLI (varredor): só redespacha, não toca contexto.
- Erro no meio: `release` não marca `falhou`; só a última tentativa decide.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| nota com `referencia` ainda desconhecida | `release` até 4×, depois `ignorado` | N/A | `nota_desconhecida` | `ProcessarWebhookNotaFlowsJobTest::test_webhook_antes_da_referencia_local_reprocessa` |
| vínculo sem venue | `ignorado` | N/A | `venue_inexistente` | `test_vinculo_sem_venue_ignora` |
| evento `nota.*` na origem transferência | `ignorado` | N/A | `evento_de_outra_origem` | `test_evento_de_outra_origem_ignorado` |
| provedor 5xx | relança (retry da fila) | 5xx | N/A | `test_erro_transitorio_relanca_e_mantem_recebido` |
| `vinculo_sem_escopo` (não transitório) | `falhou` sem relançar | 403 | `vinculo_sem_escopo` | `test_erro_nao_transitorio_marca_falhou` |
| `valido_ate` inválido | alerta sem alterar a data | N/A | N/A | `RegistrarAlertaCertificadoActionTest::test_valido_ate_invalido_so_sinaliza` |
| dispatch perdido | varredor reprocessa | N/A | N/A | `NotaFlowsWebhooksVarrerCommandTest::test_reprocessa_recebido_antigo` |

**Segurança e privilégio:** o job não recebe o corpo nem o segredo (só o id do evento). Logs só com ids e códigos estáveis. `nota.cancelada` nunca dispara efeito além de sincronizar (o cancelamento ativo é da fase-7).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsWebhookPontaAPontaTest::test_webhook_leva_nota_pendente_a_autorizada` | POST assinado na rota pública (fila `sync`) ⇒ nota `autorizada` com XML/PDF marcados | `postJson` assinado + `FakeNotaFlowsClient` | feature | falha se o job não for despachado ou se a assinatura não for exigida |
| `NotaFlowsWebhookPontaAPontaTest::test_webhook_rejeitada_exibe_motivo` | `nota.rejeitada` ⇒ `rejeitada` com motivo SEFAZ e `acoes.reemitir` verdadeiro | idem | feature | falha se o motivo se perder |
| `ProcessarWebhookNotaFlowsJobTest::test_dispatch_sincrono_preserva_contexto_da_requisicao` | contexto A antes/depois do job `sync`; B dentro | `dispatchSync` dentro de requisição simulada | feature | falha se o job limpar o contexto em vez de restaurar |
| `ProcessarWebhookNotaFlowsJobTest::test_dispatch_sincrono_que_falha_preserva_contexto` | idem com exceção | idem | feature | idem |
| `ProcessarWebhookNotaFlowsJobTest::test_entrega_duplicada_nao_reaplica` | 2 entregas iguais ⇒ 1 GET ao provedor | `postJson` ×2 | feature | falha se `unique(dedup_hash)` for removido |
| `ProcessarWebhookNotaFlowsJobTest::test_certificado_vencendo_marca_alerta` | `certificado_alerta_vencimento_em` preenchido; novo envio de certificado o zera | rota + `EnviarCertificadoNotaFlowsAction` | feature | falha se o alerta não for restaurado |
| `ProcessarWebhookNotaFlowsJobTest::test_evento_transferencia_aciona_acompanhar_e_retomada_fora_do_lock` | evento aciona o polling da transferência; `Retomar` fora do lock de transferência | rota de transferência + Fake | feature | falha se a retomada ocorrer dentro do lock |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='ProcessarWebhookNotaFlowsJobTest|NotaFlowsWebhookPontaAPontaTest|RegistrarAlertaCertificadoActionTest|NotaFlowsWebhooksVarrerCommandTest'` → todos verdes (≥ 16 testes).
- `vendor/bin/sail artisan schedule:list | grep notaflows:webhooks:varrer` → 1 linha.

**Não fazer:**
- Não usar o estado do corpo do webhook para atualizar a nota (D5).
- Não chamar `app()->forgetInstance('tenant')` ou equivalentes no job: o `finally` de `ExecutarNoContextoDoVenue` **restaura** o valor anterior.
- Não descartar evento `nota.*` quando a `referencia` ainda é desconhecida sem tentar de novo (D14).
- Não reativar webhook remoto ao receber evento de org transferida.
- Não reprocessar automaticamente eventos `falhou` (evita laço em erro permanente).

**Armadilhas:** P2 (listener/middleware que desfaz contexto na fila `sync`), P4 (estado estático entre testes: `Cache::flush` e `Carbon::setTestNow` no `setUp`/`tearDown`), P5 (testar a peça interna).

### T6.7 — Polling de reconciliação por venue

**Objetivo:** eventos perdidos (webhook desligado, segredo perdido, allowlist) são recuperados por consulta com backoff e respeito ao limite.

**Depende de:** T6.5, T6.6, D9.

**Contrato:**
- Comando `notaflows:notas:sincronizar {--reindexar}` (a cada minuto, `onOneServer()->withoutOverlapping()`): seleciona ≤ `sincronizacao.lote_venues` vínculos `Ativo` com `proxima_sincronizacao_em <= now()` e despacha `SincronizarNotasDoVenueJob($venueId)` por venue; `--reindexar` percorre os vínculos `Ativo` e recalcula a dica (mínimo de `fiscal_notes.proxima_sincronizacao_em` das notas `emSincronizacao()` com `referencia`; notas órfãs sem `proxima_sincronizacao_em` recebem `now()`), sem chamar o provedor.
- `App\Jobs\NotaFlows\SincronizarNotasDoVenueJob(string $venueId)`: `tries = 3`, `backoff() = [60, 300, 900]`, `WithoutOverlapping('sinc-venue:'.$venueId)`; dentro de `ExecutarNoContextoDoVenue::executar`: notas `emSincronizacao()` com `referencia` não nula, `sincronizacao_expirada_em IS NULL` e `proxima_sincronizacao_em <= now()`, `orderBy('proxima_sincronizacao_em')`, `limit(lote_notas)`; para cada uma `SincronizarFiscalNoteAction::execute(..., 'polling')`; `NotaFlowsLimiteException`/`NotaFlowsServidorException`/`NotaFlowsConexaoException` ⇒ **interrompe o venue neste tick** e reagenda **todas** as notas devidas para `now() + min(60 × 2^falhas, 3600)` (`falhas` = `tentativas_sync` da nota mais atrasada); `NotaFlowsAutenticacaoException`/`NotaFlowsProvisionamentoException` ⇒ idem e `Log::warning`; ao fim recalcula a dica do vínculo (mínimo restante ou `null`).
- `NotaFlowsOrganizacao::proxima_sincronizacao_em` é a única coluna lida pelo comando (consulta indexada).

**Comportamento por modo:**
- CLI: só seleciona e despacha.
- Worker: contexto do venue definido e restaurado por `executar`.
- Job `sync` dentro de requisição: N/A: o comando não roda dentro de requisição; o `Queue::fake`/`sync` do teste usa o caminho do worker.
- Erro no meio: nota que falhou mantém a dica da iteração anterior reagendada; as demais do lote não são perdidas (reagendadas ao interromper).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| provedor 429/5xx | interrompe o venue, reagenda com backoff | 429/5xx | N/A | `SincronizarNotasDoVenueJobTest::test_429_interrompe_e_reagenda_com_backoff` |
| credencial inválida/vínculo não operável | interrompe e loga, sem alterar estado | 401 | N/A | `test_credencial_invalida_interrompe_venue` |
| nota órfã sem dica | `--reindexar` define `now()` | N/A | N/A | `NotaFlowsNotasSincronizarCommandTest::test_reindexar_resgata_nota_orfa` |
| lote maior que 15 | só 15 consultas por tick | N/A | N/A | `test_respeita_lote_de_notas` |
| vínculo `suspenso`/`encerrado` | não despacha | N/A | N/A | `test_vinculo_inoperavel_nao_e_selecionado` |

**Segurança e privilégio:** só a credencial delegada do próprio venue; cada venue executa dentro do seu contexto (não há consulta cruzada entre bancos); nenhum dado fiscal em log.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsNotasSincronizarCommandTest::test_polling_recupera_evento_perdido` | nota `pendente` sem webhook chega a `autorizada` pelo comando agendado | `artisan notaflows:notas:sincronizar` + job `sync` + Fake | feature | falha se o comando não despachar o job |
| `NotaFlowsNotasSincronizarCommandTest::test_nao_consulta_notas_terminais_nem_expiradas` | `Http`/Fake sem requisição para `autorizada` e expirada | idem | feature | falha se o filtro por `emSincronizacao()` for removido |
| `SincronizarNotasDoVenueJobTest::test_dica_recalculada_ao_fim` | dica do vínculo = próximo devido ou `null` | job direto no worker | feature | falha se a dica não for recalculada |
| `SincronizarNotasDoVenueJobTest::test_nao_vaza_entre_venues` | venue A não consulta nota do venue B (referência de outro venue ⇒ não encontrada) | job com dois venues | feature | falha se `executar` não trocar a conexão |
| `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | comando minuto-a-minuto com `onOneServer` e `withoutOverlapping` | `Schedule` | feature | falha se `onOneServer` for removido |
| `SincronizarNotasDoVenueJobTest::test_429_interrompe_e_reagenda_com_backoff` e demais da tabela | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsNotasSincronizarCommandTest|SincronizarNotasDoVenueJobTest|AgendamentoNotaFlowsFase6Test'` → todos verdes (≥ 10 testes).
- `vendor/bin/sail artisan schedule:list | grep notaflows:notas:sincronizar` → 1 linha com `* * * * *`.

**Não fazer:**
- Não varrer todos os bancos de venue a cada tick (usar a dica saas, D9).
- Não ultrapassar 15 consultas por venue por tick nem paralelizar o mesmo venue (o `WithoutOverlapping` garante).
- Não continuar o lote após 429/5xx (agrava o throttle).
- Não consultar `autorizada` (D-4).

**Armadilhas:** P1 (estado compartilhado do contexto do venue em worker), P20 (comando padrão que quebra operação: conexão operacional certa), P26 (dívida D-4 com dono).

### T6.8 — Download de XML e PDF (proxy sob demanda)

**Objetivo:** o operador baixa XML/PDF da nota autorizada pelo Neurabar sem armazenar o documento nem expor URL assinada.

**Depende de:** T6.1, T6.5, D6.

**Contrato:**
- `App\Http\Controllers\FiscalNote\NotaDocumentoController::xml(FiscalNote $fiscalNote, NotaFlowsNotasApi $api, NotaFlowsCredencialResolver $resolver): Response` e `::pdf(...)`: pré-condições (todas, nesta ordem): `referencia` não nula; `estado` ∈ {`Autorizada`, `Cancelada`, `EmContingencia`}; `documento_xml`/`documento_pdf` do tipo pedido `true` — qualquer falha ⇒ `409 {"codigo":"documento_indisponivel"}`; baixa por `baixarXml`/`baixarPdf` com `principalDoVenue(app('tenant'))`; resposta `200` com `Content-Type` do provedor validado, `Content-Disposition: attachment; filename="nfce-{numero ?? referencia}.xml|pdf"` (filename só `[A-Za-z0-9._-]`), `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`; `AuditLogger::record('fiscal_note.documento_baixado', $nota, null, ['tipo' => 'xml|pdf'])`.
- Rotas: `GET /fiscal-note/notas/{fiscalNote}/xml` (name `fiscal-note.notas.xml`) e `.../pdf` (name `fiscal-note.notas.pdf`) dentro do grupo `fiscal-note` de `routes/web/operational.php`, com `->middleware('throttle:30,1')`.
- Mapeamento de erros: `NotaFlowsNaoEncontradoException` ⇒ 409 `documento_indisponivel`; `NotaFlowsProtocoloException` `documento_resposta_invalida` ⇒ 502; `NotaFlowsLimiteException`/`NotaFlowsServidorException`/`NotaFlowsConexaoException`/`NotaFlowsAutenticacaoException` ⇒ 503 `documento_temporariamente_indisponivel` + `Retry-After: 10`; `NotaFlowsProvisionamentoException` ⇒ 409 `vinculo_indisponivel`.
- Botões de download em `FiscalNote/Index.vue` (T6.10) usam `<a href=... download>`; o JSON de erro é só para clientes `expectsJson()`.

**Comportamento por modo:**
- HTTP: sem estado compartilhado além do contexto do venue já definido por `SetVenueContext`.
- Job/CLI: N/A: rota HTTP apenas.
- Erro no meio: nada persistido, nada em disco/cache (nenhum `Storage::put`).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| nota sem `referencia` | recusa | 409 | `documento_indisponivel` | `NotaDocumentoControllerTest::test_sem_referencia_409` |
| nota `pendente`/`rejeitada` | recusa sem chamar o provedor | 409 | `documento_indisponivel` | `test_estado_sem_documento_409_sem_http` |
| flag `documento_pdf=false` | recusa | 409 | `documento_indisponivel` | `test_flag_do_documento_falso_409` |
| provedor devolve `text/html` | recusa | 502 | `documento_resposta_invalida` | `test_content_type_invalido_502` |
| provedor 503/429 | recusa amigável | 503 | `documento_temporariamente_indisponivel` | `test_provedor_indisponivel_503_com_retry_after` |
| nota de outro venue | não encontrada | 404 | N/A | `test_nota_de_outro_venue_404` |
| usuário sem papel | recusa | 403 | N/A | `test_papel_sem_permissao_403` |

**Segurança e privilégio:** só `owner`/`general_manager` com módulo `fiscal_note` (grupo existente); o documento nunca é gravado em disco, cache, log ou `AuditLog`; a URL assinada do provedor nunca é exposta ao navegador (o servidor segue o redirect); `Content-Disposition: attachment` + `nosniff` impedem renderização inline de conteúdo do provedor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaDocumentoControllerTest::test_baixa_xml_e_pdf_com_cabecalhos_seguros` | corpo igual ao do provedor, `attachment`, `no-store`, `nosniff`, nome sanitizado | `get` autenticado + Fake | feature | falha se faltar `nosniff` ou se o nome vier do provedor sem sanitizar |
| `NotaDocumentoControllerTest::test_nao_armazena_documento` | `Storage::fake()` e cache sem nenhum arquivo/chave novos | idem | feature | falha se o controller gravar o documento |
| `NotaDocumentoControllerTest::test_auditoria_sem_conteudo` | `AuditLog` tem o tipo e não o conteúdo | idem | feature | falha se o conteúdo entrar no log |
| `NotaDocumentoControllerTest::test_redirect_de_url_assinada_nao_expoe_url_ao_cliente` | resposta não contém a URL assinada | `Http::fake` com 302 | feature | falha se o `Location` do provedor chegar ao cliente |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaDocumentoControllerTest` → todos verdes (≥ 11 testes).
- `vendor/bin/sail artisan route:list --name=fiscal-note.notas` → inclui `fiscal-note.notas.xml` e `fiscal-note.notas.pdf` (`GET`) com `throttle:30,1`.

**Não fazer:**
- Não devolver a URL assinada ao navegador nem fazer redirect para ela (D6).
- Não salvar o documento em `storage`/banco/cache.
- Não usar o `Content-Type` do provedor sem validar a lista (T6.1) nem servir `inline`.
- Não liberar download para `pendente`/`rejeitada` mesmo que o provedor responda.

**Armadilhas:** P14 (nome de arquivo vindo do provedor sem formato validado), P12 (estado/flag ausentes tratados como indisponível, não como erro 500), P24 (rota testada por HTTP, não só pelo `NotaFlowsNotasApi`).

### T6.9 — Webhook de transferência (`webhook_url` + segredo + receptor)

**Objetivo:** pedidos novos de transferência pedem o webhook de resultado, guardam o segredo devolvido uma única vez e usam o receptor da T6.4; pedidos antigos seguem só no polling.

**Depende de:** T6.1, T6.2, T6.4, T6.6, D10.

**Contrato:**
- `NotaFlowsTransferenciasApi::solicitar(string $chave, string $documento, array $escopos, ?string $webhookUrl = null): array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string, segredo_assinatura: ?string}` — com `$webhookUrl` não nulo o corpo ganha `webhook_url` (somente nesse caso; sem a chave quando nulo); `segredo_assinatura` devolvido do 202 (nulo no replay); `$webhookUrl` que não começa com `https://` ⇒ `NotaFlowsRequisicaoInvalidaException` (`webhook_url_invalida`).
- `IniciarTransferenciaNotaFlowsAction::criarPedido`: grava `webhook_habilitado = (config('notaflows.webhook.base_url') non-empty)`; `enviarPedido`: `$webhookUrl = $transferencia->webhook_habilitado ? base_url.'/api/notaflows/webhooks/transferencias/'.$transferencia->id : null`; `persistirAceite`: se `segredo_assinatura` presente e `webhook_segredo` local nulo ⇒ `forceFill('webhook_segredo', ...)` **no mesmo update** do aceite; se ausente (replay) ⇒ não altera.
- `AcompanharTransferenciaNotaFlowsAction`: ao chegar a estado final (ou `concluida` retomada) `forceFill('webhook_segredo', null)` junto com `venue_aberta_id = null` (restaura o estado sem segredo guardado).
- Atualizar o comentário/README `contracts/README.md`: seção "Rotas da fase-9" passa a dizer que o corpo leva `webhook_url` quando habilitado e que o segredo é guardado criptografado.
- Dívida D-5 da fase-9 (org transferida precisa de webhook novo): coberta por T6.3 (vínculo novo/`ativo` sem webhook registra).

**Comportamento por modo:**
- HTTP (backoffice Provisionar): como hoje; o corpo muda só para pedidos novos.
- CLI (`acompanhar`): inalterado; o evento só adianta a consulta (T6.6).
- Job `sync`/worker: N/A: sem job novo nesta tarefa.
- Erro no meio: `503 webhooks_chave_ausente` do provedor segue o `falharComBackoff` existente (corpo e chave inalterados); nada é gravado de segredo.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `base_url` ausente | `webhook_habilitado = false`, POST sem `webhook_url` | N/A | N/A | `IniciarTransferenciaNotaFlowsActionTest::test_sem_base_url_nao_envia_webhook_url` |
| pedido antigo (`webhook_habilitado=false`) | re-POST sem `webhook_url`, mesma chave | N/A | N/A | `test_pedido_legado_nao_muda_corpo_do_repost` |
| 202 com segredo | grava criptografado no mesmo update | 202 | N/A | `test_segredo_do_202_e_gravado_criptografado` |
| replay sem segredo | segue sem segredo; sem erro | 200 | N/A | `test_replay_sem_segredo_nao_falha_e_nao_apaga` |
| `503 webhooks_chave_ausente` | backoff do pedido | 503 | `webhooks_chave_ausente` | `test_503_webhooks_chave_ausente_usa_backoff` |
| estado final | segredo apagado da linha | N/A | N/A | `AcompanharTransferenciaNotaFlowsActionTest::test_estado_final_apaga_segredo_de_webhook` |

**Segurança e privilégio:** `webhook_segredo` criptografado, oculto, nunca em log/resposta; só o receptor (T6.4) e a action de aceite o leem; a URL com o id da transferência (UUID) não é segredo. Evento `transferencia.*` jamais decide estado (D5): só dispara o GET autoritativo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `GatilhoTransferenciaProvisionamentoTest::test_corpo_do_post_tem_webhook_url_quando_habilitado` (substitui `test_corpo_do_post_nao_tem_webhook_url`, que passa a valer só para `webhook_habilitado=false`) | corpo do POST contém `webhook_url` correto só quando habilitado | `Provisionar` + `FakeNotaFlowsClient::requisicoes()` | feature | falha se `webhook_url` for enviado com `base_url` vazio |
| `NotaFlowsTransferenciasApiTest::test_solicitar_envia_webhook_url_somente_quando_informado` | chave `webhook_url` ausente quando nulo | `Http::fake` | feature | falha se enviar `null` |
| `NotaFlowsTransferenciasApiTest::test_webhook_url_http_recusada` | `http://` ⇒ exceção local | idem | feature | falha se aceitar `http` |
| `FluxoTransferenciaPontaAPontaTest::test_evento_concluida_acelera_e_retoma` | POST assinado `transferencia.concluida` ⇒ vínculo retomado, webhook do vínculo despachado para registro | rota pública + Fake | feature | falha se a assinatura do vínculo fosse aceita na rota de transferência |
| testes da tabela de erros acima | cada linha | idem | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='GatilhoTransferenciaProvisionamentoTest|NotaFlowsTransferenciasApiTest|IniciarTransferenciaNotaFlowsActionTest|AcompanharTransferenciaNotaFlowsActionTest|FluxoTransferenciaPontaAPontaTest'` → todos verdes, sem remover testes existentes (o único renomeado é o citado).
- `grep -n "webhook_url" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha.

**Não fazer:**
- Não enviar `webhook_url` em pedidos já criados antes da migration (mudaria o hash e geraria `409 chave_idempotencia_reutilizada`).
- Não remover `webhook_url` do corpo ao receber `503` (corpo e chave devem permanecer estáveis).
- Não apagar o teste `test_corpo_do_post_nao_tem_webhook_url`: reescrevê-lo como caso `webhook_habilitado=false`.
- Não tratar o evento de transferência como autoritativo.

**Armadilhas:** P10 (assinatura de `solicitar` mudou: atualizar todos os chamadores e fakes), P11 (regra "corpo estável por chave" só documentada → vira teste `test_pedido_legado_nao_muda_corpo_do_repost`).

### T6.10 — Painel: estados, motivo, documentos, atualização manual e alerta de certificado

**Objetivo:** o operador vê estado terminal, motivo de rejeição, baixa XML/PDF, atualiza manualmente e é avisado do vencimento do certificado.

**Depende de:** T6.5, T6.6, T6.8.

**Contrato:**
- `resources/js/Pages/FiscalNote/Index.vue`: badge e filtro para os 7 estados novos; coluna/linha com `numero`, `chave_acesso` (copiável), `motivo_provedor` em `{{ }}` (nunca `v-html`); botões `XML`/`PDF` (`<a :href="route('fiscal-note.notas.xml', nota.id)" download>`) só quando `nota.acoes.baixar`; botão "Update" (`POST route('fiscal-note.notas.sincronizar')`) só quando `nota.acoes.sincronizar`; `Reissue` já existente aparece para `rejeitada`; aviso "synchronization expired" quando `nota.sincronizacao_expirada`; banner "Digital certificate expiring" quando `certificadoAlerta` não nulo, com link para a aba fiscal.
- Aba fiscal de Settings (`VenueFiscalController::edit`): mesma prop `certificadoAlerta` e banner.
- `DashboardController::index`: `contagens` já itera `FiscalNoteEstado::cases()` (os novos estados entram sozinhos); adiciona `certificadoAlerta`.
- Traduções: chaves em inglês literal nos `.vue`; adicionar em **todos** os locales existentes (`en`, `es`, `pt`) em `resources/translations/{locale}/FiscalNotes.json` e `Fiscal.json` (estados, botões, banner, mensagens de erro de download e de sincronização); mensagens do backend permanecem em inglês (`NotaFlowsMensagensEmissao::paraCodigo` ganha os códigos `documento_indisponivel`, `documento_resposta_invalida`, `documento_temporariamente_indisponivel`, `sincronizacao_nao_permitida`, `provedor_indisponivel`).
- Sem dependências de pacote novas.

**Comportamento por modo:** N/A: só apresentação; sem estado compartilhado novo.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| estado novo sem tradução em algum locale | teste de tradução falha | N/A | N/A | `FiscalNotesTraducoesTest::test_todos_os_estados_tem_traducao` |
| `motivo_provedor` com HTML | exibido escapado | N/A | N/A | `FiscalNoteDashboardTest::test_motivo_do_provedor_chega_como_texto` |
| venue sem alerta | sem banner (`certificadoAlerta = null`) | N/A | N/A | `FiscalNoteDashboardTest::test_sem_alerta_de_certificado` |

**Segurança e privilégio:** mesmos papéis do grupo `fiscal-note`; nenhum segredo, chave de webhook ou URL assinada em props Inertia (teste de props).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalNoteDashboardTest::test_props_trazem_estados_novos_documentos_e_alerta` | `contagens` com 7 estados novos; recurso com `acoes.baixar`; `certificadoAlerta` | `get` Inertia (`assertInertia`) | feature | falha se `contagens` não incluir `autorizada` |
| `FiscalNoteDashboardTest::test_props_nao_vazam_segredo_nem_url` | props sem `webhook_segredo`/URL assinada | idem | feature | falha se o recurso expuser campo do vínculo |
| `FiscalNotesTraducoesTest::test_todos_os_estados_tem_traducao` | `en`/`es`/`pt` com as chaves novas | leitura dos JSON | unit | falha se faltar chave em um locale |
| `FiscalNoteDashboardTest::test_filtro_por_estado_autorizada` | `?estado=autorizada` filtra | `get` | feature | falha se o filtro usar lista antiga |
| `vendor/bin/sail npm run build` | compilação do Vue | build | local | falha se houver erro de template |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest|FiscalNotesTraducoesTest|FiscalCatalogTraducoesTest'` → todos verdes (≥ 8 testes).
- `vendor/bin/sail npm run build` → código de saída 0.

**Não fazer:**
- Não usar `v-html` para `motivo_provedor`.
- Não inventar texto em português no backend (i18n é do frontend).
- Não esconder estados novos no filtro; não renomear chaves existentes em `FiscalNotes.json`.

**Armadilhas:** P23 (requisito de formato — nome de arquivo e escape — sem teste), P24 (props só no unitário).

### T6.11 — Smoke de webhook, documentação do contrato e operação

**Objetivo:** existe um comando reproduzível que valida em homologação o webhook ponta a ponta (premissas P1 e do download) e a documentação operacional da fase.

**Depende de:** T6.3 a T6.10.

**Contrato:**
- `App\Console\Commands\NotaFlowsSmokeWebhookCommand` (`notaflows:smoke-webhook {venue} {--registrar} {--testar} {--nota=}`): exige driver real (`config('notaflows.driver')` ≠ fake) e `base_url` https; `--registrar` roda `RegistrarWebhookNotaFlowsAction`; `--testar` chama `POST /v1/webhooks/{referencia}/testar` e aguarda até 60 s um `NotaFlowsWebhookEvento` do vínculo, imprimindo `evento`, `referencia` e as **chaves** (não os valores) do corpo recebido para confirmar P1; `--nota=<uuid da FiscalNote>` consulta, sincroniza e baixa XML/PDF mostrando só `Content-Type` e tamanho. Nunca imprime segredo, corpo ou URL assinada. Falha com código de saída ≠ 0 quando uma etapa falha.
- `docs/plans/notaflows/contracts/README.md`: seção "Rotas da fase-6" (webhooks, consulta, download, formato de entrega P1 assumido e a ser confirmado) e "como validar P1".
- `docs/plans/notaflows/fase-6-sincronizacao-webhook-progress.md` é criado pela implementação (não por este plano).
- Runbook curto em `docs/plans/notaflows/fase-6-runbook-webhook.md` **apenas** se o usuário pedir (regra do repositório: sem documentação não solicitada); o roteiro de smoke fica na seção 12 deste plano.

**Comportamento por modo:**
- CLI: o comando é manual; não está no agendador.
- HTTP/Job: N/A.
- Erro no meio: cada etapa imprime sucesso/falha e o comando segue só se `--registrar` e `--testar` passaram.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| driver fake | recusa (exit ≠ 0) | N/A | N/A | `NotaFlowsSmokeWebhookCommandTest::test_recusa_com_driver_fake` |
| `base_url` ausente | recusa | N/A | N/A | `test_recusa_sem_base_url` |
| venue sem vínculo ativo | recusa | N/A | N/A | `test_recusa_sem_vinculo_ativo` |
| saída | não contém segredo nem corpo | N/A | N/A | `test_saida_nao_vaza_segredo_nem_corpo` |

**Segurança e privilégio:** só operador via CLI; sem segredo na saída; execução somente em homologação (RD8).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSmokeWebhookCommandTest::test_registrar_e_testar_com_gateway_programado` | com o contrato programado (driver forçado por teste), o comando registra e identifica o evento recebido | `artisan` | feature | falha se o comando imprimir o segredo |
| `NotaFlowsSmokeWebhookCommandTest::test_recusa_com_driver_fake` e demais da tabela | cada linha | `artisan` | feature | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeWebhookCommandTest` → todos verdes (≥ 4 testes).
- `vendor/bin/sail artisan notaflows:smoke-webhook --help` → lista as opções `--registrar`, `--testar`, `--nota`.

**Não fazer:**
- Não rodar o smoke contra produção (RD8) nem agendá-lo.
- Não imprimir valores do corpo recebido, só as chaves.
- Não criar o runbook sem pedido do usuário.

**Armadilhas:** P21 (ambiente não reproduzível: o roteiro humano precisa de URL pública e allowlist), P26 (pendência externa com dono — dívida D-6).

## 7. Ordem de execução e dependências

```
T6.1 ──▶ T6.2 ──▶ T6.3 ──▶ T6.4 ──▶ T6.6 ──▶ T6.7
           │                 │         ▲
           │                 └──▶ T6.9 │
           └──▶ T6.5 ────────────────┬─┘
                    └──▶ T6.8 ──▶ T6.10 ──▶ T6.11
```

Sequência: T6.1 → T6.2 → (T6.3, T6.5 em paralelo) → T6.4 → T6.6 → T6.7; T6.8 depois de T6.5; T6.9 depois de T6.6; T6.10 depois de T6.8; T6.11 por último. Paralelo real: T6.3 com T6.5; T6.7 com T6.8 e T6.9.

## 8. Critérios de saída

- [x] Suíte completa verde e sem regressão — verificação: `vendor/bin/sail composer qa` → exit 0, contagem ≥ contagem de partida + 80 (registrar a de partida no progress file).
- [x] Suíte NotaFlows verde — verificação: `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → 0 falhas.
- [x] Receptor valida HMAC por organização e recusa o resto com a mesma resposta — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsWebhookControllerTest` → ≥ 14 verdes, incluindo `test_vinculo_inexistente_responde_igual_ao_segredo_errado` e `test_assinatura_valida_com_corpo_adulterado_401`.
- [x] Dedup at-least-once — verificação: `vendor/bin/sail artisan test --compact --filter='test_duplicado_nao_despacha_segunda_vez|test_entrega_duplicada_nao_reaplica'` → 2 verdes.
- [x] Nota chega a estado terminal por webhook e por polling — verificação: `vendor/bin/sail artisan test --compact --filter='test_webhook_leva_nota_pendente_a_autorizada|test_polling_recupera_evento_perdido'` → 2 verdes.
- [x] Estado nunca regride e conflito terminal é registrado — verificação: `vendor/bin/sail artisan test --compact --filter='test_nao_regride_estado_terminal|test_conflito_terminal_mantem_estado_e_loga_critico|test_duas_sincronizacoes_concorrentes_nao_regridem'` → 3 verdes.
- [x] Rejeição SEFAZ visível e reemitível — verificação: `vendor/bin/sail artisan test --compact --filter='test_webhook_rejeitada_exibe_motivo|test_reemite_apos_rejeitada_com_referencia'` → 2 verdes.
- [x] Download de XML/PDF sem armazenar e sem expor URL assinada — verificação: `vendor/bin/sail artisan test --compact --filter=NotaDocumentoControllerTest` → ≥ 11 verdes.
- [x] Segredos de webhook criptografados e fora de log/props — verificação: `vendor/bin/sail artisan test --compact --filter='test_segredo_criptografado_e_oculto|test_resposta_nao_vaza_segredo_nem_corpo|test_props_nao_vazam_segredo_nem_url|test_saida_nao_vaza_segredo_nem_corpo'` → 4 verdes.
- [x] Registro/recuperação do webhook (recriar, nunca reativar) — verificação: `vendor/bin/sail artisan test --compact --filter='RegistrarWebhookNotaFlowsActionTest|VerificarWebhooksNotaFlowsActionTest'` → ≥ 11 verdes.
- [x] Transferência envia `webhook_url`, guarda o segredo e processa o evento — verificação: `vendor/bin/sail artisan test --compact --filter='test_corpo_do_post_tem_webhook_url_quando_habilitado|test_segredo_do_202_e_gravado_criptografado|test_evento_concluida_acelera_e_retoma|test_pedido_legado_nao_muda_corpo_do_repost'` → 4 verdes.
- [x] `certificado.vencendo` sinaliza e o novo certificado restaura o estado sem alerta — verificação: `vendor/bin/sail artisan test --compact --filter=test_certificado_vencendo_marca_alerta` → 1 verde.
- [x] Contexto do venue restaurado no job `sync` e em falha — verificação: `vendor/bin/sail artisan test --compact --filter='test_dispatch_sincrono_preserva_contexto_da_requisicao|test_dispatch_sincrono_que_falha_preserva_contexto'` → 2 verdes.
- [x] Agendamentos com `onOneServer` e sem sobreposição — verificação: `vendor/bin/sail artisan test --compact --filter=AgendamentoNotaFlowsFase6Test` → verde; `vendor/bin/sail artisan schedule:list | grep -c "notaflows:notas:sincronizar\|notaflows:webhooks:"` → `3`.
- [x] **Controle negativo:** a suíte falha sem HMAC, sem `unique(dedup_hash)`, sem rank monotônico, sem `lockForUpdate`, com o `GET` dentro da transação, com `reativar`, com `webhook_url` em pedido legado e com `Authorization` repassado em redirect — verificação: experimentos de remoção (protocolo de revisão, item 3) com os testes `test_assinatura_valida_com_corpo_adulterado_401`, `test_duplicado_nao_despacha_segunda_vez`, `test_nao_regride_estado_terminal`, `test_http_fora_da_transacao_e_aplicacao_sob_lock`, `test_verificar_recria_quando_remoto_desativado_e_nunca_reativa`, `test_pedido_legado_nao_muda_corpo_do_repost`, `test_redirect_para_outro_host_nao_reenvia_authorization` falhando.
- [x] Migrations idempotentes e reversíveis — verificação: `vendor/bin/sail artisan test --compact --filter=MigrationsFase6Test` → verde; `vendor/bin/sail artisan migrate:status | grep -c 2026_12_31` → `5`.
- [x] Front compila e estados traduzidos — verificação: `vendor/bin/sail npm run build` → exit 0; `vendor/bin/sail artisan test --compact --filter=FiscalNotesTraducoesTest` → verde.
- [x] Formatação — verificação: `vendor/bin/sail bin pint --dirty --format agent` → sem alterações pendentes após a execução.
- [x] Documentação do contrato atualizada — verificação: `grep -n "fase-6" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha.
- [ ] **Smoke real em homologação (evidência humana, premissa externa D-6):** webhook registrado, evento de teste recebido (confirma P1) e uma NFC-e real chega a `autorizada` por webhook, com XML/PDF baixados — verificação: saída de `vendor/bin/sail artisan notaflows:smoke-webhook <venue> --registrar --testar --nota=<id>` → exit 0 com `Content-Type` `application/xml` e `application/pdf`; sem a evidência a fase fica com a pendência declarada.

**Definição de pronto:** todos os critérios acima marcados pela revisão com evidência (o smoke pode permanecer como pendência humana declarada), spec e índice do roadmap com `Status` atualizado só pela `venus-revisa-plano`, nenhum teste existente removido e nenhuma dependência de pacote nova.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Corpo real do evento diferente da premissa P1 | D5: só `referencia` é essencial; o resto é tolerante; smoke confirma | `ExtratorEventoWebhookTest::test_formas_do_corpo`; smoke T6.11 |
| Webhook chega antes de a nota local ter `referencia` | D14: `release` com backoff; polling cobre depois | `test_webhook_antes_da_referencia_local_reprocessa` |
| Segredo de webhook perdido ou replay sem segredo | D3: desativar remoto e recriar com nova chave | `test_replay_sem_segredo_recria_com_nova_chave` |
| Allowlist de domínio da plataforma bloqueia o host do Neurabar | `BloqueadoAllowlist` sinalizado; polling reconcilia; verificação diária retenta; item do smoke | `test_allowlist_bloqueia_e_sinaliza` |
| Org transferida: webhooks da org desativados pela execução | `verificar` ⇒ `recriar` com URL do próprio vínculo; nunca reativa | `test_verificar_recria_quando_remoto_desativado_e_nunca_reativa` |
| Entrega fora de ordem / concorrência webhook × polling | D8 rank + `lockForUpdate` | `test_duas_sincronizacoes_concorrentes_nao_regridem` |
| Polling martela a API e estoura limite | lote 15/venue/min, backoff, interrupção no 429 | `test_429_interrompe_e_reagenda_com_backoff`, `test_respeita_lote_de_notas` |
| Download com URL assinada vaza credencial no redirect | cliente não reenvia `Authorization` a outro host | `test_redirect_para_outro_host_nao_reenvia_authorization` |
| Download sem armazenamento depende da disponibilidade da NotaFlows | 503 amigável com `Retry-After`; dívida D-9 | `test_provedor_indisponivel_503_com_retry_after` |
| Replay de entrega antiga assinada | janela de 300 s + dedup durável | `test_timestamp_fora_da_janela_401`, `test_duplicado_nao_despacha_segunda_vez` |
| Receptor público como alvo de abuso | HMAC antes de parsear, limite de corpo, `throttle` por vínculo+IP, 401 uniforme | `test_corpo_grande_demais_413_sem_consultar_banco`, `test_throttle_por_vinculo_isolado` |
| Pedido de transferência já criado sem webhook | `webhook_habilitado=false`, polling continua | `test_pedido_legado_nao_muda_corpo_do_repost` |
| Nota `indeterminada` presa | polling com teto de 3600 s; vida máxima de 7 dias e aviso no painel | `test_vida_maxima_expira_polling` |
| `NOTA_FLOWS_WEBHOOK_BASE_URL` ausente em produção | falha explícita visível (`webhook_base_url_ausente`), sem derrubar o boot | `test_base_url_ausente_falha_sem_chamar_provedor` |

## 10. Dívidas e pendências

| Item | Dono / fase | Observação |
|---|---|---|
| D-1: evento `evento.registrado` (CCe/inutilização) | fase futura (pós-MLP, RD6) | não assinado no registro |
| D-2: notificação ativa (e-mail/push) de rejeição, certificado e falha de webhook | Neurabar, fase futura (produto) | hoje só sinalização no painel e logs |
| D-3: reemissão após `denegada`/`erro` e fluxo "Consultar/reconciliar" (`POST /v1/nfce/{ref}/consultar`, escopo `notas:emitir`) | Neurabar, fase-7 ou posterior | exige decisão fiscal; hoje só `rejeitada` reemite |
| D-4: polling de notas `autorizada` para detectar cancelamento externo com webhook perdido | fase-7 | o cancelamento feito pelo Neurabar atualiza o estado direto |
| D-5: rotação do segredo de webhook | NotaFlows (inexistente) | recuperação = recriar (D3) |
| D-6: smoke real com URL pública, allowlist e confirmação de P1 (corpo do evento) e do formato do download (binário × redirect) | humano (Neurabar + NotaFlows), pré-G3 | premissa externa do roadmap §10 |
| D-7: regra "não persistir corpo/segredo em log" é verificada por teste (`test_resposta_nao_vaza_segredo_nem_corpo`), mas não por análise estática | Neurabar, fase futura | sem regra de lint |
| D-8: cancelamento de pedido de transferência pela UI (D-1 da fase-9) | fase-9 follow-up | fora desta fase |
| D-9: cópia local de XML/PDF (retenção fiscal no Neurabar) | produto, fase futura | exige armazenamento por venue e política de retenção |
| D-10: segredo de webhook de transferência perdido no replay | aceita (polling cobre) | documentado em D10 |

## 11. Rastreabilidade e evidência

> Evidência da revisão (2026-12-29): cada teste nomeado abaixo **existe e passa** — `verificar_spec.py --testes` confere 90 testes nomeados (1 "ausente" é falso positivo: a linha 847 cita um comando `grep`, não um teste); suíte NotaFlows `777 passed (7359 assertions)` e suíte completa `4 skipped, 1832 passed (14495 assertions)` verdes; filtros específicos dos critérios de saída executados e verdes (contagens no [code review](fase-6-sincronizacao-webhook-code-review.md)).

| Requisito | Tarefa | Artefato (arquivo/classe) | Teste | Evidência |
|---|---|---|---|---|
| Registrar webhook por org com `Idempotency-Key`, segredo 1× criptografado | T6.1, T6.3 | `NotaFlowsWebhooksApi::criar`, `RegistrarWebhookNotaFlowsAction` | `NotaFlowsWebhooksApiTest::test_criar_201_devolve_segredo_e_replay_nao`, `RegistrarWebhookNotaFlowsActionTest::test_registra_201_grava_segredo_criptografado_e_ativo` | ✓ verde (2026-12-29) |
| Recuperar segredo perdido / replay sem segredo (recriar) | T6.3 | `RegistrarWebhookNotaFlowsAction` (passo 6) | `RegistrarWebhookNotaFlowsActionTest::test_replay_sem_segredo_recria_com_nova_chave` | ✓ verde (2026-12-29) |
| Nunca reativar webhook remoto; recriar org transferida | T6.3 | `VerificarWebhooksNotaFlowsAction` | `VerificarWebhooksNotaFlowsActionTest::test_remoto_desativado_vira_recriar_e_nunca_reativa` | ✓ verde (2026-12-29) |
| Allowlist de domínio sinalizada | T6.3 | `NotaFlowsWebhookEstado::BloqueadoAllowlist` | `RegistrarWebhookNotaFlowsActionTest::test_allowlist_bloqueia_e_sinaliza` | ✓ verde (2026-12-29) |
| Despachar registro depois de liberar o lock do vínculo | T6.3 | `ProvisionarOrganizacaoNotaFlowsAction` | `RegistrarWebhookNotaFlowsJobTest::test_provisionar_despacha_registro_apos_liberar_lock` | ✓ verde (2026-12-29) |
| Limpar webhook local ao encerrar o vínculo | T6.3 | `EncerrarVinculoNotaFlowsAction` | `EncerrarVinculoNotaFlowsActionTest::test_encerrar_limpa_webhook_local` | ✓ verde (2026-12-29) |
| Verificação diária agendada | T6.3 | comando `notaflows:webhooks:verificar` | `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | ✓ verde (2026-12-29) |
| Validar HMAC `t.corpo` por organização | T6.4 | `AssinaturaWebhook`, `ReceberWebhookNotaFlowsAction` | `NotaFlowsWebhookControllerTest::test_assinatura_usa_timestamp_ponto_corpo`, `test_assinatura_valida_com_corpo_adulterado_401` | ✓ verde (2026-12-29) |
| Recusar sem revelar existência | T6.4 | `NotaFlowsWebhookController` | `NotaFlowsWebhookControllerTest::test_vinculo_inexistente_responde_igual_ao_segredo_errado` | ✓ verde (2026-12-29) |
| Rejeitar replay fora da janela | T6.4 | `AssinaturaWebhook::verificar` | `NotaFlowsWebhookControllerTest::test_timestamp_fora_da_janela_401` | ✓ verde (2026-12-29) |
| Dedup at-least-once | T6.2, T6.4 | `NotaFlowsWebhookEvento`, `unique(dedup_hash)` | `ReceberWebhookNotaFlowsActionTest::test_duplicado_nao_despacha_segunda_vez` | ✓ verde (2026-12-29) |
| Limitar corpo e taxa por vínculo | T6.4 | rota + `RateLimiter::for('notaflows-webhook')` | `NotaFlowsWebhookControllerTest::test_corpo_grande_demais_413_sem_consultar_banco`, `test_throttle_por_vinculo_isolado` | ✓ verde (2026-12-29) |
| Não vazar segredo/corpo | T6.4 | controller/action | `NotaFlowsWebhookControllerTest::test_resposta_nao_vaza_segredo_nem_corpo` | ✓ verde (2026-12-29) |
| Consultar a nota como verdade (D5) | T6.1, T6.5 | `NotaFlowsNotasApi::consultar`, `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionTest::test_pendente_vira_autorizada_com_dados_fiscais` | ✓ verde (2026-12-29) |
| Estados terminais e não-terminais (D7) | T6.2, T6.5 | `FiscalNoteEstado` | `FiscalNoteEstadoSincronizacaoTest::test_ranque_e_mapeamento_do_provedor`, `SincronizarFiscalNoteActionTest::test_em_contingencia_nao_e_terminal_e_reagenda` | ✓ verde (2026-12-29) |
| Nunca regredir estado (D8) | T6.5 | `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionTest::test_nao_regride_estado_terminal`, `test_duas_sincronizacoes_concorrentes_nao_regridem` | ✓ verde (2026-12-29) |
| Estado desconhecido do provedor falha fechado | T6.5 | `FiscalNoteEstado::doProvedor` | `SincronizarFiscalNoteActionTest::test_estado_desconhecido_nao_altera_estado` | ✓ verde (2026-12-29) |
| HTTP fora da transação, aplicação sob lock | T6.5 | `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionTest::test_http_fora_da_transacao_e_aplicacao_sob_lock` | ✓ verde (2026-12-29) |
| Rejeição SEFAZ visível e reemissão após rejeitada | T6.2, T6.5, T6.6 | `ReemitirNfceAction`, `FiscalNoteResource` | `NotaFlowsWebhookPontaAPontaTest::test_webhook_rejeitada_exibe_motivo`, `ReemitirNfceActionTest::test_reemite_apos_rejeitada_com_referencia` | ✓ verde (2026-12-29) |
| Sincronização manual no painel | T6.5 | `SincronizarFiscalNoteManualAction`, `NotasController::sincronizar` | `NotasControllerSincronizarTest::test_sincronizar_manual_http` | ✓ verde (2026-12-29) |
| Dica de polling definida na emissão | T6.5 | `EmitirNfceAction` | `EmitirNfceActionTest::test_emissao_define_dica_de_sincronizacao` | ✓ verde (2026-12-29) |
| Processar evento por job com contexto restaurado | T6.6 | `ProcessarWebhookNotaFlowsJob` | `ProcessarWebhookNotaFlowsJobTest::test_dispatch_sincrono_preserva_contexto_da_requisicao`, `test_dispatch_sincrono_que_falha_preserva_contexto` | ✓ verde (2026-12-29) |
| Webhook antes da `referencia` local reprocessa | T6.6 | `ProcessarWebhookNotaFlowsJob` | `ProcessarWebhookNotaFlowsJobTest::test_webhook_antes_da_referencia_local_reprocessa` | ✓ verde (2026-12-29) |
| Webhook leva nota a terminal ponta a ponta | T6.4, T6.5, T6.6 | rota pública + job + action | `NotaFlowsWebhookPontaAPontaTest::test_webhook_leva_nota_pendente_a_autorizada` | ✓ verde (2026-12-29) |
| Varredor reprocessa evento `recebido` antigo | T6.6 | comando `notaflows:webhooks:varrer` | `NotaFlowsWebhooksVarrerCommandTest::test_reprocessa_recebido_antigo` | ✓ verde (2026-12-29) |
| `certificado.vencendo` sinaliza e restaura ao reenviar | T6.6 | `RegistrarAlertaCertificadoAction`, `EnviarCertificadoNotaFlowsAction` | `ProcessarWebhookNotaFlowsJobTest::test_certificado_vencendo_marca_alerta` | ✓ verde (2026-12-29) |
| Polling de reconciliação com backoff e lote | T6.5, T6.7 | `notaflows:notas:sincronizar`, `SincronizarNotasDoVenueJob` | `NotaFlowsNotasSincronizarCommandTest::test_polling_recupera_evento_perdido`, `SincronizarNotasDoVenueJobTest::test_429_interrompe_e_reagenda_com_backoff` | ✓ verde (2026-12-29) |
| Polling isolado por venue | T6.7 | `SincronizarNotasDoVenueJob` | `SincronizarNotasDoVenueJobTest::test_nao_vaza_entre_venues` | ✓ verde (2026-12-29) |
| Resgatar nota órfã | T6.7 | `--reindexar` | `NotaFlowsNotasSincronizarCommandTest::test_reindexar_resgata_nota_orfa` | ✓ verde (2026-12-29) |
| Baixar XML/PDF por proxy, sem armazenar | T6.1, T6.8 | `NotaFlowsNotasApi::baixarXml/baixarPdf`, `NotaDocumentoController` | `NotaDocumentoControllerTest::test_baixa_xml_e_pdf_com_cabecalhos_seguros`, `test_nao_armazena_documento` | ✓ verde (2026-12-29) |
| URL assinada nunca exposta; `Authorization` não repassado | T6.1, T6.8 | `NotaFlowsClient::baixar` | `NotaFlowsClientDownloadTest::test_redirect_para_outro_host_nao_reenvia_authorization`, `NotaDocumentoControllerTest::test_redirect_de_url_assinada_nao_expoe_url_ao_cliente` | ✓ verde (2026-12-29) |
| Enviar `webhook_url` de transferência e guardar segredo | T6.9 | `NotaFlowsTransferenciasApi::solicitar`, `IniciarTransferenciaNotaFlowsAction` | `GatilhoTransferenciaProvisionamentoTest::test_corpo_do_post_tem_webhook_url_quando_habilitado`, `IniciarTransferenciaNotaFlowsActionTest::test_segredo_do_202_e_gravado_criptografado` | ✓ verde (2026-12-29) |
| Pedido legado mantém o corpo do re-POST | T6.9 | `notaflows_transferencias.webhook_habilitado` | `IniciarTransferenciaNotaFlowsActionTest::test_pedido_legado_nao_muda_corpo_do_repost` | ✓ verde (2026-12-29) |
| Evento de transferência acelera o polling | T6.6, T6.9 | `ProcessarWebhookNotaFlowsJob` | `FluxoTransferenciaPontaAPontaTest::test_evento_concluida_acelera_e_retoma` | ✓ verde (2026-12-29) |
| Apagar segredo da transferência ao encerrar | T6.9 | `AcompanharTransferenciaNotaFlowsAction` | `AcompanharTransferenciaNotaFlowsActionTest::test_estado_final_apaga_segredo_de_webhook` | ✓ verde (2026-12-29) |
| Migrations idempotentes e reversíveis | T6.2 | 5 migrations `2026_12_31_*` | `MigrationsFase6Test::test_migrations_sao_idempotentes`, `test_down_reverte` | ✓ verde (2026-12-29) |
| Painel: estados, motivo, documentos, alerta | T6.10 | `FiscalNote/Index.vue`, `FiscalNoteResource`, `DashboardController` | `FiscalNoteDashboardTest::test_props_trazem_estados_novos_documentos_e_alerta`, `FiscalNotesTraducoesTest::test_todos_os_estados_tem_traducao` | ✓ verde (2026-12-29) |
| Props sem segredo nem URL assinada | T6.10 | `FiscalNoteResource` | `FiscalNoteDashboardTest::test_props_nao_vazam_segredo_nem_url` | ✓ verde (2026-12-29) |
| Agendamentos `onOneServer`/`withoutOverlapping` | T6.3, T6.6, T6.7 | `routes/console.php` | `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | ✓ verde (2026-12-29) |
| Smoke de webhook reproduzível sem vazar segredo | T6.11 | `notaflows:smoke-webhook` | `NotaFlowsSmokeWebhookCommandTest::test_registrar_e_testar_com_gateway_programado`, `test_saida_nao_vaza_segredo_nem_corpo` | ✓ verde (2026-12-29) |
| Documentar o contrato e a premissa P1 | T6.11 | `contracts/README.md` | `grep -n "fase-6" docs/plans/notaflows/contracts/README.md` (comando do critério de saída) | ✓ verde (2026-12-29) |

## 12. Protocolo de revisão

1. `vendor/bin/sail composer qa` verde, com contagem ≥ contagem de partida + 80; `vendor/bin/sail npm run build` exit 0.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nomes conferidos com `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-6-sincronizacao-webhook.md --nivel grande --testes`).
3. Experimentos de remoção (a suíte precisa falhar em cada um e voltar a passar ao restaurar): (a) remover `hash_equals`/o HMAC do receptor; (b) remover `unique(dedup_hash)`; (c) remover o rank monotônico da D8; (d) mover o `GET` para dentro da transação; (e) trocar `desativar+criar` por `reativar`; (f) enviar `webhook_url` em pedido com `webhook_habilitado=false`; (g) repassar `Authorization` no redirect; (h) remover `onOneServer` dos 3 agendamentos; (i) limpar o contexto do venue em vez de restaurar no job `sync`; (j) remover o `lockForUpdate` da aplicação do estado.
4. Cada célula da matriz de modos de execução tem teste pelo caminho real (rota pública assinada, comando Artisan, job em fila `sync` dentro de requisição, `Cache::lock`, `Schedule`).
5. Smoke real (D-6): aceito só com evidência humana (saída de `notaflows:smoke-webhook`, confirmação de P1 e do formato do download); sem ela a fase fica com a pendência declarada.
6. Os critérios de saída são marcados somente com evidência; o status do plano muda só aqui (`venus-revisa-plano`).
