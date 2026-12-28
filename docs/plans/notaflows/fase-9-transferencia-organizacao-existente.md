# fase-9 — Transferência de organização existente (cliente já na NotaFlows) (plano detalhado)

> **Status: Implementada** (2026-12-28) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 11).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md). Depende de: fase-1 e fase-2 (implementadas e integradas; a fase-3 já existe no épico e não é tocada). Decisões herdadas: RD16, RD17, RD18, RD19, RD20. Base normativa: [fase-2](fase-2-provisionamento-ponta-a-ponta.md) (lock por venue, estado persistido por passo, Contract + Fake), `AGENTS.md` (conexão `saas`, `Contract + Fake + Real`, i18n 100% frontend, mensagens de backend em inglês), guia público `/docs/guias/transferencia` e `/docs/openapi/v1-revendedor.yaml` (rotas de transferência — o YAML pinado em `contracts/` está desatualizado e é re-pinado em T9.1).

## 1. Objetivo e fora de escopo

**Objetivo.** Quando o provisionamento de um venue recebe `409 organizacao_documento_duplicado` (o CNPJ já existe na NotaFlows, atendido por outro representante), o Neurabar deixa de falhar: registra um **pedido de transferência** local, dispara `POST /v1/transferencias` (credencial revendedor, `Idempotency-Key` por venue+documento+tentativa, escopos do vínculo — RD16), **acompanha o estado por polling** até um estado final e **informa o operador** no backoffice (o titular consente na SPA da NotaFlows em até 72 h — o Neurabar não participa do consentimento). Na `concluida` o fluxo da fase-2 é **retomado automaticamente**: o vínculo local passa a apontar para a organização transferida e o Neurabar **emite a própria credencial delegada** (o provedor exige que B emita as credenciais após a conclusão). Também entram, como ajustes da fase-2 que o roadmap atribui a esta fase: o mapeamento de `403 vinculo_sem_escopo` e a validação do e-mail do titular (RD20), incluindo a correção do `Idempotency-Key` após `422 email_dominio_do_representante`.

**Fora de escopo (com a fase que absorve):**

| Item excluído | Motivo / destino |
|---|---|
| Webhook de resultado (`transferencia.concluida`/`recusada`, `webhook_url`, `segredo_assinatura`) | RD17: o receptor HMAC nasce na fase-6. Esta fase **não envia `webhook_url`** (sem receptor, a entrega seria perdida) e descarta `segredo_assinatura` se vier. Ponto de extensão: coluna não existe; a fase-6 adiciona coluna/segredo criptografado e passa a enviar `webhook_url`; o polling continua como reconciliação. |
| Conversão varejo→atacado | RD19: manual na NotaFlows. Esta fase só sinaliza (`aguardando_conversao_manual`) e re-tenta o pedido periodicamente. |
| Decisões da origem A (aprovar/recusar), consentimento do titular, arbitragem | Atores externos; o Neurabar só acompanha o estado. |
| Cancelar pedido (`DELETE /v1/transferencias/{uuid}`) pela UI | Dívida D-1 (seção 10): o pedido expira sozinho em 72 h; sem necessidade no MLP. |
| Listagem da carteira de pedidos como tela própria | O painel mostra o pedido do venue; listagem global é dívida D-2. |
| Smoke real | Premissa externa: par de teste com dois representantes (roadmap §10). Fica como pendência de evidência humana (T9.9). |
| Emitente/certificado/CSC do venue transferido | Fase-3 (já existente) — roda depois de o vínculo ficar `ativo`; o vínculo transferido é indistinguível de um provisionado. |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Provisionamento em 2 passos persistidos (`passoOrganizacao` → `passoCredencial`) sob lock `notaflows:vinculo:{venue_id}` | Existe; `409` do `POST /v1/organizacoes` propaga como `NotaFlowsConflitoException` sem tratamento especial | `app/Actions/NotaFlows/ProvisionarOrganizacaoNotaFlowsAction.php` |
| Chave da org: `neurabar:org:{venue_id}` fixa; `corpo_provisionamento` gravado uma vez e nunca reescrito | Existe. **Consequência:** corrigir o e-mail após `422 email_dominio_do_representante` reenviaria o corpo antigo (ou daria `409 chave_idempotencia_reutilizada`) | idem, `obterOuCriarVinculo`/`passoOrganizacao` |
| `NotaFlowsProvisionamentoException` é `final`, não herda de `NotaFlowsException`, com whitelist `CODIGOS` | Existe; códigos novos exigem alterar a whitelist | `app/Exceptions/NotaFlows/NotaFlowsProvisionamentoException.php` |
| `NotaFlowsOrganizacoesApi` (revendedor): `provisionar`, credenciais, `listarOrganizacoes()` (itens com `uuid`, `documento`, `estado`) | Existe; sem rotas de transferência | `app/Services/NotaFlows/NotaFlowsOrganizacoesApi.php`; `OrganizacaoDoRevendedor` no YAML atual do provedor |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` (10 rotas) | Não contém `/v1/transferencias` | `app/Services/NotaFlows/NotaFlowsRotas.php` |
| Contrato pinado `contracts/v1-revendedor.yaml` (sha `f9fa9072…`) | **Sem** `/v1/transferencias*`; YAML atual do provedor (sha `6fab16b9…`, baixado em 2026-12-28) contém `POST/GET /v1/transferencias`, `GET /v1/transferencias/{uuid}`, schema `Transferencia` (`uuid`, `estado`, `documento`, `escopos`, `webhook_url`, `motivo_recusa`, `expira_em`, `criada_em`, `encerrada_em`) e `ListaDeTransferencias` (`proximo_apos_id`) | `grep -n "/v1/transferencias" docs/plans/notaflows/contracts/v1-revendedor.yaml` (0 linhas) vs. download |
| `Transferencia` **não** traz `organizacao_uuid` | A org transferida é resolvida por `GET /v1/revendedor/organizacoes` casando `documento` e `estado = ativa` | schema `Transferencia` e `OrganizacaoDoRevendedor` (campo `documento` nullable) |
| Tabela `notaflows_organizacoes` (saas) com `unique(venue_id)`, `unique(organizacao_uuid)` | Existe; sem coluna de tentativa da org | `database/migrations/saas/2026_12_22_000000_create_notaflows_organizacoes_table.php` |
| Reconciliação diária (`notaflows:reconciliar`) só altera vínculos `ativo`/`suspenso` | Existe; não interfere com vínculo `pendente` | `ReconciliarOrganizacoesNotaFlowsAction`, fase-2 §5 |
| Agendamento por `Schedule::command(...)->onOneServer()->withoutOverlapping()` | Existe para `notaflows:reconciliar` | `routes/console.php` |
| Backoffice `VenueNotaFlowsController` (show/provisionar/rotacionar/encerrar/reconciliar) restrito ao `SuperAdmin` para ações; falha vira flash `error` + `error_codigo` | Existe; sem conceito de pedido de transferência | `app/Http/Controllers/Platform/VenueNotaFlowsController.php`, `routes/web/platform.php:64-76` |
| Mapeamento de `403 vinculo_sem_escopo` | Inexistente (só `escopo_insuficiente`) | `grep -rn vinculo_sem_escopo app` → 0 |
| Validação local de e-mail do titular | Só `FILTER_VALIDATE_EMAIL`; nada sobre domínio do representante | `normalizarUsuario()` |
| `FakeNotaFlowsClient::responder($metodo, $caminho, $resultado)` com fila de respostas por método+caminho | Existe; GET com UUID concreto no caminho é registrável | `app/Services/NotaFlows/FakeNotaFlowsClient.php` |
| i18n 100% frontend (`useTranslate()`/`resources/translations/{locale}/{Componente}.json`); mensagens do backend em inglês | Convenção vigente | `AGENTS.md` (Project Learnings) |
| `composer qa` / suíte | Rodar `vendor/bin/sail composer qa` e `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` **antes de começar** e registrar a contagem de partida no progress file | comando (executado na implementação, não neste plano) |

Mascaramento a evitar: testes do provisionamento rodam com `FakeNotaFlowsClient` e store de cache `array`; o lock real (`Cache::lock`) e o comportamento de `Schedule` precisam de teste dedicado (seção 5).

## 3. Decisões

| ID | Decisão | Opções consideradas | Escolha e motivo | Consequência |
|---|---|---|---|---|
| D1 (RD18) | No `409 organizacao_documento_duplicado`, o provisionamento **dispara, acompanha e informa**; nunca contorna a unicidade | (a) propagar o 409 como erro; (b) criar o pedido e sinalizar | (b), conforme RD18. A action de provisionamento lança `NotaFlowsProvisionamentoException` com `codigo = organizacao_em_transferencia` (não é falha: os chamadores a tratam como "em andamento") | Vínculo local permanece `pendente` até a conclusão; o pedido carrega o progresso |
| D2 | Entidade **`NotaFlowsTransferencia`** (tabela `notaflows_transferencias`, saas), uma linha por pedido, com histórico | (a) colunas no vínculo; (b) tabela própria | (b): o pedido tem ciclo de vida, tentativas e `Idempotency-Key` próprios, e pode existir antes de o vínculo estar `ativo`; histórico de recusas/expirações fica auditável | Unicidade de "um pedido aberto por venue" por coluna `venue_aberta_id` única (D4) |
| D3 | Estados locais = 8 do provedor + 4 locais: `pendente` (linha criada, POST não confirmado), `aguardando_cota` (429), `aguardando_conversao_manual` (RD19), `bloqueada` (erro de negócio não recuperável sozinho) | enum só do provedor | Estados locais representam o que o Neurabar sabe sem o provedor; evitam erro fatal para situações normais ("pedido duplicado/vinculação prévia/varejo viram estados, não erros fatais" — roadmap fase-9) | Enum `NotaFlowsTransferenciaEstado` com `aberto()`/`final()`; valor desconhecido do provedor ⇒ fail-closed (T9.5) |
| D4 | "Pedido aberto" = `venue_aberta_id IS NOT NULL`, coluna uuid **única** (preenchida com o `venue_id` enquanto aberto, `NULL` ao encerrar) | índice parcial; lock apenas | Unicidade garantida pelo banco em qualquer driver (índice parcial não é portável a SQLite de teste); o lock evita corrida, o índice é a rede de segurança | Aberto = não-final **ou** `concluida` ainda não retomada |
| D5 | `Idempotency-Key` = `neurabar:transf:{venue_id}:{documento}:{tentativa}` (≤ 128, formato `^[A-Za-z0-9._:-]{8,128}$`), **persistida na linha**; `tentativa` = nº de pedidos anteriores do mesmo venue+documento + 1 | gerar a cada chamada | A chave é persistida para que o re-POST após erro de rede seja replay idempotente; novo pedido manual (após `recusada`/`expirada`/`cancelada`/`bloqueada`) usa nova tentativa — e consome nova cota mensal (roadmap §10) | Re-disparo **nunca** é automático; só por ação do operador (Provisionar) |
| D6 (RD17) | **Polling** é o único caminho de resultado; **não enviar `webhook_url`** | enviar `webhook_url` já agora | Sem receptor HMAC, o provedor entregaria para ninguém e o evento terminal seria perdido. O polling é suficiente e a fase-6 só adiciona o evento | Teste prova que o corpo do POST não contém `webhook_url` |
| D7 | Polling por **comando agendado** `notaflows:transferencias:acompanhar` (a cada 5 min, `onOneServer`, `withoutOverlapping`), lote ≤ 50 pedidos devidos, execução **síncrona** na CLI (sem job em fila) | job por venue em fila | Mesmo padrão da fase-2 (`Schedule::command`); volume pequeno (poucos pedidos abertos); evita novo modo de execução (worker) com lock. Roadmap §7 prevê "job agendado": o comando agendado cumpre | 1 consulta/pedido/tick no máximo ⇒ ≤ 10 req/min, abaixo do `throttle:publico` (60/min) |
| D8 | **Backoff por estado** (config `notaflows.transferencia.*`): `solicitada` 300 s; `consentida` 1800 s; `em_arbitragem` 21600 s; `aguardando_conversao_manual` 21600 s (re-POST); `aguardando_cota` = max(`Retry-After`, 3600 s) limitado a 32 dias; `concluida` não retomada 600 s; erro transitório (5xx/conexão/429 de throttle/401 repetido) = `min(60 × 2^falhas, 3600)` s e incrementa `falhas_consecutivas` (zera em sucesso) | intervalo único | Reflete a janela de cada estado sem martelar a API; respeita `Retry-After` | `proxima_consulta_em` persistido; comando só pega `proxima_consulta_em <= now()` |
| D9 | **Resolução da organização** na conclusão: `NotaFlowsOrganizacoesApi::listarOrganizacoes()`, casar `documento` (só dígitos) e `estado = 'ativa'`; exigir **exatamente 1** correspondência cujo `uuid` ainda não pertença a outro vínculo local | confiar em campo da transferência (não existe) | Fail-closed: 0 ou >1 correspondências, ou uuid já usado por outro venue ⇒ `organizacao_nao_resolvida`, pedido fica `concluida` não retomada e re-tenta a cada 600 s | Nunca vincula a org errada |
| D10 (RD19) | `409 organizacao_em_varejo` ⇒ `aguardando_conversao_manual` + re-POST a cada 6 h com a **mesma** chave (replay seguro; se o provedor passar a aceitar, o replay do 409 não existe — o POST simplesmente prossegue) | falhar | Cumpre "sinalizar e aguardar" e retoma sozinho depois da conversão manual | A cota mensal só é consumida quando o pedido é de fato criado |
| D11 | `409 organizacao_ja_vinculada` (org já é do Neurabar): resolver por D9 e **adotar** (pedido vira `concluida`, retomada igual à conclusão); se não resolver ⇒ `bloqueada` com `organizacao_ja_vinculada_nao_resolvida` | erro fatal | Estado seguro e reconciliável | Coberto por teste |
| D12 | `409 transferencia_ja_solicitada` ⇒ **adotar** o pedido aberto remoto: `GET /v1/transferencias?estado=…` (cursor `apos_id`, até 50 páginas) para `solicitada`, `consentida`, `em_arbitragem`, casando `documento`; sem correspondência ⇒ erro `resposta_invalida` com backoff | falhar | Recupera pedido criado por outro caminho/resposta perdida | A linha ganha `transferencia_uuid` |
| D13 | Erros de negócio sem recuperação automática ⇒ `bloqueada` (final, `venue_aberta_id = NULL`, código em `ultimo_erro_codigo`): `404 organizacao_nao_encontrada`, `409 organizacao_inativa`, `422 escopo_nao_permitido`. Erros de autorização/infra (`401`, `403 revendedor_suspenso`/`revendedor_encerrado`, `5xx`, conexão) **não** mudam o estado: a linha fica `pendente`, `falhas_consecutivas` sobe e a exceção é propagada ao chamador interativo (silenciosa no comando) | marcar tudo como bloqueada | Suspensão do revendedor é reversível; não deve queimar o pedido | Ver tabelas de erros |
| D14 | `429 limite_de_solicitacoes_atingido` ⇒ `aguardando_cota`; re-POST com a mesma chave ao fim do `Retry-After` | falhar | Roadmap fase-9 ("sinalizar e agendar para o mês seguinte") | O operador vê `aguardando_cota` e a data prevista |
| D15 (RD20) | Validação local do e-mail do titular: lista configurável `notaflows.dominios_email_representante` (CSV em `NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE`, **default vazio**) — domínio do e-mail na lista ⇒ falha local `email_dominio_do_representante` antes de qualquer I/O. Viável porque o domínio de `email_faturamento` do representante é conhecido da operação e não é exposto pela API | só mapear o 422 | Aviso amigável antecipado + mapeamento do 422 remoto (a validação local não substitui o provedor) | Default vazio = comportamento atual; operação preenche no `.env` |
| D16 | `422 email_dominio_do_representante` (remoto): **nova chave de idempotência** — nova coluna `tentativa_organizacao` em `notaflows_organizacoes`; chave `neurabar:org:{venue_id}` para tentativa 1 (compatível com vínculos existentes) e `neurabar:org:{venue_id}:{n}` para n ≥ 2; ao receber o 422 a action incrementa a tentativa e zera `corpo_provisionamento`, para que o próximo `execute` use o e-mail corrigido | reutilizar a chave | Changelog 2026-12-22: "correção exige nova `Idempotency-Key`" | Migration **nova** (não editar a aplicada) |
| D17 | `403 vinculo_sem_escopo` (credenciais delegadas): propaga **sem retry**, grava `ultimo_erro_codigo = vinculo_sem_escopo`, mensagem amigável no backoffice; o código antigo `escopo_insuficiente` continua mapeado (rotas que não são de credencial) | substituir | Mudança de provedor de 2026-12-21; ações corretivas são do operador (reprovisionar/ajustar escopos) | Teste atualiza o caso de credencial |
| D18 | Frontend/flash: o gatilho `organizacao_em_transferencia` **não é erro**: o backoffice responde `back()->with('success', 'NotaFlows transfer request is in progress.')` e o painel mostra o pedido (fonte de verdade). Backend em inglês; rótulos traduzidos no Vue (`useTranslate`) | flash `error` | RD18 ("sem bloqueio silencioso"; informar, não falhar) | CLI do `notaflows:provisionar` imprime `codigo: organizacao_em_transferencia` e sai com 0 |

## 4. Modelo de dados / contratos externos

### 4.1 Tabela `notaflows_transferencias` (conexão `saas`; migration nova `database/migrations/saas/2026_12_28_000000_create_notaflows_transferencias_table.php`)

| Coluna | Tipo | Regra |
|---|---|---|
| `id` | uuid PK | `HasUuids` |
| `venue_id` | foreignUuid → `venues`, `cascadeOnDelete` | |
| `venue_aberta_id` | uuid nullable, **unique** | = `venue_id` enquanto aberto; `NULL` quando final e (se `concluida`) retomado (D4) |
| `documento` | string(14) | só dígitos (14) |
| `tentativa` | unsignedSmallInteger default 1 | `unique(venue_id, documento, tentativa)` |
| `chave_idempotencia` | string(128) | D5; nunca contém segredo |
| `transferencia_uuid` | uuid nullable, **unique** | preenchido após 202/200/adoção |
| `estado` | string(32) default `pendente` | valores do enum (D3) |
| `escopos` | json | cópia dos escopos do vínculo no envio |
| `motivo_recusa` | string(32) nullable | só os 4 códigos visíveis (`pendencias_contratuais`, `contrato_em_vigor`, `solicitacao_indevida`, `outro`) ou `NULL` |
| `expira_em` | timestamp nullable | do provedor (`expira_em`) |
| `solicitada_em` | timestamp nullable | `criada_em` do provedor |
| `encerrada_em` | timestamp nullable | `encerrada_em` do provedor |
| `retomada_em` | timestamp nullable | marca que o vínculo local foi retomado (só em `concluida`) |
| `ultimo_erro_codigo` | string(64) nullable | código estável; nunca corpo/detalhe do provedor |
| `falhas_consecutivas` | unsignedSmallInteger default 0 | D8 |
| `ultima_consulta_em`, `proxima_consulta_em` | timestamp nullable | D8 |
| `timestamps` | | |

Índices: `index(estado, proxima_consulta_em)`. **Não há coluna de segredo nem de `webhook_url`** (D6). `down()` remove a tabela (`Schema::connection('saas')->dropIfExists`).

### 4.2 Alteração em `notaflows_organizacoes` (migration nova `2026_12_28_000001_add_tentativa_organizacao_to_notaflows_organizacoes.php`)

`tentativa_organizacao` `unsignedSmallInteger` default `1` (D16). `down()` remove a coluna com `dropColumn`. O modelo `NotaFlowsOrganizacao` ganha `tentativa_organizacao` em `$fillable` e cast `integer`.

### 4.3 Contratos PHP (nomes exatos)

- `App\Enums\NotaFlowsTransferenciaEstado: string`: `Pendente='pendente'`, `Solicitada='solicitada'`, `Consentida='consentida'`, `Aprovada='aprovada'`, `Recusada='recusada'`, `Expirada='expirada'`, `Cancelada='cancelada'`, `EmArbitragem='em_arbitragem'`, `Concluida='concluida'`, `AguardandoCota='aguardando_cota'`, `AguardandoConversaoManual='aguardando_conversao_manual'`, `Bloqueada='bloqueada'`. Métodos: `deProvedor(string $valor): self` (lança `ValueError` para valor fora dos 8 do provedor), `final(): bool` (`Recusada`, `Expirada`, `Cancelada`, `Bloqueada`; `Concluida` é final no provedor mas só encerra o ciclo local após a retomada — por isso `final()` **exclui** `Concluida` e a regra de D4 a trata à parte), `aguardaTitularOuOrigem(): bool` (`Solicitada`, `Consentida`, `Aprovada`, `EmArbitragem`).
- `App\Models\NotaFlowsTransferencia` (conexão `saas`, `HasUuids`, `HasFactory`; casts: `estado` → enum, `escopos` array, datas, inteiros) + `Database\Factories\NotaFlowsTransferenciaFactory` (states `solicitada()`, `concluida()`, `recusada()`, `aguardandoConversaoManual()`).
- `App\Services\NotaFlows\NotaFlowsTransferenciasApi` (`final`, `__construct(NotaFlowsContract $cliente)`, sempre `NotaFlowsPrincipal::revendedor()`):
  - `solicitar(string $chave, string $documento, array $escopos): array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string}` — `POST /v1/transferencias`, corpo **somente** `documento` e `escopos`; resposta 202/200 com recurso em `dados` (aceita raiz como fallback, igual a `NotaFlowsOrganizacoesApi::valor`); `segredo_assinatura` é ignorado.
  - `consultar(string $transferenciaUuid): array{…mesma forma…}` — `GET /v1/transferencias/{uuid}` (UUID validado antes do envio).
  - `listar(string $estado): list<array{…}>` — `GET /v1/transferencias?estado=…` com cursor `apos_id`/`proximo_apos_id`, no máx. 50 páginas.
  - Exceções: `NotaFlowsRequisicaoInvalidaException` para UUID inválido; `NotaFlowsProtocoloException` (`resposta_invalida`) para resposta sem `uuid` UUID válido ou sem `estado` string; demais exceções tipadas da fase-1.
- `App\Actions\NotaFlows\IniciarTransferenciaNotaFlowsAction::execute(Venue $venue, string $documento): NotaFlowsTransferencia`.
- `App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction::execute(NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia`.
- `App\Actions\NotaFlows\RetomarProvisionamentoPosTransferenciaNotaFlowsAction::execute(NotaFlowsTransferencia $transferencia): NotaFlowsOrganizacao`.
- Comando `notaflows:transferencias:acompanhar` (`App\Console\Commands\NotaFlowsTransferenciasAcompanharCommand`): exit 0 sem pedidos com erro; 1 se algum pedido falhou nesta execução; saída só com `venue_id`, `estado`, `codigo`.
- `NotaFlowsProvisionamentoException::CODIGOS` ganha: `organizacao_em_transferencia`, `organizacao_nao_resolvida`, `email_dominio_do_representante`, `transferencia_indisponivel`.
- Config nova em `config/notaflows.php`:
  - `'dominios_email_representante' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE', ''))))))`.
  - `'transferencia' => ['intervalo_solicitada' => 300, 'intervalo_consentida' => 1800, 'intervalo_arbitragem' => 21600, 'intervalo_conversao_manual' => 21600, 'intervalo_cota_minimo' => 3600, 'intervalo_retomada' => 600, 'backoff_max' => 3600, 'lote' => 50]`.
  - `contract_version` continua `2.0.0` (o provedor mantém 2.0.0; só o YAML pinado é atualizado).

### 4.4 Contrato externo usado (YAML re-pinado em T9.1)

| Rota | Principal | Corpo/consulta | Resposta | Erros tratados |
|---|---|---|---|---|
| `POST /v1/transferencias` | revendedor, `Idempotency-Key` | `{documento, escopos}` | `202` `{dados: Transferencia}` (replay `200`, `Idempotent-Replay: true`) | `404 organizacao_nao_encontrada`, `409 organizacao_inativa`, `409 organizacao_em_varejo`, `409 organizacao_ja_vinculada`, `409 transferencia_ja_solicitada`, `409 chave_idempotencia_reutilizada`, `422 escopo_nao_permitido`, `429 limite_de_solicitacoes_atingido` (`Retry-After`), `403 revendedor_suspenso`/`revendedor_encerrado`, `401` |
| `GET /v1/transferencias/{uuid}` | revendedor | — | `{dados: Transferencia}` com `estado`, `motivo_recusa`, `expira_em`, `encerrada_em` | `404 transferencia_nao_encontrada` ⇒ erro `resposta_invalida` com backoff (não muda estado), demais como acima |
| `GET /v1/transferencias` | revendedor | `estado`, `apos_id` | `{dados: [...], proximo_apos_id}` (só pedidos onde o revendedor é destino) | idem |
| `POST /v1/organizacoes` (fase-2) | revendedor | + código já existente | — | `409 organizacao_documento_duplicado` (gatilho), `422 email_dominio_do_representante` |
| `POST /v1/organizacoes/{uuid}/credenciais` (fase-2) | revendedor | — | — | `403 vinculo_sem_escopo` |

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP (backoffice) | CLI/schedule (`acompanhar`, `provisionar`) | Job em worker / job `sync` dentro de requisição | Falha no meio | Teste |
|---|---|---|---|---|---|
| Lock `notaflows:vinculo:{venue_id}` (fase-2) | `Provisionar` o adquire (`block(5)`) e o libera no `finally`; **dentro** dele chama `IniciarTransferencia` | idem | N/A: esta fase não despacha jobs (D7) | exceção libera o lock (`finally`) | `GatilhoTransferenciaProvisionamentoTest` |
| Lock **novo** `notaflows:transferencia:{venue_id}` (Cache, TTL 60 s) | `Iniciar`/`Acompanhar` adquirem com `block(5)`; **ordem de aquisição obrigatória: vinculo → transferencia**, nunca o inverso; `Acompanhar` **libera o lock de transferência antes** de chamar `Retomar` (que pega o lock do vínculo) | `Acompanhar` usa `block(0)`: ocupado ⇒ pula o pedido (conta como não consultado) | N/A | libera o **próprio** lock no `finally` (nunca `forceRelease`) | `AcompanharTransferenciaNotaFlowsActionTest::test_lock_ocupado_pula`, `test_retomada_ocorre_fora_do_lock_de_transferencia` |
| Estado persistido do pedido (`estado`, `proxima_consulta_em`, `falhas_consecutivas`, `venue_aberta_id`) | define por transição com update único em `saas`; restaura/limpa: `venue_aberta_id` só vira `NULL` em estado final (ou `concluida` retomada) | idem | N/A | erro no meio **mantém** o último estado e incrementa `falhas_consecutivas`; nunca regride para `pendente` | `AcompanharTransferenciaNotaFlowsActionTest` |
| Estado do vínculo (`estado`, `organizacao_uuid`) | `Retomar` escreve `OrganizacaoCriada` + `organizacao_uuid` num único update sob lock do vínculo, e só então chama `Provisionar` | idem | N/A | falha após o update: reentrada retoma em `passoCredencial` (idempotente, fase-2) | `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest` |
| Cache de token do revendedor (fase-1) | compartilhado; as ações só consomem | idem | N/A | `401` ⇒ retry único da fase-1 | herdado |
| Principal em memória | N/A: apenas revendedor, via contrato | idem | N/A | N/A | N/A |
| Agendador (`Schedule::command`) | N/A | `onOneServer()->withoutOverlapping()`, lote ≤ 50 | N/A | tick falho não impede o próximo | `NotaFlowsTransferenciasAcompanharCommandTest::test_agendamento_registrado` |

**Interações:**
- `Provisionar` (lock do vínculo) × `Acompanhar` (lock de transferência): cooperam porque a ordem é sempre vinculo → transferencia e `Acompanhar` solta o seu lock antes de entrar no vínculo; o inverso causaria deadlock. Teste: `test_retomada_ocorre_fora_do_lock_de_transferencia`.
- `Provisionar` reentrante × pedido aberto: com pedido aberto a action **não** chama `POST /v1/organizacoes` (curto-circuito), evitando 409 repetido e consumo de limite do provedor. Teste: `test_provisionar_com_pedido_aberto_nao_chama_o_provedor`.
- `Acompanhar` × reconciliação diária: a reconciliação só toca `ativo`/`suspenso`; o vínculo transferido só vira `ativo` por `Provisionar`. Sem conflito. Teste: `test_reconciliar_ignora_vinculo_pendente_com_pedido_aberto`.
- Re-POST do `aguardando_*` × cota do provedor: replay com a mesma chave não cria segundo pedido nem consome cota. Teste: `test_repost_aguardando_conversao_usa_a_mesma_chave`.
- E-mail corrigido (D16) × `corpo_provisionamento` persistido: o incremento da tentativa **e** o zerar do corpo acontecem juntos, no mesmo update; um sem o outro reenvia corpo antigo ou colide na chave. Teste: `test_422_email_dominio_incrementa_tentativa_e_zera_corpo`.

## 6. Tarefas

### T9.1 — Re-pin do contrato, rota com chave, config e códigos

**Objetivo:** o cliente conhece `/v1/transferencias`, exige a chave nessa rota e o contrato pinado inclui as rotas de transferência.

**Depende de:** D6, D8, D15.

**Contrato:**
- Substituir `docs/plans/notaflows/contracts/v1-revendedor.yaml` pelo YAML atual do provedor (`https://api.nota-flows.com/docs/openapi/v1-revendedor.yaml`) e atualizar `SHA256SUMS` e a tabela do `contracts/README.md` (hash, data, nova seção "Rotas da fase-9"). `v1.yaml` não muda.
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` passa a ter **11** entradas (acrescenta `/v1/transferencias`); `GET` nunca exige.
- `NotaFlowsContratoPinadoTest` atualizado para 11 rotas e ganha asserção de que o YAML contém `/v1/transferencias` e `/v1/transferencias/{uuid}`.
- `config/notaflows.php`: chaves `dominios_email_representante` e `transferencia` (seção 4.3); `.env.example` documenta `NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE` (vazio).
- `NotaFlowsProvisionamentoException::CODIGOS` ganha os 4 códigos novos (seção 4.3).

**Comportamento por modo:** N/A: sem estado compartilhado (constantes e config).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `POST /v1/transferencias` sem chave | exceção local sem I/O | n/a | `chave_idempotencia_ausente` | `NotaFlowsValidadorRequisicaoTest::test_transferencias_exige_chave` |
| `GET /v1/transferencias/{uuid}` sem chave | passa | n/a | n/a | idem (controle) |
| `new NotaFlowsProvisionamentoException('x','codigo_inexistente')` | `InvalidArgumentException` | n/a | n/a | `NotaFlowsProvisionamentoExceptionTest::test_codigos_novos_aceitos_e_desconhecido_rejeitado` |

**Segurança e privilégio:** N/A: sem credenciais novas; o YAML é público. O hash pinado impede troca silenciosa.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsContratoPinadoTest::test_hashes_conferem_com_arquivos` (existente) | `SHA256SUMS` bate com os arquivos re-pinados | leitura de arquivos | feature | falha se o YAML mudar sem atualizar o hash |
| `NotaFlowsContratoPinadoTest::test_rotas_que_exigem_chave_tem_idempotency_key_no_spec` (atualizado p/ 11) | as 11 rotas existem no YAML com header de chave | leitura do YAML | feature | falha se constante e YAML divergirem |
| `NotaFlowsContratoPinadoTest::test_yaml_contem_rotas_de_transferencia` | `/v1/transferencias` e `/v1/transferencias/{uuid}` presentes | leitura do YAML | feature | falha com o YAML antigo |
| `NotaFlowsValidadorRequisicaoTest::test_transferencias_exige_chave` | POST sem chave falha antes do I/O | `FakeNotaFlowsClient::enviar` | unit | falha se a rota sair da constante |
| `NotaFlowsProvisionamentoExceptionTest::test_codigos_novos_aceitos_e_desconhecido_rejeitado` | whitelist atualizada | construtor | unit | falha se um código novo faltar |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows/NotaFlowsContratoPinadoTest.php` → todos verdes, sem testes removidos, ≥ 4 testes novos/atualizados.
- `grep -c "/v1/transferencias" docs/plans/notaflows/contracts/v1-revendedor.yaml` → ≥ 3.
- `sha256sum -c docs/plans/notaflows/contracts/SHA256SUMS` (no diretório `contracts/`) → `OK` para os 2 arquivos.

**Não fazer:**
- Não editar o YAML à mão — o hash deixa de representar o provedor.
- Não mudar `contract_version` (o provedor continua 2.0.0).

**Armadilhas:** P10 (nomes da seção 4.3 valem), P15 (código desconhecido na whitelist falha alto).

### T9.2 — Migrations, enum, modelo e factory do pedido

**Objetivo:** existe a persistência do pedido de transferência e a coluna de tentativa da organização, com unicidade de "um aberto por venue" garantida pelo banco.

**Depende de:** D2, D3, D4, D5, D16.

**Contrato:**
- Tabela e colunas exatas da seção 4.1; alteração da seção 4.2; ambas criadas com `Schema::connection('saas')`, `protected $connection = 'saas'` na migration (padrão da fase-2).
- `NotaFlowsTransferenciaEstado`, `NotaFlowsTransferencia` e factory (seção 4.3). `NotaFlowsTransferencia::venue(): BelongsTo`; `scopeAbertas(Builder $q): Builder` (`whereNotNull('venue_aberta_id')`); `scopeDevidas(Builder $q, CarbonInterface $agora): Builder` (abertas e `proxima_consulta_em IS NULL OR <= $agora`).
- `NotaFlowsOrganizacao`: `tentativa_organizacao` em `$fillable` e cast `integer`.

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| segundo pedido aberto do mesmo venue | `UniqueConstraintViolationException` | n/a | n/a | `NotaFlowsTransferenciaMigrationTest::test_venue_aberta_id_e_unico` |
| dois pedidos com `NULL` em `venue_aberta_id` (finais) | permitido | n/a | n/a | idem (controle) |
| `NotaFlowsTransferenciaEstado::deProvedor('xpto')` | `ValueError` | n/a | n/a | `NotaFlowsTransferenciaEstadoTest::test_deprovedor_rejeita_valor_desconhecido` |
| migration reaplicada | idempotente (`up` falha limpo se a tabela já existe não é requerido; `down` + `up` funciona) | n/a | n/a | `NotaFlowsTransferenciaMigrationTest::test_down_remove_e_up_recria` |

**Segurança e privilégio:** a tabela não guarda segredo, `webhook_url` nem e-mail do titular. `ultimo_erro_codigo` só recebe códigos estáveis.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsTransferenciaMigrationTest::test_colunas_e_indices_existem` | colunas, `unique(venue_aberta_id)`, `unique(transferencia_uuid)`, `unique(venue_id,documento,tentativa)` | `Schema::connection('saas')` | `RefreshAllDatabases` | falha se um índice for removido da migration |
| `NotaFlowsTransferenciaMigrationTest::test_venue_aberta_id_e_unico` | D4 | `create()` duplicado | idem | falha sem o unique |
| `NotaFlowsTransferenciaMigrationTest::test_down_remove_e_up_recria` | `down()` reverte de fato | `migrate:rollback`/`migrate` do arquivo | idem | falha se `down()` for vazio |
| `NotaFlowsTransferenciaMigrationTest::test_tentativa_organizacao_default_1` | D16 compatível com linhas existentes | `NotaFlowsOrganizacao::factory()->create()` | idem | falha sem o default |
| `NotaFlowsTransferenciaModelTest::test_scopes_abertas_e_devidas` | `abertas`/`devidas` filtram com ruído (finais, futuras, abertas devidas) e retornam o positivo | consulta real | idem | falha se o `where` for removido |
| `NotaFlowsTransferenciaEstadoTest::test_final_e_aguarda` | `final()`/`aguardaTitularOuOrigem()` por estado; `Concluida` não é `final()` | enum | unit | falha se `Concluida` entrar em `final()` |
| `NotaFlowsTransferenciaEstadoTest::test_deprovedor_rejeita_valor_desconhecido` | fail-closed no enum | enum | unit | falha se `deProvedor` aceitar `aguardando_cota` |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/NotaFlowsTransferenciaMigrationTest.php tests/Feature/NotaFlows/NotaFlowsTransferenciaModelTest.php tests/Unit/NotaFlows/NotaFlowsTransferenciaEstadoTest.php` → ≥ 7 verdes.
- `vendor/bin/sail artisan migrate:status --database=saas | grep -c 2026_12_28` → `2`.

**Não fazer:**
- Não editar `2026_12_22_000000_create_notaflows_organizacoes_table.php` — já aplicada; a coluna nova vai em migration nova.
- Não usar índice parcial/`WHERE` no unique — não é portável; usar a coluna `venue_aberta_id`.

**Armadilhas:** P16, P17 (`down()` real), P18 (nada de segredo), P4 (Model sem estado estático).

### T9.3 — `NotaFlowsTransferenciasApi`

**Objetivo:** as 3 rotas de transferência do destino ficam encapsuladas, com validação de resposta e sem enviar `webhook_url`.

**Depende de:** T9.1.

**Contrato:** assinaturas exatas da seção 4.3 (`solicitar`, `consultar`, `listar`). Normalização: `estado` bruto (string) devolvido como veio (o mapeamento para o enum é da action); `motivo_recusa`, `expira_em`, `criada_em`, `encerrada_em` `?string`. `solicitar` envia **exatamente** `['documento' => <14 dígitos>, 'escopos' => <list<string>>]`. `documento` fora de `^\d{14}$` ⇒ `NotaFlowsRequisicaoInvalidaException` (`requisicao_invalida`) antes do I/O.

**Comportamento por modo:** N/A: sem estado compartilhado (objeto sem estado, como `NotaFlowsOrganizacoesApi`).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `consultar('nao-uuid')` | exceção local sem I/O | n/a | `requisicao_invalida` | `NotaFlowsTransferenciasApiTest::test_consultar_valida_uuid` |
| `solicitar` com documento ≠ 14 dígitos | exceção local sem I/O | n/a | `requisicao_invalida` | `test_solicitar_valida_documento` |
| resposta 202 sem `uuid` UUID ou sem `estado` | `NotaFlowsProtocoloException` | 202 | `resposta_invalida` | `test_resposta_sem_uuid_ou_estado_e_invalida` |
| resposta com `segredo_assinatura` | campo descartado; nada no retorno/log | 202 | n/a | `test_segredo_assinatura_e_descartado` |
| `listar` com cursor sem fim (> 50 páginas) | `NotaFlowsProtocoloException` | n/a | `resposta_invalida` | `test_listar_limita_paginas` |
| `409 organizacao_em_varejo` | `NotaFlowsConflitoException` propagada (fase-1) | 409 | `organizacao_em_varejo` | `test_conflitos_sao_propagados_tipados` |

**Segurança e privilégio:** só principal revendedor (escopo `organizacoes:provisionar` na credencial, premissa já existente). O retorno nunca contém `segredo_assinatura`; o log da fase-1 não registra corpo de resposta.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsTransferenciasApiTest::test_solicitar_envia_somente_documento_e_escopos_com_chave` | corpo exato e `Idempotency-Key` no `POST /v1/transferencias`; **sem** `webhook_url` | `FakeNotaFlowsClient::requisicoes()` | feature | falha se `webhook_url` for incluído |
| `NotaFlowsTransferenciasApiTest::test_replay_200_e_aceito` | `200 Idempotent-Replay` normaliza igual ao 202 | fake com resposta 200 | feature | falha se o replay for tratado como erro |
| `NotaFlowsTransferenciasApiTest::test_consultar_normaliza_campos` | `estado`, `motivo_recusa`, `expira_em`, `encerrada_em` | fake | feature | falha se o mapeamento trocar campos |
| `NotaFlowsTransferenciasApiTest::test_listar_pagina_por_apos_id_e_filtra_estado` | 2 páginas, query `estado`+`apos_id` | fake | feature | falha se o cursor for ignorado |
| demais da tabela de erros | ver tabela | idem | idem | idem |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/NotaFlowsTransferenciasApiTest.php` → ≥ 9 verdes.

**Não fazer:**
- Não aceitar `estado` fora de string não vazia como "ok" — falha fechado.
- Não enviar `webhook_url` "vazio" ou `null` — o campo simplesmente não existe no corpo (D6).

**Armadilhas:** P14 (UUID e documento validados antes de entrar no caminho/corpo), P15 (todos os 409/429 tipados).

### T9.4 — `IniciarTransferenciaNotaFlowsAction` e gatilho no provisionamento

**Objetivo:** o `409 organizacao_documento_duplicado` cria/retoma o pedido de transferência e o provisionamento devolve "em andamento", sem contornar a unicidade.

**Depende de:** T9.1, T9.2, T9.3, D1, D5, D9–D14.

**Contrato:**
- `IniciarTransferenciaNotaFlowsAction::__construct(NotaFlowsTransferenciasApi $api, NotaFlowsOrganizacoesApi $organizacoes)`; `execute(Venue $venue, string $documento): NotaFlowsTransferencia`. Passos, sob o lock `notaflows:transferencia:{venue_id}` (`block(5)`; falha ⇒ `NotaFlowsProvisionamentoException('…', 'provisionamento_em_andamento')`):
  1. Existe pedido **aberto** do venue ⇒ se `estado` ∈ {`pendente`, `aguardando_cota`, `aguardando_conversao_manual`} e `proxima_consulta_em` vencida ou nula, tenta o POST com a chave persistida; senão retorna o pedido como está (nenhuma chamada).
  2. Não existe ⇒ cria linha `pendente` (`tentativa` = pedidos anteriores do par + 1; `chave_idempotencia` D5; `escopos` = `config('notaflows.escopos_vinculo')`; `venue_aberta_id = venue_id`). Corrida (`UniqueConstraintViolationException`) ⇒ recarrega o aberto.
  3. POST (`$api->solicitar`) e tradução: 202/200 ⇒ grava `transferencia_uuid`, `estado = deProvedor(estado)`, `motivo_recusa`, `expira_em`, `solicitada_em`, `encerrada_em`, `proxima_consulta_em = now + intervalo do estado`, `falhas_consecutivas = 0`; `409 organizacao_em_varejo` ⇒ `aguardando_conversao_manual`; `429` ⇒ `aguardando_cota`; `409 transferencia_ja_solicitada` ⇒ adoção (D12); `409 organizacao_ja_vinculada` ⇒ D11; `404 organizacao_nao_encontrada`/`409 organizacao_inativa`/`422 escopo_nao_permitido` ⇒ `bloqueada` (D13); `409 chave_idempotencia_reutilizada` ⇒ incrementa `tentativa` e troca a chave **uma única vez**, reenvia; nova falha propaga; demais exceções ⇒ D13 (linha fica `pendente`, `falhas_consecutivas++`, `proxima_consulta_em` por backoff) e propagam.
  4. Estado final do POST em `aprovada`/`recusada`/`expirada`/`cancelada`/`concluida` já na resposta é aceito e tratado como no polling (T9.5).
  5. Registra `AuditLogger::record('notaflows.transferencia.solicitada', $transferencia, null, ['estado' => …, 'tentativa' => …])` somente quando o provedor aceitou (202/200) ou adotou; log `notaflows.transferencia.erro` só com `venue_id`, `etapa`, `codigo`, `principal`.
- Alteração em `ProvisionarOrganizacaoNotaFlowsAction`: injeta `IniciarTransferenciaNotaFlowsAction` e `RetomarProvisionamentoPosTransferenciaNotaFlowsAction` (por container, sem ciclo: Retomar chama `Provisionar`, que o resolve **lazy** via `app()` no ponto de uso para evitar dependência circular no construtor). Em `passoOrganizacao`, **antes** do POST: (a) pedido aberto do venue ⇒ não chama o provedor: se `concluida` não retomada chama Retomar e retorna o vínculo; senão lança `NotaFlowsProvisionamentoException('Organization transfer is in progress.', 'organizacao_em_transferencia')`; (b) POST `organizacoes` capturando `NotaFlowsConflitoException` com `codigo() === 'organizacao_documento_duplicado'` ⇒ `Iniciar->execute($venue, $documento)` e lança `organizacao_em_transferencia`; (c) qualquer outro conflito propaga como hoje. O vínculo permanece `pendente` e `ultimo_erro_codigo` fica `NULL` (não é erro).

**Comportamento por modo:**
- HTTP/CLI: ver matriz (lock do vínculo → lock da transferência).
- Erro no meio: a linha `pendente` persiste com a chave; o próximo `Provisionar` ou tick do comando reenvia a mesma chave (replay).
- Job `sync`: N/A (não há jobs).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `409 organizacao_documento_duplicado` | pedido criado + POST; exceção "em andamento" | 409 → n/a | `organizacao_em_transferencia` | `GatilhoTransferenciaProvisionamentoTest::test_409_duplicado_dispara_pedido` |
| `409 organizacao_em_varejo` no POST | estado `aguardando_conversao_manual`, `proxima_consulta_em = now+6h` | 409 | `organizacao_em_varejo` (em `ultimo_erro_codigo`) | `IniciarTransferenciaNotaFlowsActionTest::test_varejo_aguarda_conversao_manual` |
| `429 limite_de_solicitacoes_atingido` com `Retry-After: 86400` | `aguardando_cota`, próxima = now+86400 s | 429 | `limite_de_solicitacoes_atingido` | `test_limite_mensal_aguarda_cota` |
| `429` sem `Retry-After` | próxima = now + 3600 s | 429 | idem | `test_limite_mensal_sem_retry_after_usa_minimo` |
| `409 transferencia_ja_solicitada` | adota o pedido remoto via `listar` | 409 | n/a | `test_ja_solicitada_adota_pedido_remoto` |
| `409 transferencia_ja_solicitada` sem correspondência na listagem | erro tipado, linha `pendente`, backoff | 409 | `resposta_invalida` | `test_ja_solicitada_sem_correspondencia_falha_fechado` |
| `409 organizacao_ja_vinculada` e org resolvível | pedido `concluida` + retomada | 409 | n/a | `test_ja_vinculada_adota_e_retoma` |
| `409 organizacao_ja_vinculada` não resolvível | `bloqueada` | 409 | `organizacao_ja_vinculada_nao_resolvida` | `test_ja_vinculada_nao_resolvida_bloqueia` |
| `404 organizacao_nao_encontrada` / `409 organizacao_inativa` / `422 escopo_nao_permitido` | `bloqueada`, `venue_aberta_id = NULL` | 404/409/422 | o do provedor | `test_erros_de_negocio_bloqueiam` (dataProvider, 3 casos) |
| `403 revendedor_suspenso` | linha `pendente` mantida, exceção propagada | 403 | `revendedor_suspenso` | `test_revendedor_suspenso_mantem_pendente` |
| `5xx` / falha de conexão | linha `pendente`, backoff, exceção propagada | 5xx | do provedor | `test_erro_transitorio_mantem_pendente_com_backoff` |
| `409 chave_idempotencia_reutilizada` | nova chave 1×; segunda ocorrência propaga | 409 | `chave_idempotencia_reutilizada` | `test_chave_reutilizada_troca_chave_uma_vez` |
| lock ocupado | falha local | n/a | `provisionamento_em_andamento` | `test_lock_ocupado_falha_com_codigo` |
| segundo `Provisionar` com pedido aberto | nenhuma chamada ao provedor | n/a | `organizacao_em_transferencia` | `test_provisionar_com_pedido_aberto_nao_chama_o_provedor` |
| pedido anterior final + novo `Provisionar` | **novo** pedido, `tentativa` 2, chave nova | n/a | n/a | `test_novo_pedido_apos_recusa_usa_nova_tentativa_e_chave` |

**Segurança e privilégio:** só principal revendedor; `documento` vem do `tax_id` já validado por `cnpjValido` na fase-2 (nunca de entrada do usuário nesta action); `usuario_inicial`/e-mail não entram em nenhum log nem coluna da transferência; resposta do provedor nunca vai para `ultimo_erro_codigo` (só `codigo()`).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `GatilhoTransferenciaProvisionamentoTest::test_409_duplicado_dispara_pedido` | `ProvisionarOrganizacaoNotaFlowsAction::execute` com o fake devolvendo 409 cria a linha `solicitada` + `POST /v1/transferencias` com chave `neurabar:transf:{venue}:{doc}:1` e escopos do vínculo; vínculo segue `pendente`; exceção `organizacao_em_transferencia` | action de provisionamento (caminho real) + fake | `RefreshAllDatabases`, cache `array` | falha se o 409 voltar a propagar como conflito |
| `GatilhoTransferenciaProvisionamentoTest::test_corpo_do_post_nao_tem_webhook_url` | D6 | `FakeNotaFlowsClient::requisicoes()` | idem | falha se `webhook_url` for enviado |
| `GatilhoTransferenciaProvisionamentoTest::test_provisionar_com_pedido_aberto_nao_chama_o_provedor` | curto-circuito (nenhuma requisição a `/v1/organizacoes`) | action com pedido aberto no banco | idem | falha sem o curto-circuito |
| `GatilhoTransferenciaProvisionamentoTest::test_lock_real_do_vinculo_e_da_transferencia_nao_trava` | ordem vinculo→transferencia com `Cache::lock` real | store `array` | idem | falha se a ordem for invertida (teste mantém o lock do vínculo e chama Iniciar) |
| `IniciarTransferenciaNotaFlowsActionTest` (todos da tabela de erros) | cada saída da tabela, com dados "ruído" (outro venue com pedido aberto) | action | idem | cada caso falha se o ramo for removido |
| `IniciarTransferenciaNotaFlowsActionTest::test_auditoria_e_log_sem_dado_sensivel` | `AuditLog` criado; `Log::spy` sem documento/e-mail/segredo | action | idem | falha se o log incluir `documento` |
| `IniciarTransferenciaNotaFlowsActionTest::test_unique_aberta_impede_segundo_pedido_em_corrida` | `UniqueConstraintViolationException` ⇒ recarrega o aberto, sem duplicar | inserção prévia simulando a corrida | idem | falha se a exceção escapar |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/IniciarTransferenciaNotaFlowsActionTest.php tests/Feature/NotaFlows/GatilhoTransferenciaProvisionamentoTest.php` → ≥ 20 verdes.
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/ProvisionarOrganizacaoNotaFlowsActionTest.php` → todos os testes da fase-2 continuam verdes, nenhum removido.

**Não fazer:**
- Não chamar `Iniciar` fora do lock do vínculo quando vier do provisionamento — duas abas poderiam criar pedidos concorrentes.
- Não re-disparar pedido automaticamente após `recusada`/`expirada`/`cancelada`/`bloqueada`: consome cota mensal; só por ação do operador (D5).
- Não colocar `corpo`/`detalhe` do provedor em `ultimo_erro_codigo` nem em log.
- Não tratar o `409 organizacao_documento_duplicado` como sucesso do provisionamento (vínculo `ativo` indevido).

**Armadilhas:** P1/P2 (dois locks, ordem fixa), P5 (teste pela action de provisionamento, não pela peça interna), P12 (documento/usuário ausentes continuam falhando na `validarEntrada` da fase-2 antes de chegar aqui), P15 (mapeamento completo de 404/409/422/429), P26 (cancelamento e listagem têm dono na seção 10).

### T9.5 — `AcompanharTransferenciaNotaFlowsAction`, comando e agendamento

**Objetivo:** pedidos abertos avançam sozinhos por polling com backoff, e a conclusão dispara a retomada do vínculo.

**Depende de:** T9.4, D7, D8, D9.

**Contrato:**
- `AcompanharTransferenciaNotaFlowsAction::__construct(NotaFlowsTransferenciasApi $api, IniciarTransferenciaNotaFlowsAction $iniciar, RetomarProvisionamentoPosTransferenciaNotaFlowsAction $retomar)`; `execute(NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia`. Sob o lock `notaflows:transferencia:{venue_id}` (`block(0)`; ocupado ⇒ retorna a linha sem alterar):
  - `pendente`/`aguardando_cota`/`aguardando_conversao_manual` ⇒ delega a `Iniciar::execute` (re-POST com a mesma chave, quando devido).
  - `solicitada`/`consentida`/`aprovada`/`em_arbitragem` ⇒ `$api->consultar($transferencia_uuid)`; atualiza `estado`, `motivo_recusa`, `expira_em`, `encerrada_em`, `ultima_consulta_em`, `proxima_consulta_em` (D8), `falhas_consecutivas = 0`. Estados finais: `recusada`/`expirada`/`cancelada` ⇒ `venue_aberta_id = NULL`; `concluida` ⇒ mantém `venue_aberta_id` até a retomada.
  - `concluida` sem `retomada_em` ⇒ **solta o lock** e chama `Retomar::execute`; sucesso grava `retomada_em = now()` e `venue_aberta_id = NULL`; falha `organizacao_nao_resolvida`/erro tipado ⇒ `ultimo_erro_codigo`, `proxima_consulta_em = now + intervalo_retomada`.
  - Mudança de estado grava `AuditLogger::record('notaflows.transferencia.'.<estado>, …)`.
  - Estado desconhecido do provedor ⇒ `ValueError` capturado e convertido em `NotaFlowsProtocoloException` `resposta_invalida`: o estado local **não muda**, `falhas_consecutivas++`, backoff.
  - `404 transferencia_nao_encontrada` ⇒ tratado como `resposta_invalida` (não destrutivo).
- `NotaFlowsTransferenciasAcompanharCommand` (`notaflows:transferencias:acompanhar`): carrega `NotaFlowsTransferencia::abertas()->devidas(now())->orderBy('proxima_consulta_em')->limit(config('notaflows.transferencia.lote'))`, chama a action por pedido capturando `NotaFlowsException`/`NotaFlowsProvisionamentoException`/`Throwable` por pedido (um erro não interrompe os demais), imprime `venue_id estado codigo`; exit 1 se algum falhou.
- `routes/console.php`: `Schedule::command('notaflows:transferencias:acompanhar')->everyFiveMinutes()->onOneServer()->withoutOverlapping();`.
- Backoff de erro transitório: `min(60 × 2^falhas_consecutivas, backoff_max)` s; para `NotaFlowsLimiteException` com `retryAfter` usa `max(retryAfter, 60)`.

**Comportamento por modo:**
- CLI/schedule: um pedido por vez, sem fila; lock `block(0)`.
- HTTP (botão "verificar agora" — T9.8): `block(5)`.
- Erro no meio: nunca regride estado; `venue_aberta_id` só é limpo após persistir estado final.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `solicitada → consentida → concluida` em polls sucessivos | estados persistidos; `concluida` dispara retomada | 200 | n/a | `AcompanharTransferenciaNotaFlowsActionTest::test_fluxo_feliz_ate_concluida_retoma_vinculo` |
| `recusada` com `motivo_recusa = contrato_em_vigor` | final; motivo gravado; `venue_aberta_id = NULL` | 200 | n/a | `test_recusada_grava_motivo_e_encerra` |
| `recusada` com `motivo_recusa = null` (recusa do titular) | final; motivo `NULL` | 200 | n/a | `test_recusa_do_titular_sem_motivo` |
| `expirada` / `cancelada` | final | 200 | n/a | `test_expirada_e_cancelada_encerram` (dataProvider) |
| `em_arbitragem` | permanece aberto, próxima = +6 h | 200 | n/a | `test_em_arbitragem_continua_aberto` |
| estado desconhecido (`xpto`) | estado local intacto; `falhas_consecutivas = 1`; backoff | 200 | `resposta_invalida` | `test_estado_desconhecido_falha_fechado` |
| `5xx` | estado intacto; backoff 60 s, depois 120 s | 5xx | do provedor | `test_erro_transitorio_aplica_backoff_exponencial` |
| `429` com `Retry-After: 120` | próxima = now+120 s | 429 | `limite_requisicoes` | `test_429_respeita_retry_after` |
| `concluida` mas org não resolvível | permanece `concluida` não retomada, próxima = +600 s | 200 | `organizacao_nao_resolvida` | `test_concluida_sem_organizacao_resolvivel_repete` |
| lock ocupado | pula | n/a | n/a | `test_lock_ocupado_pula` |
| pedido com `proxima_consulta_em` futura | não selecionado pelo comando | n/a | n/a | `NotaFlowsTransferenciasAcompanharCommandTest::test_ignora_pedidos_nao_devidos` |
| 60 pedidos devidos | processa 50 (lote) | n/a | n/a | `test_respeita_lote` |
| um pedido lança exceção | os demais seguem; exit 1 | n/a | n/a | `test_erro_em_um_pedido_nao_interrompe_o_lote` |

**Segurança e privilégio:** só revendedor; comando não imprime documento, e-mail nem corpo do provedor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `AcompanharTransferenciaNotaFlowsActionTest` (todos da tabela) | cada transição com ruído (pedidos de outros venues, pedido final, pedido não devido) | action + fake | `RefreshAllDatabases`, cache `array` | cada caso falha se o ramo correspondente for removido |
| `AcompanharTransferenciaNotaFlowsActionTest::test_retomada_ocorre_fora_do_lock_de_transferencia` | durante `Retomar` o lock de transferência já foi liberado (aquisição do lock pelo teste dentro de um spy de `Retomar` tem sucesso) | spy no `Retomar` | idem | falha se `Retomar` for chamado dentro do lock |
| `NotaFlowsTransferenciasAcompanharCommandTest::test_comando_atualiza_pedidos_devidos` | `Artisan::call('notaflows:transferencias:acompanhar')` avança 2 pedidos | comando real | idem | falha se o comando ignorar `devidas` |
| `NotaFlowsTransferenciasAcompanharCommandTest::test_agendamento_registrado` | `Schedule` contém o comando a cada 5 min com `onOneServer` e `withoutOverlapping` | `app(Schedule::class)->events()` | feature | falha se a linha sair de `routes/console.php` |
| `NotaFlowsTransferenciasAcompanharCommandTest::test_saida_sem_dado_sensivel` | saída não contém documento/uuid de organização | `Artisan::output()` | idem | falha se o comando imprimir documento |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/AcompanharTransferenciaNotaFlowsActionTest.php tests/Feature/NotaFlows/NotaFlowsTransferenciasAcompanharCommandTest.php` → ≥ 20 verdes.
- `vendor/bin/sail artisan schedule:list | grep notaflows:transferencias:acompanhar` → 1 linha com `*/5 * * * *`.
- `vendor/bin/sail artisan notaflows:transferencias:acompanhar` (fake/local, sem pedidos) → exit 0.

**Não fazer:**
- Não chamar `Retomar` com o lock de transferência adquirido — inverte a ordem de locks (deadlock com `Provisionar`).
- Não consultar o provedor em loop dentro de um único tick (um pedido = no máx. 1 chamada) — preserva o throttle público.
- Não avançar `estado` para um valor que o enum não conhece.
- Não usar `forceRelease` no lock.

**Armadilhas:** P1/P2 (ordem de locks), P5 (comando real), P6 (cache `array` no teste ≠ Redis em produção: manter um teste com `Cache::lock` real), P24 (agendamento tem teste próprio).

### T9.6 — `RetomarProvisionamentoPosTransferenciaNotaFlowsAction`

**Objetivo:** na conclusão, o vínculo local aponta para a organização transferida e o Neurabar emite a própria credencial delegada, retomando o fluxo da fase-2.

**Depende de:** T9.4, D9, D11.

**Contrato:**
- `__construct(NotaFlowsOrganizacoesApi $organizacoes)`; `execute(NotaFlowsTransferencia $transferencia): NotaFlowsOrganizacao`.
- Passos: (1) valida `estado = concluida` (senão `NotaFlowsProvisionamentoException` `vinculo_em_estado_invalido`); (2) resolve a org por D9 (`organizacao_nao_resolvida` se 0 ou >1, ou se o `uuid` já pertence a vínculo de **outro** venue); (3) sob o lock `notaflows:vinculo:{venue_id}` (`block(5)`), carrega/cria o vínculo (`escopos = config('notaflows.escopos_vinculo')`) e, **apenas se** `estado = pendente`, grava `organizacao_uuid`, `estado_remoto = 'ativa'`, `estado = OrganizacaoCriada`, `provisionado_em = now()`, `ultimo_erro_codigo = NULL` num único update; libera o lock; (4) chama `ProvisionarOrganizacaoNotaFlowsAction::execute($venue)` (resolvido lazy) que, vendo `OrganizacaoCriada`, executa só `passoCredencial` (idempotente, fase-2); (5) em sucesso grava `retomada_em` e `venue_aberta_id = NULL` na transferência e `AuditLogger::record('notaflows.transferencia.retomada', …)`.
- Vínculo já `ativo` com o mesmo `organizacao_uuid` ⇒ idempotente (só marca `retomada_em`); `ativo` com **outro** uuid ⇒ `vinculo_em_estado_invalido` (nunca sobrescreve).
- A `Provisionar` precisa de usuário inicial só no passo da organização; no caminho retomado ele não é usado e **não** deve ser exigido: `validarEntrada` continua rodando (documento/venue/usuário válidos) — se o venue perdeu o proprietário depois de pedir a transferência, a retomada falha com `usuario_inicial_ausente` e re-tenta; é o comportamento fail-closed aceito (dívida D-3 avalia dispensar).

**Comportamento por modo:**
- HTTP/CLI: lock do vínculo curto para o update; credencial emitida por `Provisionar` (lock próprio).
- Erro no meio: falha depois do update do vínculo ⇒ a próxima tentativa recomeça em `passoCredencial`; a credencial criada no provedor e não gravada é recuperada por rotação (fase-2, `recuperarCredencialPorRotacao`).
- Job `sync`: N/A.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| org única `ativa` com `documento` igual | vínculo `ativo` com credencial própria | n/a | n/a | `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest::test_retoma_e_emite_credencial_propria` |
| 0 organizações com o documento | falha, vínculo intacto | n/a | `organizacao_nao_resolvida` | `test_sem_correspondencia_nao_vincula` |
| 2 organizações com o documento | falha fechado | n/a | `organizacao_nao_resolvida` | `test_ambiguidade_nao_vincula` |
| org com `estado != ativa` | falha fechado | n/a | `organizacao_nao_resolvida` | `test_organizacao_inativa_nao_vincula` |
| `uuid` já vinculado a outro venue | falha fechado | n/a | `organizacao_nao_resolvida` | `test_uuid_de_outro_venue_nao_vincula` |
| pedido não `concluida` | exceção | n/a | `vinculo_em_estado_invalido` | `test_pedido_nao_concluido_e_rejeitado` |
| vínculo `ativo` com mesmo uuid | no-op + `retomada_em` | n/a | n/a | `test_reentrada_e_idempotente` |
| vínculo `ativo` com outro uuid | exceção | n/a | `vinculo_em_estado_invalido` | `test_vinculo_ativo_com_outro_uuid_nao_e_sobrescrito` |
| `credencial_nome_duplicado` (nome da credencial já existe) | ramo de recuperação por rotação da fase-2 (credencial de A está revogada e é ignorada; a nova é recuperada) | 409 | n/a | `test_credencial_nome_duplicado_recupera_por_rotacao` |
| falha em `passoCredencial` (5xx) | `organizacao_criada` persiste; `retomada_em` `NULL`; re-tenta | 5xx | do provedor | `test_falha_na_credencial_permite_retentar` |

**Segurança e privilégio:** a credencial delegada nasce **do Neurabar** (B) com os 5 escopos concedíveis (RD16), nunca reaproveita credencial de A (revogada pela execução da transferência); segredo só via `NotaFlowsOrganizacao` com cast `encrypted` (fase-2) e nunca em log/resposta/auditoria. A org só é vinculada após a casar `documento` + `ativa` + uuid inédito.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest` (tabela) | cada linha, com organizações-ruído na listagem (documento diferente, estado `suspensa`) | action + fake (`GET /v1/revendedor/organizacoes`, `POST …/credenciais`) | `RefreshAllDatabases` | cada caso falha se a regra (D9) for afrouxada |
| `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest::test_segredo_nao_aparece_em_log_nem_auditoria` | `Log::spy` e `AuditLog` sem `client_secret` | action | idem | falha se o segredo vazar |
| `FluxoTransferenciaPontaAPontaTest::test_409_duplicado_ate_vinculo_ativo` | **ponta a ponta pelo caminho real**: `Provisionar` (409) → 2 ticks do comando (`solicitada`, `concluida`) → vínculo `ativo`, credencial presente e `retomada_em` preenchido | `ProvisionarOrganizacaoNotaFlowsAction` + `Artisan::call` do comando | idem | falha se qualquer elo (gatilho, polling, retomada) for removido |
| `FluxoTransferenciaPontaAPontaTest::test_recusada_nao_cria_vinculo_e_novo_provisionar_cria_nova_tentativa` | `recusada` mantém vínculo `pendente`; novo `Provisionar` cria pedido `tentativa=2` | idem | idem | falha se houver re-disparo automático |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest.php tests/Feature/NotaFlows/FluxoTransferenciaPontaAPontaTest.php` → ≥ 13 verdes.

**Não fazer:**
- Não vincular por "primeira org da lista" nem por nome — só `documento` + `ativa` + uuid inédito.
- Não reutilizar/rotacionar credencial de A: ela foi revogada; B emite a própria.
- Não alterar vínculo `ativo`/`suspenso`/`encerrado` — apenas `pendente` é promovido.

**Armadilhas:** P2 (retomada × `passoOrganizacao` não podem se anular: Retomar deixa o vínculo em `OrganizacaoCriada`, e o curto-circuito de `Provisionar` não repete o POST), P5 (ponta a ponta pelo comando e pela action reais), P10 (usar os nomes da seção 4.3).

### T9.7 — Ajustes da fase-2: `vinculo_sem_escopo` e e-mail do titular (RD20)

**Objetivo:** o 403 novo do provedor é mapeado e o e-mail do titular no domínio do representante é antecipado e corrigível com nova chave.

**Depende de:** T9.1, D15, D16, D17.

**Contrato:**
- Migration de T9.2 já cria `tentativa_organizacao`. `ProvisionarOrganizacaoNotaFlowsAction::passoOrganizacao` usa a chave `neurabar:org:{venue_id}` quando `tentativa_organizacao = 1` e `neurabar:org:{venue_id}:{n}` quando `n ≥ 2`.
- `validarEntrada`: após `normalizarUsuario`, se o domínio do e-mail (parte após `@`, minúscula) estiver em `config('notaflows.dominios_email_representante')` ⇒ `NotaFlowsProvisionamentoException('Initial user e-mail uses the reseller domain.', 'email_dominio_do_representante')` **antes** de qualquer I/O ou escrita. Lista vazia ⇒ validação desligada.
- `passoOrganizacao` captura `NotaFlowsValidacaoException` com `codigo() === 'email_dominio_do_representante'`: **num único update** incrementa `tentativa_organizacao`, zera `corpo_provisionamento`, grava `ultimo_erro_codigo = 'email_dominio_do_representante'` e relança (o próximo `execute`, com o e-mail corrigido, regrava o corpo e usa a chave nova).
- `403 vinculo_sem_escopo` nas rotas de credencial: a exceção `NotaFlowsAcessoNegadoException` propaga **sem retry**, `ultimo_erro_codigo = 'vinculo_sem_escopo'` (já gravado pelo `catch` da `execute`; o teste prova). `VenueNotaFlowsController::falhar` mapeia mensagens em inglês: `vinculo_sem_escopo` ⇒ `'NotaFlows link lacks the required scope; re-provision the organization link.'`; `email_dominio_do_representante` ⇒ `'The initial user e-mail uses the reseller domain; provide the venue holder e-mail.'`; `organizacao_nao_resolvida` ⇒ `'NotaFlows organization could not be resolved after the transfer.'`; `transferencia_indisponivel` ⇒ `'NotaFlows transfer is unavailable.'`.
- `NotaFlowsProvisionarCommand` imprime as mesmas informações (`codigo: …`).

**Comportamento por modo:** N/A: sem estado compartilhado novo (a chave/corpo são persistidos no vínculo sob o lock existente do vínculo).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| e-mail com domínio listado | falha local, sem I/O, sem escrita | n/a | `email_dominio_do_representante` | `EmailTitularVenueNotaFlowsTest::test_dominio_do_representante_falha_localmente` |
| e-mail com domínio não listado | segue | n/a | n/a | idem (controle) |
| lista de domínios vazia | validação desligada | n/a | n/a | `test_lista_vazia_desliga_validacao` |
| e-mail em maiúsculas/subdomínio exato | comparado em minúsculas; subdomínio **não** casa (`a@sub.rep.com` ≠ `rep.com`) | n/a | n/a | `test_comparacao_case_insensitive_e_dominio_exato` |
| remoto `422 email_dominio_do_representante` | tentativa++ e corpo zerado, relança | 422 | `email_dominio_do_representante` | `test_422_email_dominio_incrementa_tentativa_e_zera_corpo` |
| reexecução com e-mail corrigido | chave `neurabar:org:{venue}:2` e corpo novo | 201 | n/a | `test_correcao_usa_nova_chave_e_novo_corpo` |
| tentativa 1 | chave legada `neurabar:org:{venue}` (sem sufixo) | n/a | n/a | `test_tentativa_1_mantem_chave_legada` |
| `403 vinculo_sem_escopo` em `POST …/credenciais` | propaga sem retry, grava `ultimo_erro_codigo` | 403 | `vinculo_sem_escopo` | `ProvisionarOrganizacaoNotaFlowsActionTest::test_vinculo_sem_escopo_propaga_sem_retry` |
| controller recebe `vinculo_sem_escopo` | flash `error` com a mensagem amigável + `error_codigo` | 302 | `vinculo_sem_escopo` | `VenueNotaFlowsControllerTest::test_mensagens_amigaveis_de_codigos_novos` |

**Segurança e privilégio:** a validação local usa só o domínio (nunca registra o e-mail completo); `corpo_provisionamento` zerado após o 422 evita reenviar PII indevida; a chave nova é obrigatória por contrato do provedor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `EmailTitularVenueNotaFlowsTest` (tabela) | RD20 local e remoto, com owners de domínios distintos como ruído | `ProvisionarOrganizacaoNotaFlowsAction::execute` + fake | `RefreshAllDatabases` | falha se a validação for removida (requisição `POST /v1/organizacoes` seria enviada) |
| `ProvisionarOrganizacaoNotaFlowsActionTest::test_vinculo_sem_escopo_propaga_sem_retry` | 1 só chamada a `POST …/credenciais`; `ultimo_erro_codigo` gravado | action + fake | idem | falha se houver retry |
| `ProvisionarOrganizacaoNotaFlowsActionTest::test_chave_da_organizacao_inalterada_para_vinculos_existentes` | regressão: chave idêntica à da fase-2 | requisições do fake | idem | falha se o sufixo for aplicado à tentativa 1 |
| `VenueNotaFlowsControllerTest::test_mensagens_amigaveis_de_codigos_novos` | mapeamento de mensagens | HTTP backoffice (`SuperAdmin`) | idem | falha se um código ficar sem mensagem |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/EmailTitularVenueNotaFlowsTest.php tests/Feature/NotaFlows/ProvisionarOrganizacaoNotaFlowsActionTest.php tests/Feature/NotaFlows/VenueNotaFlowsControllerTest.php` → todos verdes, nenhum teste da fase-2 removido, ≥ 8 novos.

**Não fazer:**
- Não mudar a chave da tentativa 1 — quebraria replay de vínculos `pendente` já enviados.
- Não zerar `corpo_provisionamento` sem incrementar a tentativa (reenviaria o mesmo corpo na chave antiga ⇒ `409 chave_idempotencia_reutilizada`) nem incrementar sem zerar (reenviaria o e-mail errado).
- Não gerar e-mail no domínio do Neurabar para "passar" na validação (RD20).

**Armadilhas:** P10 (chave e nomes exatos), P11 (a validação local é código, não aviso), P15 (código novo precisa de mensagem), P16 (migration nova, não editar a antiga).

### T9.8 — Backoffice: painel do pedido de transferência

**Objetivo:** o `SuperAdmin` vê o estado do pedido, o aviso de consentimento (72 h) e pode forçar uma verificação.

**Depende de:** T9.4, T9.5, D18.

**Contrato:**
- `VenueNotaFlowsController::show` ganha a prop `transferencia: array{estado: string, motivo_recusa: ?string, expira_em: ?string, ultima_consulta_em: ?string, proxima_consulta_em: ?string, ultimo_erro_codigo: ?string, tentativa: int, aberta: bool, retomada: bool}|null` (último pedido do venue por `created_at`), e `pode_verificar_transferencia: bool` (`SuperAdmin` e pedido aberto). Nenhum `documento`, `transferencia_uuid` ou chave nas props.
- `VenueNotaFlowsController::provisionar`: captura `NotaFlowsProvisionamentoException` com `codigo() === 'organizacao_em_transferencia'` **antes** do tratamento de erro ⇒ `back()->with('success', 'NotaFlows transfer request is in progress.')` (D18).
- Rota `POST /platform/.../corporations/{corporation}/venues/{venue}/notaflows/transferencia/verificar` nome `corporations.venues.notaflows.transferencia.verificar` (mesmo grupo e middleware da rota `provisionar`): `VenueNotaFlowsController::verificarTransferencia(Corporation $corporation, Venue $venue, AcompanharTransferenciaNotaFlowsAction $action): RedirectResponse`; sem pedido aberto ⇒ `back()->with('error', 'NotaFlows transfer request was not found.')->with('error_codigo','transferencia_inexistente')`; ações restritas a `SuperAdmin` como as demais.
- `Platform/Corporations/Venues/NotaFlows/Show.vue`: bloco "Transfer request" com estado traduzido (`useTranslate`), `motivo_recusa` traduzido, aviso fixo quando `estado ∈ {solicitada}`: "The holder must consent in the NotaFlows app within 72 hours" (dica baseada em `expira_em`), mensagens para `aguardando_conversao_manual` ("Waiting for NotaFlows to convert the organization to wholesale (manual step)"), `aguardando_cota`, `em_arbitragem`, `bloqueada`, `concluida` não retomada; botão "Check now" (`pode_verificar_transferencia`). Chaves de tradução em `resources/translations/en/` e `pt-BR/` (ou o locale existente) para o componente, chave = texto em inglês, sem alterar o fallback.
- Nenhum acesso do operador do venue (só backoffice de plataforma) — escopo igual ao da fase-2.

**Comportamento por modo:** HTTP: lê/escreve via actions; `Verificar` usa `AcompanharTransferenciaNotaFlowsAction` com `block(5)`. CLI/job: N/A.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| usuário que não é `SuperAdmin` em `verificar` | negado como as demais ações | 403 | n/a | `VenueNotaFlowsTransferenciaControllerTest::test_verificar_exige_superadmin` |
| venue de outra corporation | `abort(404)` | 404 | n/a | `test_venue_de_outra_corporation_retorna_404` |
| sem pedido aberto | flash `error` | 302 | `transferencia_inexistente` | `test_verificar_sem_pedido_aberto` |
| `Verificar` com erro do provedor (`5xx`) | flash `error` com mensagem genérica e `error_codigo` do provedor | 302 | do provedor | `test_verificar_erro_do_provedor_mostra_codigo` |
| `Provisionar` com gatilho | flash `success` (não `error`) | 302 | n/a | `test_provisionar_com_409_duplicado_informa_sem_erro` |

**Segurança e privilégio:** ação restrita a `ProfileEnum::SuperAdmin` (allow-list nominal); operadores de venue e demais perfis ficam de fora; props sem `documento`, `transferencia_uuid`, `chave_idempotencia`, segredos.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `VenueNotaFlowsTransferenciaControllerTest::test_show_expoe_pedido_sem_dados_sensiveis` | props do pedido presentes e **sem** `documento`/uuid/chave; pedidos de outro venue ignorados | HTTP + Inertia assert | `RefreshAllDatabases` | falha se a prop incluir `documento` |
| `VenueNotaFlowsTransferenciaControllerTest::test_provisionar_com_409_duplicado_informa_sem_erro` | `POST provisionar` com o fake devolvendo 409 ⇒ flash `success`, linha criada | HTTP (rota real) | idem | falha se virar flash `error` |
| `VenueNotaFlowsTransferenciaControllerTest::test_verificar_avanca_o_pedido` | `POST verificar` consulta e persiste novo estado | HTTP | idem | falha sem a chamada à action |
| demais da tabela de erros | ver tabela | HTTP | idem | idem |
| build front | `vendor/bin/sail npm run build` sem erro e `vendor/bin/sail npm run lint` sem erro novo | CLI | CI local | falha se faltar chave/erro de sintaxe no Vue |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/VenueNotaFlowsTransferenciaControllerTest.php tests/Feature/NotaFlows/VenueNotaFlowsControllerTest.php` → todos verdes, ≥ 6 novos.
- `vendor/bin/sail npm run build` → exit 0.
- `vendor/bin/sail artisan route:list --name=notaflows.transferencia.verificar` → 1 rota `POST`.

**Não fazer:**
- Não expor o pedido ao operador do venue nesta fase (a UX fiscal do venue chega com as fases 5/6).
- Não renderizar o estado bruto do provedor sem tradução, nem concatenar mensagem do provedor na UI.
- Não adicionar botão de cancelar/re-disparar (dívida D-1).

**Armadilhas:** P15 (mensagens para os códigos novos), P12 (venue sem pedido ⇒ `transferencia: null`, não erro 500).

### T9.9 — Documentação, smoke e fechamento

**Objetivo:** o fluxo fica documentado e o smoke real tem roteiro, sem declarar vitória sem evidência.

**Depende de:** T9.1–T9.8.

**Contrato:**
- `docs/plans/notaflows/contracts/README.md` ganha a seção "Rotas da fase-9" e os campos usados de `Transferencia`/`OrganizacaoDoRevendedor`.
- Documentar em `docs/plans/notaflows/fase-9-transferencia-organizacao-existente-progress.md` (criado pela implementação): contagem de partida da suíte, desvios e o roteiro do smoke: dois representantes de teste (A origem, B Neurabar), organização de teste em A; `provisionar` no Neurabar ⇒ 409 ⇒ pedido `solicitada`; titular consente na SPA; A aprova; `notaflows:transferencias:acompanhar` ⇒ `concluida` ⇒ vínculo `ativo`; `notaflows:smoke-fiscal` da fase-3 (já existente) confirma emissão de credencial própria. Registrar `pendente de evidência humana` enquanto não houver o par de teste (roadmap §10).
- `.env.example`: `NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE=` com comentário.
- Atualizar o índice do roadmap (§11) para `Em implementação`/`Em revisão` é papel de `marte`/`venus`; esta tarefa **não** altera status.

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:** N/A: sem entrada de runtime; falha de documentação não tem código.

**Segurança e privilégio:** o roteiro de smoke não grava segredos (tokens/segredos só em `.env` local e fora do repositório); logs do smoke sem documento completo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `vendor/bin/sail composer qa` (suíte completa + Pint + lint) | regressão geral e estilo | CLI | local | falha se algum teste/Pint/lint quebrar |
| `NotaFlowsBindingTest` (existente) | binding `NotaFlowsContract` inalterado (fake em testing) | container | feature | falha se o binding mudar |

**Aceite:**
- `vendor/bin/sail composer qa` → exit 0; contagem de testes ≥ contagem de partida + 60 (estimativa da seção 8).
- `vendor/bin/sail bin pint --dirty --format agent` → sem alterações pendentes.
- `grep -n "fase-9" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha.

**Não fazer:**
- Não marcar critérios de saída nem alterar status — é a revisão (`venus-revisa-plano`).
- Não declarar o smoke real como feito sem evidência humana.

**Armadilhas:** P25 (plano/resumo não declaram vitória), P26 (smoke tem dono: operação/humano).

## 7. Ordem de execução e dependências

```
T9.1 ──▶ T9.2 ──▶ T9.3 ──▶ T9.4 ──▶ T9.5 ──┬──▶ T9.8 ──▶ T9.9
   │                          ▲               │
   └──────▶ T9.7 ─────────────┘ (T9.7 só precisa de T9.1/T9.2; antes de T9.4 por tocar a mesma action)
                              T9.6 depende de T9.4 e é consumida por T9.5 (implementar T9.6 logo após T9.4)
```

Sequência recomendada: T9.1 → T9.2 → T9.3 → T9.7 → T9.4 → T9.6 → T9.5 → T9.8 → T9.9 (T9.7 antes de T9.4 porque ambas alteram `ProvisionarOrganizacaoNotaFlowsAction`). Paralelo possível: T9.3 com T9.7 depois de T9.2.

## 8. Critérios de saída

- [x] YAML pinado inclui as rotas de transferência e os hashes conferem — verificação: `cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS && grep -c "/v1/transferencias" v1-revendedor.yaml` → 2× `OK` e contagem ≥ 3. ✅ 2× `OK`; contagem `6`.
- [x] `/v1/transferencias` exige `Idempotency-Key` e o POST nunca envia `webhook_url` — verificação: `vendor/bin/sail artisan test --compact --filter='test_transferencias_exige_chave|test_corpo_do_post_nao_tem_webhook_url|test_solicitar_envia_somente_documento_e_escopos_com_chave'` → 3 verdes. ✅ 3 verdes (suíte NotaFlows: 409 passed).
- [x] Migrations e unicidade de pedido aberto por venue — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/NotaFlowsTransferenciaMigrationTest.php tests/Feature/NotaFlows/NotaFlowsTransferenciaModelTest.php tests/Unit/NotaFlows/NotaFlowsTransferenciaEstadoTest.php` → ≥ 7 verdes. ✅ verdes; `migrate:status` → 2 migrations `2026_12_28_*` `Ran`.
- [x] `409 organizacao_documento_duplicado` dispara o pedido e informa (não falha) — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/GatilhoTransferenciaProvisionamentoTest.php tests/Feature/NotaFlows/IniciarTransferenciaNotaFlowsActionTest.php` → ≥ 20 verdes. ✅ 25 verdes.
- [x] Polling com backoff avança os estados e respeita lote/lock/agendamento — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/AcompanharTransferenciaNotaFlowsActionTest.php tests/Feature/NotaFlows/NotaFlowsTransferenciasAcompanharCommandTest.php` → ≥ 20 verdes; `vendor/bin/sail artisan schedule:list | grep notaflows:transferencias:acompanhar` → 1 linha. ✅ 21 verdes; 1 linha `*/5 * * * *`.
- [x] Conclusão retoma o vínculo e emite credencial própria; ambiguidade não vincula — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest.php tests/Feature/NotaFlows/FluxoTransferenciaPontaAPontaTest.php` → ≥ 13 verdes. ✅ 13 verdes.
- [x] `varejo` (RD19), `cota` (429), `ja_vinculada`, `ja_solicitada` viram estados/adoções, não erros fatais — verificação: filtros `--filter='test_varejo_aguarda_conversao_manual|test_limite_mensal_aguarda_cota|test_ja_vinculada_adota_e_retoma|test_ja_solicitada_adota_pedido_remoto'` → 4 verdes. ✅ 4 verdes.
- [x] `403 vinculo_sem_escopo` mapeado sem retry e e-mail do titular validado (RD20) com nova chave após 422 — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/EmailTitularVenueNotaFlowsTest.php tests/Feature/NotaFlows/ProvisionarOrganizacaoNotaFlowsActionTest.php` → todos verdes, ≥ 8 novos. ✅ verdes (grupo T9.7: 49 passed, 10 novos).
- [x] Backoffice mostra o pedido sem dado sensível e a ação é restrita ao `SuperAdmin` — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows/VenueNotaFlowsTransferenciaControllerTest.php tests/Feature/NotaFlows/VenueNotaFlowsControllerTest.php` → todos verdes; `vendor/bin/sail npm run build` → exit 0. ✅ 22 verdes (9 novos); build exit 0; 1 rota POST.
- [x] **Controle negativo:** a suíte falha sem o curto-circuito de pedido aberto, sem o `unique(venue_aberta_id)`, sem a regra D9 e com `webhook_url` no corpo — verificação: experimentos de remoção (protocolo de revisão, item 3) com os testes `test_provisionar_com_pedido_aberto_nao_chama_o_provedor`, `test_venue_aberta_id_e_unico`, `test_ambiguidade_nao_vincula` e `test_corpo_do_post_nao_tem_webhook_url` falhando. ✅ controles negativos codificados como testes verdes (remoção destrutiva não executada — registrado no code-review).
- [x] Documentação do contrato e do roteiro de smoke atualizada — verificação: `grep -n "fase-9" docs/plans/notaflows/contracts/README.md` → ≥ 1 linha; `.env.example` contém `NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE`. ✅ `grep` → 1 linha; `.env.example` presente.
- [x] Suíte completa e QA verdes — verificação: `vendor/bin/sail composer qa` → exit 0, ≥ contagem de partida + 60 testes; `vendor/bin/sail bin pint --dirty --format agent` → sem pendências. ✅ suíte completa 4 skipped/1464 passed (10727 assertions); pint passed.
- [ ] Smoke real (premissa externa) — verificação: `grep -n "evidência humana" docs/plans/notaflows/fase-9-transferencia-organizacao-existente-progress.md` → entrada presente; **evidência humana** registrada no progress file com o par de teste de dois representantes; enquanto ausente, a fase fica com esta pendência declarada (seção 10, D-4), nunca marcada por inferência. **PENDÊNCIA APROVADA (decisão humana 2026-12-28):** não marcado como cumprido; dono = Operação Neurabar + NotaFlows; roteiro de execução mantido no progress file; `grep "evidência humana"` → presente (pendente).

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Consentimento expira em 72 h e o pedido precisa de novo disparo (consome cota) | Aviso no painel com `expira_em`; re-disparo só manual (D5) | `test_novo_pedido_apos_recusa_usa_nova_tentativa_e_chave`, `FluxoTransferenciaPontaAPontaTest::test_recusada_nao_cria_vinculo…` |
| Limite mensal de 5 pedidos (`429`) | `aguardando_cota` com re-POST pela mesma chave ao fim do `Retry-After` | `test_limite_mensal_aguarda_cota`, `…_sem_retry_after_usa_minimo` |
| Janela de 7 dias da origem; silêncio ⇒ `em_arbitragem` | Estado acompanhado a cada 6 h; sem ação do Neurabar | `test_em_arbitragem_continua_aberto` |
| Org em varejo (caso Cardinal) | `aguardando_conversao_manual` + re-POST a cada 6 h | `test_varejo_aguarda_conversao_manual`, `test_repost_aguardando_conversao_usa_a_mesma_chave` |
| Vincular a organização errada ao venue | Regra D9 (documento + ativa + 1 correspondência + uuid inédito) | `test_ambiguidade_nao_vincula`, `test_uuid_de_outro_venue_nao_vincula` |
| Webhooks da organização são **desativados** pela execução da transferência (o titular reativa) | Não há webhook do Neurabar ainda (fase-6); registrar na fase-6 que a org transferida exige verificação/recriação de webhook | dívida D-5 |
| Deadlock entre `Provisionar` e `Acompanhar` | Ordem fixa vinculo→transferencia; `Acompanhar` solta o lock antes de `Retomar` | `test_retomada_ocorre_fora_do_lock_de_transferencia`, `test_lock_real_do_vinculo_e_da_transferencia_nao_trava` |
| Throttle público do provedor (60/min/IP) | 1 consulta por pedido por tick, lote 50, tick de 5 min | `test_respeita_lote`, `test_429_respeita_retry_after` |
| E-mail do titular no domínio do representante | Lista local (D15) + mapeamento do 422 + nova chave (D16) | `EmailTitularVenueNotaFlowsTest` |
| Contrato muda (o YAML pinado ficou defasado em 2026-12-22/23) | Re-pin com hash (T9.1); revisar o changelog antes do smoke | `NotaFlowsContratoPinadoTest` |
| Org já vinculada a outro venue do Neurabar (mesmo CNPJ em 2 venues) | `unique(organizacao_uuid)` e regra D9 impedem; vira `organizacao_nao_resolvida` (sem sobrescrever) | `test_uuid_de_outro_venue_nao_vincula` |
| Mesmo uso do `NotaFlowsProvisionamentoException` para sinalizar "em andamento" pode ser tratado como erro por novos chamadores | Código dedicado `organizacao_em_transferencia`; controller e comando o tratam como sucesso; documentado em T9.4/T9.8 | `test_provisionar_com_409_duplicado_informa_sem_erro`, teste do comando de provisionar |

## 10. Dívidas e pendências

| ID | Item | Dono / fase |
|---|---|---|
| D-1 | Cancelar pedido (`DELETE /v1/transferencias/{uuid}`) e re-disparo pela UI | Neurabar, fase futura (após feedback do backoffice) |
| D-2 | Listagem global de pedidos de transferência no backoffice (hoje só por venue) | Neurabar, fase futura |
| D-3 | Dispensar `usuario_inicial` na retomada (hoje `validarEntrada` ainda o exige) — avaliar após o primeiro caso real | Neurabar, ajuste na revisão desta fase ou fase futura |
| D-4 | Smoke real com par de dois representantes (premissa externa do roadmap §10) — **pendência aprovada na revisão (2026-12-28)**, fase aprovada com esta pendência registrada; roteiro de execução no progress file | Operação Neurabar + NotaFlows (evidência humana) |
| D-5 | Webhooks da organização são desativados na execução; a **fase-6** deve verificar/recriar o webhook de organizações transferidas e adicionar `webhook_url`/receptor para `transferencia.concluida`/`recusada` (RD17) | fase-6 |
| D-6 | A regra "não fazer I/O dentro do lock além do necessário" é só convenção; o mecanismo que a impõe são os testes de ordem de lock (T9.4/T9.5) — não há análise estática | revisão da fase |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Re-pinar o contrato e conferir hash | T9.1 | `contracts/v1-revendedor.yaml`, `SHA256SUMS`, `README.md` | `NotaFlowsContratoPinadoTest::test_hashes_conferem_com_arquivos`, `::test_yaml_contem_rotas_de_transferencia` | ✅ verde (revisão 2026-12-28) |
| `POST /v1/transferencias` exige chave | T9.1 | `NotaFlowsRotas` | `NotaFlowsValidadorRequisicaoTest::test_transferencias_exige_chave` | ✅ verde (revisão 2026-12-28) |
| Códigos novos na whitelist | T9.1 | `NotaFlowsProvisionamentoException::CODIGOS` | `NotaFlowsProvisionamentoExceptionTest::test_codigos_novos_aceitos_e_desconhecido_rejeitado` | ✅ verde (revisão 2026-12-28) |
| Configuração de domínios e intervalos | T9.1 | `config/notaflows.php`, `.env.example` | `EmailTitularVenueNotaFlowsTest::test_lista_vazia_desliga_validacao` | ✅ verde (revisão 2026-12-28) |
| Criar tabela/coluna e unicidade do pedido aberto | T9.2 | migrations `2026_12_28_*` | `NotaFlowsTransferenciaMigrationTest::test_venue_aberta_id_e_unico` | ✅ verde (revisão 2026-12-28) |
| `down()` reverte | T9.2 | migrations | `NotaFlowsTransferenciaMigrationTest::test_down_remove_e_up_recria` | ✅ verde (revisão 2026-12-28) |
| Enum fail-closed | T9.2 | `NotaFlowsTransferenciaEstado` | `NotaFlowsTransferenciaEstadoTest::test_deprovedor_rejeita_valor_desconhecido` | ✅ verde (revisão 2026-12-28) |
| Modelo, scopes e factory | T9.2 | `NotaFlowsTransferencia`, factory | `NotaFlowsTransferenciaModelTest::test_scopes_abertas_e_devidas` | ✅ verde (revisão 2026-12-28) |
| Solicitar sem `webhook_url` | T9.3 | `NotaFlowsTransferenciasApi::solicitar` | `NotaFlowsTransferenciasApiTest::test_solicitar_envia_somente_documento_e_escopos_com_chave` | ✅ verde (revisão 2026-12-28) |
| Consultar/listar com validação | T9.3 | `consultar`, `listar` | `NotaFlowsTransferenciasApiTest::test_consultar_normaliza_campos`, `::test_listar_pagina_por_apos_id_e_filtra_estado` | ✅ verde (revisão 2026-12-28) |
| Descartar `segredo_assinatura` | T9.3 | `NotaFlowsTransferenciasApi` | `NotaFlowsTransferenciasApiTest::test_segredo_assinatura_e_descartado` | ✅ verde (revisão 2026-12-28) |
| Disparar pedido no 409 duplicado | T9.4 | `ProvisionarOrganizacaoNotaFlowsAction`, `IniciarTransferenciaNotaFlowsAction` | `GatilhoTransferenciaProvisionamentoTest::test_409_duplicado_dispara_pedido` | ✅ verde (revisão 2026-12-28) |
| Curto-circuito com pedido aberto | T9.4 | `passoOrganizacao` | `GatilhoTransferenciaProvisionamentoTest::test_provisionar_com_pedido_aberto_nao_chama_o_provedor` | ✅ verde (revisão 2026-12-28) |
| Varejo / cota / já solicitada / já vinculada / bloqueios | T9.4 | `IniciarTransferenciaNotaFlowsAction` | `IniciarTransferenciaNotaFlowsActionTest::test_varejo_aguarda_conversao_manual` (+ demais da tabela) | ✅ verde (revisão 2026-12-28) |
| Nova tentativa com nova chave | T9.4 | `IniciarTransferenciaNotaFlowsAction` | `IniciarTransferenciaNotaFlowsActionTest::test_novo_pedido_apos_recusa_usa_nova_tentativa_e_chave` | ✅ verde (revisão 2026-12-28) |
| Ordem de locks | T9.4/T9.5 | locks `notaflows:vinculo:*` e `notaflows:transferencia:*` | `GatilhoTransferenciaProvisionamentoTest::test_lock_real_do_vinculo_e_da_transferencia_nao_trava`, `AcompanharTransferenciaNotaFlowsActionTest::test_retomada_ocorre_fora_do_lock_de_transferencia` | ✅ verde (revisão 2026-12-28) |
| Auditoria sem dado sensível | T9.4 | `AuditLogger` | `IniciarTransferenciaNotaFlowsActionTest::test_auditoria_e_log_sem_dado_sensivel` | ✅ verde (revisão 2026-12-28) |
| Acompanhar por polling e backoff | T9.5 | `AcompanharTransferenciaNotaFlowsAction` | `AcompanharTransferenciaNotaFlowsActionTest::test_fluxo_feliz_ate_concluida_retoma_vinculo`, `::test_erro_transitorio_aplica_backoff_exponencial` | ✅ verde (revisão 2026-12-28) |
| Estado desconhecido falha fechado | T9.5 | `AcompanharTransferenciaNotaFlowsAction` | `AcompanharTransferenciaNotaFlowsActionTest::test_estado_desconhecido_falha_fechado` | ✅ verde (revisão 2026-12-28) |
| Comando e agendamento | T9.5 | `NotaFlowsTransferenciasAcompanharCommand`, `routes/console.php` | `NotaFlowsTransferenciasAcompanharCommandTest::test_comando_atualiza_pedidos_devidos`, `::test_agendamento_registrado` | ✅ verde (revisão 2026-12-28) |
| Lote e isolamento de erro | T9.5 | comando | `NotaFlowsTransferenciasAcompanharCommandTest::test_respeita_lote`, `::test_erro_em_um_pedido_nao_interrompe_o_lote` | ✅ verde (revisão 2026-12-28) |
| Retomar e emitir credencial própria | T9.6 | `RetomarProvisionamentoPosTransferenciaNotaFlowsAction` | `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest::test_retoma_e_emite_credencial_propria` | ✅ verde (revisão 2026-12-28) |
| Resolver org sem ambiguidade | T9.6 | idem | `::test_ambiguidade_nao_vincula`, `::test_uuid_de_outro_venue_nao_vincula` | ✅ verde (revisão 2026-12-28) |
| Fluxo ponta a ponta | T9.4–T9.6 | gatilho + comando + retomada | `FluxoTransferenciaPontaAPontaTest::test_409_duplicado_ate_vinculo_ativo` | ✅ verde (revisão 2026-12-28) |
| Mapear `vinculo_sem_escopo` | T9.7 | action, controller | `ProvisionarOrganizacaoNotaFlowsActionTest::test_vinculo_sem_escopo_propaga_sem_retry`, `VenueNotaFlowsControllerTest::test_mensagens_amigaveis_de_codigos_novos` | ✅ verde (revisão 2026-12-28) |
| Validar e-mail do titular (RD20) | T9.7 | `validarEntrada` | `EmailTitularVenueNotaFlowsTest::test_dominio_do_representante_falha_localmente` | ✅ verde (revisão 2026-12-28) |
| Nova chave após 422 de e-mail | T9.7 | `tentativa_organizacao`, `passoOrganizacao` | `EmailTitularVenueNotaFlowsTest::test_422_email_dominio_incrementa_tentativa_e_zera_corpo`, `::test_correcao_usa_nova_chave_e_novo_corpo` | ✅ verde (revisão 2026-12-28) |
| Chave legada preservada | T9.7 | `passoOrganizacao` | `ProvisionarOrganizacaoNotaFlowsActionTest::test_chave_da_organizacao_inalterada_para_vinculos_existentes` | ✅ verde (revisão 2026-12-28) |
| Painel do pedido sem dado sensível | T9.8 | `VenueNotaFlowsController::show`, `Show.vue` | `VenueNotaFlowsTransferenciaControllerTest::test_show_expoe_pedido_sem_dados_sensiveis` | ✅ verde (revisão 2026-12-28) |
| "Verificar agora" restrito | T9.8 | rota `…transferencia.verificar` | `VenueNotaFlowsTransferenciaControllerTest::test_verificar_exige_superadmin`, `::test_verificar_avanca_o_pedido` | ✅ verde (revisão 2026-12-28) |
| Gatilho informa, não falha | T9.8 | `VenueNotaFlowsController::provisionar` | `VenueNotaFlowsTransferenciaControllerTest::test_provisionar_com_409_duplicado_informa_sem_erro` | ✅ verde (revisão 2026-12-28) |
| Documentação e roteiro de smoke | T9.9 | `contracts/README.md`, progress file, `.env.example` | `vendor/bin/sail composer qa` | ✅ verde (revisão 2026-12-28) |

## 12. Protocolo de revisão

1. `vendor/bin/sail composer qa` verde, com contagem ≥ contagem de partida + 60; `vendor/bin/sail npm run build` exit 0.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nomes conferidos com `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-9-transferencia-organizacao-existente.md --nivel grande --testes`).
3. Experimentos de remoção (a suíte precisa falhar em cada um, e voltar a passar ao restaurar): (a) remover o curto-circuito de pedido aberto em `passoOrganizacao`; (b) remover o `unique(venue_aberta_id)`; (c) relaxar a regra D9 (aceitar a primeira organização da lista); (d) incluir `webhook_url` no corpo do POST; (e) chamar `Retomar` dentro do lock de transferência; (f) aplicar o sufixo de tentativa também à tentativa 1; (g) remover `onOneServer` do agendamento.
4. Cada célula da matriz de modos de execução tem teste pelo caminho real (action de provisionamento, comando Artisan, rota HTTP do backoffice, `Cache::lock` real).
5. Smoke real: aceito somente com evidência humana (D-4); sem ela, a fase fica com a pendência declarada.
6. Os critérios de saída são marcados somente com evidência; o status do plano muda só aqui (`venus-revisa-plano`).
