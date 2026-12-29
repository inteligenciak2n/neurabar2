# fase-5 — Emissão de NFC-e (plano detalhado)

> **Status: Implementada** (2026-12-29) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 8).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md) (fase-5). Depende de: fase-1, fase-3 e fase-4 (Implementadas; [fase-1](fase-1-conectividade-notaflows.md), [fase-3](fase-3-configuracao-fiscal-api.md), [fase-4](fase-4-catalogo-fiscal-produtos.md)); usa também o vínculo da fase-2. Base normativa: RD3, RD4, RD11, RD12, RD13, RD14, RD15, requisitos §5 itens 3, 4 e 9 do roadmap, contrato pinado `contracts/v1.yaml` 2.0.0 (`POST /v1/{tipo}` com `tipo=nfce`, schemas `EmissaoRequest`, `ItemEmissao`, `Pagamento`), aprendizados do `AGENTS.md` (transação na conexão operacional, Contract+Fake+Real, mensagens de backend em inglês simples traduzidas no Vue, `JsonResource::withoutWrapping`).

## 1. Objetivo e fora de escopo

**Objetivo:** uma comanda (`Attendance`) fechada com `Payment` liquidado vira uma **NFC-e `pendente`** na NotaFlows, automaticamente ou por ação manual conforme o gatilho configurado por canal (salão / delivery). A fase entrega: o **mapper** comanda→`EmissaoRequest` (itens com snapshot da fase-4, pagamentos `tPag`, troco, `presenca` por canal, rateio de acréscimos/desconto), a entidade **`FiscalNote`** (conexão operacional do venue, RD11), o **job idempotente** com retry/backoff e replay (`Idempotency-Key` RD13), os **bloqueios fail-closed como estado visível** (RD14) e o **painel de notas** (`FiscalNote/Index.vue`) com as ações de emitir, reenviar e reemitir. A nota nasce e termina nesta fase em `pendente`; autorização, rejeição SEFAZ, XML/PDF chegam na fase-6.

**Fora de escopo (com a fase que absorve):**
| Item | Fase |
|---|---|
| Consulta de status, webhook, polling de reconciliação, estados `autorizada`/`rejeitada`/`denegada`/`cancelada`/`erro`/`em_contingencia`, XML/PDF | fase-6 |
| Cancelamento de NFC-e | fase-7 |
| Contingência offline (`contingencia.modo=offline`) | futura (entra com produção) |
| NFe 55, destinatário identificado (CPF na nota), cadastros `/clientes`/`/produtos` | RD3/RD15; dívida D-1 |
| Emissão para pagamento consolidado de mesa (um `Payment` cobrindo várias comandas) e para excedente retido como crédito de mesa | dívida D-2 (fica `bloqueada` com motivo explícito) |
| Cobrança atacado / teto (só o **efeito** 403 é tratado aqui) | fase-8 |
| Produção fiscal (ambiente de homologação é o alvo, RD8) | gate externo |
| Cálculo tributário e catálogo (já resolvidos pela fase-4) | fase-4 |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Cliente HTTP: `NotaFlowsContract::enviar(principal, metodo, caminho, corpo, chaveIdempotencia)`; `NotaFlowsClient` faz retry próprio (conexão/5xx/429, só com `Idempotency-Key`), renova 401 uma vez; `FakeNotaFlowsClient` registra requisições e **reaplica a resposta gravada por chave** (409 `chave_idempotencia_reutilizada` se o corpo mudar) | existe | `app/Services/NotaFlows/NotaFlowsClient.php:60-150`; `FakeNotaFlowsClient.php:64-120` |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` **não** lista `/v1/nfce`: sem a chave a validação local não recusaria `POST /v1/nfce` | lacuna a fechar (T5.4) | `app/Services/NotaFlows/NotaFlowsRotas.php:14-26` |
| Exceções tipadas: `NotaFlowsAcessoNegadoException` (403, não transitória), `NotaFlowsValidacaoException` (422), `NotaFlowsConflitoException`, `NotaFlowsLimiteException`/`ServidorException`/`ConexaoException` (`ehTransitoria()` true), `NotaFlowsAutenticacaoException`; todas expõem `status()`, `codigo()`, `erros()`, `retryAfter()` | existe | `app/Exceptions/NotaFlows/*.php`; fase-1 tabela de erros (linha 100) |
| Principal delegado do venue: `NotaFlowsCredencialResolver::principalDoVenue(Venue)` (lança `NotaFlowsProvisionamentoException` `vinculo_inexistente`/`vinculo_em_estado_invalido`); vínculo na `saas` (`NotaFlowsOrganizacao`) | existe | `app/Services/NotaFlows/NotaFlowsCredencialResolver.php` |
| `VenueFiscalSettings` (operacional, `BelongsToVenue`+`HasOperationalConnection`): `crt`, `serie_nfce`, `emitente_referencia`, `certificado_referencia`, `csc_id`/`csc_configurado_em`, padrões do catálogo (fase-4); **sem colunas de gatilho** | existe | `app/Models/Settings/VenueFiscalSettings.php`; migration `2026_12_22_100000_create_venue_fiscal_settings_table.php` |
| Fase-4: `MontarSnapshotFiscalItemAction::executeParaTodos(Collection<OrderItem>, ?VenueFiscalSettings): array<string, array>` (tudo-ou-nada, lança `CatalogoFiscalIncompletoException`), `SnapshotFiscalItem::valorUnitarioComAdicionais()`/`paraItemEmissao()`, `OrderItem::gravarSnapshotFiscal(array, bool $substituir=false)`/`possuiSnapshotFiscal()` | existe | `app/Actions/NotaFlows/MontarSnapshotFiscalItemAction.php`; `app/Support/NotaFlows/SnapshotFiscalItem.php`; `app/Models/Orders/OrderItem.php` |
| Pedido: `Attendance` 1—N `Order` 1—N `OrderItem` (`quantity` int, `unit_price` decimal, `modifiers.extra_price_snapshot`); `Attendance` 1—1 `Payment` (`attendance_id` único) 1—N `PaymentItem` (`method` enum, `amount`); `Payment` guarda `items_total`, `cover_charge_total`, `service_fee_total`, `delivery_fee_total`, `discount_amount`, `grand_total`, `change_amount`; `Attendance` 1—1 `DeliveryOrder` (`fulfillment_type` ∈ `delivery`,`pickup`) quando é delivery | existe | `app/Models/Orders/*.php`, `app/Models/Payment/Payment.php:22-53`, `database/migrations/operational/2026_09_01_110200_create_delivery_orders_table.php:18` |
| `grand_total = items_total + cover + service_fee + delivery_fee − discount`; `PaymentItem.amount` é o valor **entregue** (inclui o que gera troco); `change_amount` só é gravado quando não vira crédito de mesa; pagamento de mesa consolidado tem `items_total` maior que os itens da própria comanda | existe | `app/Services/Payment/PaymentService.php:18-67`; `RegisterPaymentAction.php:150-225`; comentário em `PaymentService.php:94-98` |
| Ponto único de fechamento: `CloseAttendanceAction::execute(Attendance, bool $requirePayment=true)` — chamado por `RegisterPaymentAction` (dentro de `DB::connection(operacional)->transaction`) e por `AdvanceDeliveryOrderStatusAction` (delivery entregue). Comandas "companheiras" fecham com `requirePayment=false` (sem `Payment` próprio) | existe | `app/Actions/Orders/CloseAttendanceAction.php`; `app/Actions/Kitchen/AdvanceDeliveryOrderStatusAction.php:44-50` |
| `FiscalNote`: só scaffold (`FiscalNote/Index.vue`, rota `fiscal-note.index` com `module:fiscal_note`); **nenhum model/migration/job de nota**; `Schedule` já agenda `notaflows:reconciliar` | existe | `routes/web/operational.php:183`; `routes/console.php:31`; `rg -n "fiscal_notes" app database` → vazio |
| Jobs existentes setam `app()->instance('tenant'/'operational_connection'/'operational_is_dedicated')` **sem restaurar** (`CreateVenueDefaultsJob`) — seguro só em worker; **quebra a fila `sync`** dentro de requisição | existe (hazard) | `app/Jobs/Venue/CreateVenueDefaultsJob.php:54-60`; `app/Support/OperationalConnection.php` |
| Convenção de testes: PHPUnit, `RefreshAllDatabases`, helper `prepararVenue`, `FakeNotaFlowsClient` rebindado em `NotaFlowsContract`, `phpunit.xml` com `QUEUE_CONNECTION=sync`; `.env.example` `QUEUE_CONNECTION=database` | existe | `tests/Feature/NotaFlows/VenueFiscalControllerTest.php:1-70`; `.env.example:50` |
| Mascaramento | (1) **fila `sync` em teste × `database` em produção**: o contexto do venue na requisição precisa sobreviver ao job `sync` (T5.5 prova); (2) o `Fake` aceita qualquer corpo e idempotência por chave **em memória** — o payload é validado contra o schema `EmissaoRequest` pinado (T5.3) e a unicidade/ordem das tentativas contra o banco (T5.5); (3) `RefreshAllDatabases` usa um banco só: isolamento entre venues vem da conexão, não provado em teste — provado só o filtro por `venue_id`; (4) o Fake não devolve 403/422 reais: o teste programa as exceções reais da fase-1 | análise do código |
| Dívidas herdadas | sem pendência bloqueante das revisões das fases 1–4 e 9; dívida da fase-4 D-4 (origem ≠ 0 no CRT 3) segue para o smoke G2 desta fase | `docs/plans/notaflows/fase-*-code-review.md` |

## 3. Decisões

| ID | Decisão | Opções | Motivo | Consequência |
|---|---|---|---|---|
| D1 (RD11) | **Unidade de emissão = a comanda (`Attendance`)** (o "pedido" do roadmap): 1 `Payment` ↔ 1 NFC-e. Itens = todos os `OrderItem` de todos os `Order` da comanda | uma nota por `Order`; uma nota por mesa | o pagamento e o fechamento são por comanda; o total fiscal tem de fechar com `Payment.grand_total` | chave de idempotência e unicidade usam `attendance_id` |
| D2 | **`FiscalNote`** (operacional, `fiscal_notes`) rastreia a tentativa de emissão. Colunas e estados na seção 4. **Estados desta fase:** `aguardando`, `enviando`, `pendente`, `bloqueada` (pré-condição local), `bloqueada_provedor` (403), `recusada` (4xx definitivo), `falhou` (desfecho incerto: erro transitório esgotado). Fase-6 acrescenta os estados vindos do provedor | enum maior desde já; sem estado de bloqueio | RD14: bloqueio visível; a fase-6 só estende o enum | enum `FiscalNoteEstado` (T5.1) com `terminalNestaFase()` = `pendente`, `recusada`, `bloqueada` |
| D3 (RD13) | **Chave** `Idempotency-Key = "{venue_id}:{attendance_id}:{tentativa}"` (UUIDs; ≤ 128 chars; casa `^[A-Za-z0-9._:-]{8,128}$`). `tentativa` começa em 1. **Mesma chave ⇒ mesmo corpo**: o `payload` montado é **persistido** na nota na primeira execução e **nunca reconstruído** em retry/reenvio. Nova tentativa (`tentativa+1`, nova chave, novo payload, snapshot substituído) só pela ação `reemitir` (D9) | reconstruir o payload a cada retry | o provedor responde `409 chave_idempotencia_reutilizada` se o corpo mudar; catálogo editado no meio mudaria o corpo | `payload_hash` (sha256 do JSON canônico) conferido antes de cada envio; divergência → `bloqueada` `payload_adulterado` |
| D4 | **Nunca emitir duplicado**: (a) `unique(attendance_id, tentativa)`; (b) no máximo **uma nota "viva"** por comanda (estado ∈ `aguardando`,`enviando`,`pendente`,`bloqueada_provedor`,`falhou`) — índice parcial não existe em todos os bancos, então a regra é imposta por **lock de linha na `Attendance`** (`lockForUpdate`) dentro de `DB::connection(operacional)->transaction` em `SolicitarEmissaoNfceAction` e provada por teste de concorrência lógica; (c) `reemitir` é **recusada** se qualquer nota da comanda tem `referencia` (a nota existe no provedor; reemissão pós-rejeição é da fase-6); (d) transição `→ enviando` por `UPDATE ... WHERE estado IN (...)` atômico (0 linhas = outro worker, o job sai sem enviar) | confiar só na chave do provedor | a chave idempotente protege contra replay, não contra duas chaves distintas para a mesma comanda | testes `SolicitarEmissaoNfceActionTest::test_segunda_solicitacao_com_nota_viva_nao_cria_outra`, `EmitirNfceActionTest::test_claim_atomico_*` |
| D5 (RD12) | **Mapa `tPag`** (classe `App\Support\NotaFlows\TPagMapeamento`): `cash=01`, `credit_card=03`, `debit_card=04`, `pix=17`, `other=99`, **`table_credit=05` (Crédito Loja)**. Evidência: tabela `tPag` da NT 2012/004 da SEFAZ — `05` é "Crédito Loja" (saldo de crédito do cliente no estabelecimento), exatamente a semântica do crédito de mesa (`TableCreditEntry`); `99` ("Outros") fica para `other`. O contrato só restringe a forma `90` (exclusiva de NFe) e trata `forma` como código livre; **aceitação de `05` e `99` pelo provedor é premissa validada no smoke G2** (T5.9). Escape sem deploy: `config('notaflows.tpag_table_credit')` (default `'05'`, validado `^[0-9]{2}$`, e `90` recusado) permite trocar para `99` | `99` para crédito de mesa; criar forma própria | `99` perde a rastreabilidade do crédito e exige `xPag` descritivo que o contrato não expõe; `05` é a forma oficial | RD12 passa a **fechada** (atualizar o roadmap na revisão); `PaymentMethod` desconhecido (caso futuro) → `bloqueada` `forma_pagamento_sem_tpag` |
| D6 | **Rateio de acréscimos e desconto em centavos**, no mapper: `ajuste = cover + service_fee + delivery_fee − discount` (do `Payment`); distribuído entre as linhas **proporcionalmente ao bruto da linha** (maior resto; empate pela ordem estável `order_items.id`). `L_i = bruto_i + ajuste_i` (centavos). **Linha de emissão:** `valor_unitario = ceil(L_i / quantidade)` em centavos, `desconto = quantidade × valor_unitario − L_i` (centavos, ≥ 0, exato em 2 casas). Efeito: `Σ(quantidade×valor_unitario − desconto) = Σ L_i = grand_total` sem arredondamento perdido. Taxa de serviço, couvert e taxa de entrega **não** viram itens (não têm NCM/CFOP e a NFC-e do MLP é só mercadoria — RD3) | itens fiscais próprios para taxas; ignorar as taxas | a nota precisa fechar com o `grand_total` pago; sem campo `outras_despesas` no contrato | validações: `Σ bruto = Payment.items_total` (senão `bloqueada` `pagamento_consolidado`, D-2), `Σ L_i = grand_total` (senão `totais_inconsistentes`), `L_i > 0` (senão `item_sem_valor`) |
| D7 | **`presenca` por canal:** comanda **sem** `DeliveryOrder` → canal `salao`, `presencial`; com `DeliveryOrder` → canal `delivery`; `fulfillment_type=delivery` → `entrega`, `pickup` → `presencial`. `natureza_operacao = "VENDA"` constante (`FiscalNote::NATUREZA_OPERACAO`). **Destinatário omitido** (consumidor não identificado; válido em NFC-e), `informacoes_complementares`, `data_emissao`, `contingencia`, `frete`, `cobranca`, `referencias` ausentes; `serie` = `venue_fiscal_settings.serie_nfce`; `emitente` = `emitente_referencia` | CPF na nota; retirada = `entrega` | contrato: NFC-e aceita só `presencial`/`entrega`; retirada no balcão é presencial | destinatário vira dívida D-1 |
| D8 (RD4) | **Gatilho por canal** em `venue_fiscal_settings`: `nfce_gatilho_salao` e `nfce_gatilho_delivery` (enum `GatilhoEmissao`: `manual`, `automatico`; **default `manual`** — nada é emitido sem o admin habilitar). Edição por rota própria `PUT /settings/fiscal/gatilhos` (não mexe em `UpdateVenueFiscalSettingsAction` da fase-3). O gatilho `automatico` **só dispara** com venue fiscalmente pronto (`emitente_referencia`, `certificado_referencia`, `csc_configurado_em` preenchidos e vínculo operável); se não estiver pronto, a nota é **criada como `bloqueada` `venue_fiscal_incompleto`** (visível, com ação de reenvio) em vez de silenciar | default `automatico`; bloquear a edição do gatilho até estar pronto | emitir por padrão é risco fiscal; silenciar esconde o problema (RD14) | `AGENDAMENTO` roda dentro do fechamento: nunca lança (T5.6) |
| D9 | **Três ações de operador**: emitir/reenviar/reemitir exigem `owner` ou `general_manager` (mesma régua do Settings fiscal; `section_manager` e `attendant` só **veem** o estado da nota no pagamento). `emitir` (cria `tentativa=1`; comanda fechada com `Payment` liquidado e sem nota viva); `reenviar` (mesma tentativa/chave/payload; estados `falhou`, `bloqueada_provedor`, e `bloqueada` **apenas** quando o motivo é pré-envio retomável: `venue_fiscal_incompleto`, `vinculo_indisponivel`); `reemitir` (`tentativa+1`; estados `bloqueada` por dado da comanda/catálogo e `recusada`; só sem nota com `referencia`, D4c) | uma ação "tentar de novo" | reenviar é seguro (idempotente); reemitir muda o corpo, então precisa de chave nova e de regra de não duplicar | T5.7 |
| D10 (RD14) | **Mapa de erro do provedor → estado**: 2xx → `pendente`; 403 → `bloqueada_provedor` (código do provedor preservado: `emissao_bloqueada_por_inadimplencia`, `teto_de_consumo_atingido`, `revendedor_suspenso`, `revendedor_encerrado`, `requer_usuario`, `vinculo_sem_escopo`; código desconhecido → `acesso_negado`); 400/409/422 → `recusada` (inclui `409 chave_idempotencia_reutilizada` e 422 de validação fiscal como `troco_sem_pagamento_dinheiro`); 401 persistente, 429, 5xx, conexão, `503 cobranca_configuracao_invalida` e resposta 2xx sem `referencia` → retry do job e, esgotado, `falhou` (desfecho incerto ⇒ só `reenviar`). **Sem bypass:** 403 nunca dispara outra rota, outra credencial nem nova chave | tratar 403 como transitório | RD14 e requisito §5 item 9 | `Retry-After` do 429 vira `release()` do job |
| D11 | **Contexto do venue em job:** classe nova `App\Support\NotaFlows\ExecutarNoContextoDoVenue::executar(Venue, Closure): mixed` — **define** `tenant`, `operational_connection`, `operational_is_dedicated`, executa e **restaura os valores anteriores** (ou os desvincula se não existiam) no `finally`. Usada pelo job e pelo comando de varredura; não altera `CreateVenueDefaultsJob` | reutilizar o padrão do `CreateVenueDefaultsJob` | o padrão atual apaga/mantém contexto errado quando o job roda `sync` dentro da requisição | matriz da seção 5 |
| D12 | **Retry/backoff do job `EmitirNfceJob`:** `tries=6`, `backoff()` = `[30,120,300,900,1800]` s; erro transitório → relança (worker reagenda), `NotaFlowsLimiteException` com `retryAfter` → `release($retryAfter)`; `failed()` (esgotado ou exceção inesperada) grava `falhou` `emissao_esgotada`. **Varredura** `notaflows:retomar-emissoes` (agendada `everyFiveMinutes`, `onOneServer`, `withoutOverlapping`): para cada vínculo operável, notas `aguardando` com `updated_at` < 5 min e `enviando` com `updated_at` < 10 min voltam à fila com a **mesma chave** (cobre worker morto e job perdido) | só retry do worker | "falhas de rede não perdem emissão" (critério do roadmap) | T5.5, T5.6 |
| D13 | **Auditoria** (`AuditLogger::record`) só em ações de operador: `notaflows.nfce.solicitada`, `.reenviada`, `.reemitida`, `.gatilhos_atualizados` com `after` = `{attendance_id, tentativa, estado}` / os 2 gatilhos. Eventos do job viram **log estruturado** `notaflows.emissao.*` (`venue_id`, `fiscal_note_id`, `estado`, `codigo`, `status_http`) **sem payload, sem segredo** | auditar o job | o job não tem ator; o log basta para observabilidade (requisito não funcional) | testes de log em T5.5 |
| D14 | **Mensagens**: backend devolve frases curtas em inglês (`NotaFlowsMensagensEmissao::paraCodigo(string): string`, mapa fechado, fallback genérico); a UI traduz (`useTranslate()`, `resources/translations/{en,es,pt}/FiscalNotes.json`) | texto em português no backend | convenção do projeto (`AGENTS.md`) | T5.8 |

Perguntas ao usuário: **nenhuma** para fechar a spec. Itens que o usuário deve **confirmar** na revisão do plano: (1) `table_credit=05` com escape por config e validação no smoke (D5); (2) unidade de emissão = comanda e bloqueio explícito do pagamento consolidado de mesa (D1, D-2); (3) gatilho default `manual` (D8); (4) emitir/reenviar/reemitir só para `owner`/`general_manager` (D9).

## 4. Modelo de dados / contratos externos

**Migrations** (operacionais, `database/migrations/operational/`; nunca editar migrations existentes — P16; `up()` idempotente com `Schema::hasTable/hasColumn`; `down()` real):

| Migration | Alteração | `down()` |
|---|---|---|
| `2026_12_30_100000_create_fiscal_notes_table.php` | cria `fiscal_notes` (abaixo) | `Schema::dropIfExists('fiscal_notes')` (dados fiscais de emissão são recriáveis pela fila; notas já aceitas continuam no provedor) |
| `2026_12_30_100100_add_nfce_triggers_to_venue_fiscal_settings_table.php` | `venue_fiscal_settings`: `nfce_gatilho_salao` string(12) default `'manual'`, `nfce_gatilho_delivery` string(12) default `'manual'` | `dropColumn` das 2 colunas |

**Tabela `fiscal_notes`:**
| Coluna | Tipo | Regra |
|---|---|---|
| `id` | uuid PK | `HasUuids` |
| `venue_id` | uuid, index | `BelongsToVenue` (TenantScope) |
| `attendance_id` | uuid, FK → `attendances` `cascadeOnDelete` | comanda emitida |
| `tentativa` | unsignedSmallInteger default 1 | `unique(attendance_id, tentativa)` |
| `tipo` | string(10) default `nfce` | só `nfce` (RD3) |
| `estado` | string(30) | enum `FiscalNoteEstado` |
| `origem` | string(12) | `automatica` \| `manual` |
| `canal` | string(10) | `salao` \| `delivery` |
| `solicitada_por` | uuid null | usuário da ação manual (sem FK) |
| `chave_idempotencia` | string(128) | D3 |
| `payload` | json null | corpo enviado, gravado 1× na primeira execução (D3); **sem destinatário** |
| `payload_hash` | char(64) null | sha256 do JSON canônico do `payload` |
| `referencia` | uuid null | referência da nota na NotaFlows (resposta 2xx) |
| `ambiente` | string(20) null | `homologacao`/`producao` conforme a resposta |
| `status_provedor` | string(30) null | status devolvido (`pendente`) |
| `motivo_codigo` | string(60) null | código estável de bloqueio/recusa/falha |
| `motivo_detalhe` | json null | `pendencias` do catálogo (fase-4) ou `erros` do provedor (≤ 10 itens `{campo, mensagem ≤ 200}`) |
| `valor_total` | decimal(10,2) | `grand_total` da nota |
| `enviada_em` / `tentativas_envio` | timestamp null / unsignedSmallInteger default 0 | incrementa a cada chamada ao provedor |
| `created_at`/`updated_at` | timestamps | |

**Enums novos:** `App\Enums\FiscalNoteEstado` (valores da D2) com `viva(): bool` (`aguardando`,`enviando`,`pendente`,`bloqueada_provedor`,`falhou`), `podeReenviar(?string $motivo): bool`, `podeReemitir(): bool`; `App\Enums\GatilhoEmissao` (`manual`,`automatico`); `App\Enums\CanalFiscal` (`salao`,`delivery`).

**Classes novas (nomes exatos):**
- `App\Models\Fiscal\FiscalNote` (`$fillable = []`; escrita só por Actions com `forceFill`), `App\Models\Fiscal\FiscalNoteFactory` em `Database\Factories\Fiscal\FiscalNoteFactory`.
- `App\Support\NotaFlows\TPagMapeamento` (T5.2), `App\Support\NotaFlows\RateioFiscal` (T5.2), `App\Support\NotaFlows\NotaFlowsMensagensEmissao` (T5.5).
- `App\Actions\NotaFlows\MontarEmissaoNfceAction` (T5.3) + `App\Support\NotaFlows\MontagemEmissao` (DTO `final readonly`: `payload`, `snapshots`, `valorTotal`, `canal`).
- `App\Services\NotaFlows\NotaFlowsEmissaoApi` (T5.4).
- `App\Support\NotaFlows\ExecutarNoContextoDoVenue`, `App\Jobs\NotaFlows\EmitirNfceJob`, `App\Actions\NotaFlows\EmitirNfceAction` (T5.5).
- `App\Actions\NotaFlows\SolicitarEmissaoNfceAction`, `AgendarEmissaoAutomaticaNfceAction`, `AtualizarGatilhosNfceAction`, `App\Console\Commands\RetomarEmissoesNotaFlows` (`notaflows:retomar-emissoes`) (T5.6).
- `App\Actions\NotaFlows\ReenviarEmissaoNfceAction`, `ReemitirNfceAction`, `App\Http\Controllers\FiscalNote\NotasController` (T5.7).

**Contrato externo — `POST /v1/nfce`** (principal delegado; escopo `notas:emitir`; `Idempotency-Key` obrigatória): corpo `EmissaoRequest` montado em T5.3:
```
{ emitente: uuid, serie: int, natureza_operacao: "VENDA",
  itens: [ItemEmissao…],            // SnapshotFiscalItem::paraItemEmissao
  pagamentos: [{forma: "01", valor: "10.00"}…],
  valor_total: "10.00", troco: "0.00", presenca: "presencial"|"entrega" }
```
Respostas: `202` (nota `pendente`) → `pendente`; `200` + `Idempotent-Replay: true` → idem (replay); `403`/`400`/`409`/`422`/`429`/`5xx` conforme D10. A resposta é lida por `NotaFlowsEmissaoApi` (campos usados: `referencia` (uuid), `status`, `ambiente` — o schema `NotaResposta` pinado define os nomes; o teste de ponta a ponta valida o payload contra `EmissaoRequest`).

**Rotas Neurabar** (`routes/web/operational.php`):
| Verbo/caminho | Nome | Middleware | Ação |
|---|---|---|---|
| `GET /fiscal-note` (existente) | `fiscal-note.index` | `module:fiscal_note`, `role:owner,general_manager` | painel: notas (25/página, filtro `?estado=`) e aba "sem nota" (comandas fechadas ≤ 30 dias com `Payment` liquidado e sem nota) |
| `POST /fiscal-note/comandas/{attendance}/emitir` | `fiscal-note.emitir` | idem | `SolicitarEmissaoNfceAction` (origem `manual`) |
| `POST /fiscal-note/notas/{fiscalNote}/reenviar` | `fiscal-note.reenviar` | idem | `ReenviarEmissaoNfceAction` |
| `POST /fiscal-note/notas/{fiscalNote}/reemitir` | `fiscal-note.reemitir` | idem | `ReemitirNfceAction` |
| `PUT /settings/fiscal/gatilhos` | `settings.fiscal.gatilhos` | grupo `settings.fiscal.` existente | `AtualizarGatilhosNfceAction`; corpo `{nfce_gatilho_salao, nfce_gatilho_delivery}` ∈ `manual,automatico` |

A rota existente `fiscal-note.index` hoje só tem `module:fiscal_note`; esta fase **acrescenta** `role:owner,general_manager`. Atendentes veem só o selo de estado na tela de pagamento (T5.8, prop `fiscalNote` apenas leitura). Erros HTTP: validação → 422 com `errors`; comanda/nota de outro venue → 404 (TenantScope); estado não permitido → 409 com `codigo` (tabela de cada tarefa).

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP | Worker assíncrono (`database`) | Job `sync` dentro de requisição | CLI (`notaflows:retomar-emissoes`) | Teste |
|---|---|---|---|---|---|
| Contexto do venue (`tenant`, `operational_connection`, `operational_is_dedicated`) | `SetVenueContext` define; ações usam o contexto da requisição | `ExecutarNoContextoDoVenue` **define**; ao fim **restaura o anterior** (nenhum → desvincula) | idem, **restaura o contexto da requisição** (não limpa) | comando envolve cada venue em `ExecutarNoContextoDoVenue` | `setUp` limpa; `ExecutarNoContextoDoVenueTest` |
| Transação | `DB::connection(operacional)->transaction` em `SolicitarEmissaoNfceAction` (nota + lock da comanda); hook roda **após** o commit do fechamento (`dispatch()->afterCommit()`) | claim atômico `UPDATE … WHERE estado IN (…)` (sem transação longa: **nenhuma chamada HTTP dentro de transação**) | `afterCommit` adia o job até o commit da requisição externa (fechamento de comanda dentro de `RegisterPaymentAction`) | idem worker | `FechamentoDispara…Test::test_job_so_roda_apos_commit` |
| Chave de idempotência / payload persistido | gerados na criação da nota (chave) e na 1ª execução do job (payload) | reuso do `payload` gravado em retries | idem | reuso | `EmitirNfceActionTest::test_retry_reenvia_o_mesmo_corpo_e_a_mesma_chave` |
| Snapshot fiscal do `OrderItem` | N/A (a gravação é do job) | grava 1× em transação; retry reutiliza (não chama `substituir`) | idem | N/A | `EmitirNfceActionTest::test_snapshot_gravado_uma_vez` |
| Cache de token NotaFlows | N/A | `NotaFlowsTokenManager` por principal (já existente) | idem | idem | fase-1 |
| Erro no meio | falha ao criar nota/dispatch **não** desfaz o fechamento da comanda (hook captura e loga) | exceção transitória → relança (backoff); definitiva → grava estado; worker morto → varredura reenfileira | exceção no job `sync` **não propaga** para a requisição de pagamento (`EmitirNfceJob` captura e grava estado; só transitórias relançam, e o hook roda o job `afterCommit` sem quebrar a resposta) | exceção por venue não interrompe os demais (`report`) | `FechamentoDispara…Test::test_falha_do_hook_nao_impede_o_fechamento` |

Interações:
- **Fechamento da comanda × job de emissão:** o hook roda dentro de `CloseAttendanceAction`, que é chamada dentro da transação de `RegisterPaymentAction`. O job é `afterCommit`; se a transação externa der rollback, o job **não** é despachado e a nota (criada na mesma transação) some junto. Teste: `FechamentoDisparaEmissaoTest::test_rollback_do_pagamento_nao_deixa_nota_nem_job`.
- **Job middleware de contexto × fila `sync`:** o job `sync` roda no meio da requisição; `ExecutarNoContextoDoVenue` restaura o contexto no `finally`, então o restante da requisição continua na conexão correta. Teste: `ExecutarNoContextoDoVenueTest::test_dispatch_sincrono_preserva_contexto_da_requisicao`.
- **Varredura × worker:** ambos podem pegar a mesma nota; o claim atômico (D4d) garante um envio por vez e a chave idempotente protege o caso extremo. Teste: `EmitirNfceActionTest::test_dois_workers_enviam_uma_vez`.
- **Reenviar × reemitir × fase-6:** `reemitir` é recusada quando existe `referencia`; a fase-6 (webhook) pode alterar o estado de uma nota `pendente` enquanto o operador age; as ações revalidam o estado sob `lockForUpdate`. Teste: `ReemitirNfceActionTest::test_recusa_quando_ha_nota_com_referencia`.
- **Gatilho (`venue_fiscal_settings`) × `UpdateVenueFiscalSettingsAction` (fase-3):** colunas disjuntas; `PUT /settings/fiscal` não pode zerar os gatilhos. Teste: `GatilhosNfceTest::test_update_fiscal_da_fase_3_preserva_gatilhos`.
- **Catálogo (fase-4) × reenvio:** editar o catálogo depois de gravado o snapshot/payload **não** altera a nota em reenvio. Teste: `EmitirNfceActionTest::test_edicao_do_catalogo_nao_altera_o_corpo_do_reenvio`.

## 6. Tarefas

### T5.1 — Migrations, enums, model `FiscalNote` e factory

**Objetivo:** existir a tabela `fiscal_notes`, os dois gatilhos em `venue_fiscal_settings` e o model protegido contra mass assignment, com reversão real.

**Depende de:** D2, D8.

**Contrato:**
- As 2 migrations da seção 4 (idempotentes; `down()` remove exatamente o criado).
- `App\Enums\FiscalNoteEstado`, `GatilhoEmissao`, `CanalFiscal` (seção 4); `FiscalNoteEstado::viva(): bool`.
- `App\Models\Fiscal\FiscalNote`: `BelongsToVenue`, `HasOperationalConnection`, `HasUuids`, `HasFactory`; `$fillable = []`; `casts()`: `estado => FiscalNoteEstado`, `canal => CanalFiscal`, `payload`/`motivo_detalhe` `array`, `valor_total` `decimal:2`, `enviada_em` `datetime`; relação `attendance(): BelongsTo`; constante `NATUREZA_OPERACAO = 'VENDA'`.
- `VenueFiscalSettings`: `$fillable` **não** ganha os gatilhos (só `AtualizarGatilhosNfceAction` grava, por `forceFill`); `casts()` acrescenta `nfce_gatilho_salao`/`nfce_gatilho_delivery => GatilhoEmissao::class`.
- `FiscalNoteFactory` com estados `aguardando()`, `pendente()`, `bloqueada(string $motivo)`, `falhou()`; estados são só de teste.

**Comportamento por modo:** N/A: sem estado compartilhado (esquema e models).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| segunda nota com a mesma `(attendance_id, tentativa)` | violação de unique | N/A | N/A | `FiscalNoteModelTest::test_unique_attendance_tentativa` |
| `FiscalNote::fill(['estado' => 'pendente'])` | atributo ignorado | N/A | N/A | `FiscalNoteModelTest::test_mass_assignment_ignorado` |
| migration roda duas vezes | não falha nem duplica | N/A | N/A | `FiscalNoteMigrationTest::test_up_e_idempotente` |

**Segurança e privilégio:** escrita só por Actions (`forceFill`); `venue_id` por `BelongsToVenue`; `payload` não contém dado de cliente final nem segredo (provado em T5.3).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalNoteMigrationTest::test_up_cria_tabela_e_colunas_de_gatilho_com_defaults` | colunas da seção 4; gatilhos nascem `manual` | `Schema` + `VenueFiscalSettings` recém-criada | `RefreshAllDatabases` | falha se um default mudar |
| `FiscalNoteMigrationTest::test_up_e_idempotente` | reexecutar `up()` não falha | `$migration->up()` 2× | idem | falha sem `hasTable/hasColumn` |
| `FiscalNoteMigrationTest::test_down_reverte_sem_tocar_nas_demais_colunas` | `down()` remove só o criado; preserva `crt`, `serie_nfce` | `$migration->down()` | idem | falha se `down()` derrubar outra coisa |
| `FiscalNoteModelTest::test_mass_assignment_ignorado` | `fill()` não grava `estado`/`payload`/`referencia` | `new FiscalNote()->fill()` | idem | falha se algo entrar em `$fillable` |
| `FiscalNoteModelTest::test_unique_attendance_tentativa` | índice único | `FiscalNote::factory()` 2× | idem | falha sem o unique |
| `FiscalNoteModelTest::test_scope_de_venue_filtra_notas_de_outro_venue` | `TenantScope` com ruído de 2 venues | consulta com contexto do venue A | idem | falha se faltar `BelongsToVenue` |
| `FiscalNoteModelTest::test_estado_viva_cobre_os_cinco_estados` | `viva()` verdadeiro só nos 5 | enum | PHPUnit | falha se `recusada`/`bloqueada` virarem vivas |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalNoteMigrationTest|FiscalNoteModelTest'` → 7 testes verdes.
- `vendor/bin/sail artisan migrate:status --database=operation_default_1` → as 2 migrations novas listadas como `Ran`.

**Não fazer:**
- Não pôr colunas em `$fillable` "para a factory" — factories são unguarded; o `$fillable` aberto é vetor de escalada de estado.
- Não adicionar índice parcial dependente de SGBD para a regra de nota viva — a regra é de aplicação (D4b).
- Não editar a migration `create_venue_fiscal_settings_table` — nova migration (P16).

**Armadilhas:** P16 (migration aplicada), P17 (`down()` real), P11 (regra de `$fillable` só vale com teste — presente).

### T5.2 — `TPagMapeamento` e `RateioFiscal`

**Objetivo:** existirem as duas funções puras que fecham RD12 e o rateio D6, com o cálculo monetário em centavos inteiros.

**Depende de:** D5, D6.

**Contrato:**
- `App\Support\NotaFlows\TPagMapeamento::forma(PaymentMethod $metodo): string` — mapa da D5; `table_credit` lê `config('notaflows.tpag_table_credit', '05')`; valor fora de `^[0-9]{2}$` ou `90` → `InvalidArgumentException`.
- `TPagMapeamento::agrupar(Collection<int, PaymentItem> $itens): list<array{forma: string, centavos: int, dinheiro: bool}>` — soma por `forma` (centavos de `amount`), ordenada por `forma` ascendente; `dinheiro = (forma === '01')`.
- `App\Support\NotaFlows\RateioFiscal::ratear(array $brutosCentavos, int $ajusteCentavos): list<int>` — devolve `L_i` por linha na mesma ordem; maior resto, empate pelo menor índice; lança `InvalidArgumentException` se `Σ bruto = 0` com `ajuste ≠ 0`, ou se alguma linha ficaria negativa.
- `RateioFiscal::linhaDeEmissao(int $linhaCentavos, int $quantidade): array{valorUnitarioCentavos: int, descontoCentavos: int}` — D6 (`ceil` e desconto exato); `quantidade < 1` → `InvalidArgumentException`.
- `RateioFiscal::formatarCentavos(int $centavos, int $casas): string` — `"12.80"`/`"12.8000"` por divisão inteira (sem `float`).
- `config/notaflows.php` ganha `'tpag_table_credit' => env('NOTA_FLOWS_TPAG_TABLE_CREDIT', '05')`.

**Comportamento por modo:** N/A: sem estado compartilhado (funções puras).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `config tpag_table_credit = '90'` ou `'5'` | `InvalidArgumentException` | N/A (mapper converte em `forma_pagamento_sem_tpag`) | N/A | `TPagMapeamentoTest::test_config_invalida_para_table_credit_lanca` |
| rateio com bruto total 0 e ajuste ≠ 0 | `InvalidArgumentException` | N/A | N/A | `RateioFiscalTest::test_bruto_zero_com_ajuste_lanca` |
| desconto maior que o bruto da linha | `InvalidArgumentException` | N/A | N/A | `RateioFiscalTest::test_linha_negativa_lanca` |

**Segurança e privilégio:** N/A: sem decisão de privilégio nem dado sensível.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `TPagMapeamentoTest::test_mapa_fechado_rd12` | cash=01, credit=03, debit=04, pix=17, other=99, table_credit=05 para **todos** os `PaymentMethod::cases()` | itera o enum | PHPUnit | falha se um case do enum ficar sem forma (novo método sem mapa) |
| `TPagMapeamentoTest::test_table_credit_pode_ser_trocado_por_config` | `config(['notaflows.tpag_table_credit'=>'99'])` muda a forma | `forma()` | idem | falha se ignorar a config |
| `TPagMapeamentoTest::test_config_invalida_para_table_credit_lanca` | `90`/`5`/vazio | idem | idem | falha se aceitar |
| `TPagMapeamentoTest::test_agrupar_soma_por_forma_em_centavos` | 2 itens `pix` + 1 `cash` → 2 linhas, soma exata (`0.1+0.2`) | `agrupar` | idem | falha se usar `float` |
| `RateioFiscalTest::test_ratear_fecha_a_soma_com_acrescimo` | `[1000,2000,333]` + `+500` → `Σ = 3833` | `ratear` | idem | falha se perder centavo |
| `RateioFiscalTest::test_ratear_fecha_a_soma_com_desconto` | ajuste negativo | idem | idem | falha se perder centavo |
| `RateioFiscalTest::test_maior_resto_com_empate_pelo_menor_indice` | determinismo | idem | idem | falha se a ordem variar |
| `RateioFiscalTest::test_linha_de_emissao_exata` | `L=1001, q=3` → vu `334`, desconto `1`; `3×334−1 = 1001` | `linhaDeEmissao` | idem | falha se usar `round` em vez de `ceil` |
| `RateioFiscalTest::test_formatar_centavos` | `1280,2 → "12.80"`; `1280,4 → "12.8000"`; `5,2 → "0.05"` | `formatarCentavos` | idem | falha se usar `float` |
| `RateioFiscalTest::test_bruto_zero_com_ajuste_lanca` / `test_linha_negativa_lanca` | exceções | idem | idem | falha se devolver array |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='TPagMapeamentoTest|RateioFiscalTest'` → 11 testes verdes.

**Não fazer:**
- Não usar `float`/`round()` em dinheiro — `bcadd`/inteiros; `0.1+0.2` quebra o fechamento da nota.
- Não mapear `table_credit` para `01`/`99` por conveniência — D5 fechou em `05` com escape por config.
- Não criar um `default` no `match` do `forma()` — método novo sem mapa precisa falhar o teste do enum.

**Armadilhas:** P5 (o teste do mapa itera o enum real), P12 (entrada ausente sem valor-padrão silencioso).

### T5.3 — `MontarEmissaoNfceAction` (mapper comanda → `EmissaoRequest`)

**Objetivo:** dado uma comanda fechada, produzir o payload `POST /v1/nfce` exato (ou a causa explícita de bloqueio), mais os snapshots por item, sem persistir nada.

**Depende de:** T5.2, fase-4 (snapshot), D1, D6, D7.

**Contrato:**
- `App\Actions\NotaFlows\MontarEmissaoNfceAction::execute(Attendance $attendance, VenueFiscalSettings $settings): MontagemEmissao` — função **pura** (não persiste, não lê `app('tenant')`, não chama HTTP). Carrega `orders.items.modifiers`, `payment.paymentItems`, `deliveryOrder`. Ordem dos itens: `order_items.created_at`, desempate `id`.
- `MontagemEmissao` (`final readonly`): `array $payload`, `array<string, array> $snapshots` (id do `OrderItem` → snapshot v1), `string $valorTotal` ("0.00"), `CanalFiscal $canal`.
- Exceção `App\Exceptions\NotaFlows\EmissaoNfceBloqueadaException extends \RuntimeException`: `codigo(): string` (um de `motivo_codigo` da tabela abaixo), `detalhe(): array` (chave `pendencias` da fase-4 quando o código é `catalogo_fiscal_incompleto`; `[]` nos demais). Lança `CatalogoFiscalIncompletoException` **convertida** em `EmissaoNfceBloqueadaException('catalogo_fiscal_incompleto', ['pendencias'=>…])`.
- Regras, na ordem: (1) comanda `Closed` com `payment` e `payment->isSettled()`; (2) `emitente_referencia` preenchido e `serie_nfce`; (3) ≥ 1 item; (4) snapshots via `MontarSnapshotFiscalItemAction::executeParaTodos` (tudo-ou-nada); (5) bruto por item = `(unit_price + Σ extra_price_snapshot) × quantity` em centavos **usando `SnapshotFiscalItem::valorUnitarioComAdicionais`**; (6) `Σ bruto = round(items_total×100)` senão `pagamento_consolidado`; (7) `ajuste = cover + service_fee + delivery_fee − discount_amount` (centavos) e `RateioFiscal::ratear`; (8) `Σ L_i = round(grand_total×100)` senão `totais_inconsistentes`; todo `L_i > 0` senão `item_sem_valor`; (9) linha por `RateioFiscal::linhaDeEmissao` + `SnapshotFiscalItem::paraItemEmissao(snapshot, quantidade, vu "4 casas", desconto "2 casas")`; (10) pagamentos por `TPagMapeamento::agrupar`; `troco = round(change_amount×100)`; `Σ pagamentos − troco = grand_total` senão `pagamento_excede_total` (se `Σ − troco > total`, p.ex. excedente retido como crédito de mesa, D-2) ou `pagamento_insuficiente`; (11) `troco > 0` exige `Σ dinheiro ≥ troco` senão `troco_sem_pagamento_dinheiro`; (12) `presenca`/`canal` por D7; (13) monta o payload da seção 4 (chaves exatas; **sem** `destinatario`).
- Tabela de `motivo_codigo` de bloqueio local: `comanda_nao_fechada`, `pagamento_nao_liquidado`, `venue_fiscal_incompleto`, `comanda_sem_itens`, `catalogo_fiscal_incompleto`, `pagamento_consolidado`, `totais_inconsistentes`, `item_sem_valor`, `pagamento_excede_total`, `pagamento_insuficiente`, `troco_sem_pagamento_dinheiro`, `forma_pagamento_sem_tpag`.

**Comportamento por modo:** N/A: sem estado compartilhado (a action recebe `Attendance` e `VenueFiscalSettings` já carregados e usa a conexão dos próprios models — roda igual em HTTP, worker, `sync` e CLI).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| comanda aberta | `EmissaoNfceBloqueadaException` | N/A (T5.5/T5.7 mapeiam) | `comanda_nao_fechada` | `MontarEmissaoNfceActionTest::test_comanda_aberta_bloqueia` |
| `Payment` com saldo | idem | N/A | `pagamento_nao_liquidado` | `…::test_pagamento_com_saldo_bloqueia` |
| sem `emitente_referencia` | idem | N/A | `venue_fiscal_incompleto` | `…::test_sem_emitente_bloqueia` |
| 1 de 3 itens sem NCM | idem com `pendencias` de todos | N/A | `catalogo_fiscal_incompleto` | `…::test_catalogo_incompleto_bloqueia_a_nota_inteira` |
| `Payment.items_total` ≠ itens da comanda | idem | N/A | `pagamento_consolidado` | `…::test_pagamento_de_mesa_consolidado_bloqueia` |
| troco 5,00 e só `pix` | idem | N/A | `troco_sem_pagamento_dinheiro` | `…::test_troco_sem_dinheiro_bloqueia` |
| soma dos pagamentos − troco ≠ total | idem | N/A | `pagamento_excede_total`/`pagamento_insuficiente` | `…::test_pagamento_que_nao_fecha_o_total_bloqueia` |
| item 100% descontado (`L=0`) | idem | N/A | `item_sem_valor` | `…::test_item_com_valor_zero_bloqueia` |

**Segurança e privilégio:** payload sem dado do cliente final (nome, telefone, endereço, CPF) — o teste varre o JSON e falha se aparecer qualquer atributo de `venueCustomer`/`deliveryAddress`/`customer_identifier`; payload não carrega segredo; nenhum valor do cliente vai a log nesta classe.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `MontarEmissaoNfceActionTest::test_salao_cash_com_troco_monta_payload_completo` | chaves exatas, `presenca=presencial`, `01`, troco, `valor_total` | comanda real via factories + `execute` | `RefreshAllDatabases` | falha se uma chave faltar/sobrar |
| `MontarEmissaoNfceActionTest::test_delivery_usa_presenca_entrega_e_pickup_presencial` | D7 nos 2 `fulfillment_type` | `DeliveryOrder` | idem | falha se pickup virar `entrega` |
| `MontarEmissaoNfceActionTest::test_adicionais_somam_no_valor_unitario` | `10,00 + 2,50 + 0,30` (qtd 2) → bruto `25,60` | `OrderItemModifier` | idem | falha se ignorar adicionais |
| `MontarEmissaoNfceActionTest::test_acrescimos_e_desconto_fecham_o_total_da_nota` | couvert+serviço+entrega−desconto; `Σ(q×vu−desc) = valor_total = grand_total`, sem centavo perdido, em caso com resto (`3 itens × 3,33`) | idem | idem | falha se `Σ` divergir |
| `MontarEmissaoNfceActionTest::test_pagamentos_agrupados_com_tpag_do_rd12` | `pix→17`, `table_credit→05`, 2 `pix` somados | `PaymentItem`s reais | idem | falha se não agrupar/mapear |
| `MontarEmissaoNfceActionTest::test_payload_valida_contra_o_schema_emissao_request_pinado` | payload cumpre `EmissaoRequest` (obrigatórios, tipos, `presenca` ∈ enum NFCe, `troco` pattern, itens contra `ItemEmissao`, `Tributacao`) lendo `contracts/v1.yaml` | mesmo leitor YAML de `NotaFlowsContratoPinadoTest` | idem | falha se uma chave fora do schema for emitida |
| `MontarEmissaoNfceActionTest::test_payload_nao_contem_dados_do_cliente_final` | varredura | comanda com `venueCustomer` e endereço | idem | falha se vazar |
| `MontarEmissaoNfceActionTest::test_execute_nao_persiste_nada` | `OrderItem` sem snapshot e nenhum `FiscalNote` | `execute` + `fresh()` | idem | falha se gravar |
| `MontarEmissaoNfceActionTest::test_*` da tabela de erros (8 casos) | cada `codigo` | `execute` | idem | falha se não lançar ou usar outro código |
| `MontarEmissaoNfceActionTest::test_ordem_dos_itens_e_estavel` | mesma entrada → mesmo JSON canônico (2 execuções) | `execute` 2× | idem | falha se a ordem variar (hash mudaria) |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=MontarEmissaoNfceActionTest` → 17 testes verdes.

**Não fazer:**
- Não usar `Payment.grand_total` para "forçar" o fechamento ajustando o pagamento — divergência é bloqueio, não correção silenciosa.
- Não incluir taxa de serviço/couvert/entrega como itens fiscais — D6.
- Não gravar o snapshot aqui — quem grava é `EmitirNfceAction` (T5.5), uma vez por tentativa.
- Não enviar `destinatario` com CPF/nome do cliente — D7/D-1; NFC-e sem destinatário é válida.
- Não ler `app('tenant')`/`VenueFiscalSettings::query()` — recebe por parâmetro (roda em job).

**Armadilhas:** P5 (o teste do schema valida o payload real), P10 (nomes das chaves do contrato), P12 (nenhum default silencioso), P1 (classe sem estado).

### T5.4 — `NotaFlowsEmissaoApi` e rota idempotente `/v1/nfce`

**Objetivo:** existir a chamada tipada `POST /v1/nfce` com a chave obrigatória validada localmente e a resposta normalizada.

**Depende de:** fase-1, D3, D10.

**Contrato:**
- `App\Services\NotaFlows\NotaFlowsEmissaoApi::__construct(NotaFlowsContract $cliente)`; `emitirNfce(NotaFlowsPrincipal $principal, string $chave, array $payload): array{referencia: string, status: string, ambiente: ?string, replay: bool}` — `POST /v1/nfce`, corpo = payload, `Idempotency-Key = $chave`. Exige `principal` delegado (`NotaFlowsRequisicaoInvalidaException` `principal_invalido` caso contrário, como `NotaFlowsConfiguracaoFiscalApi`). 2xx sem `referencia` uuid → `NotaFlowsProtocoloException` (`codigo` `resposta_sem_referencia`). A referência lê `referencia` ou `dados.referencia` (nome conferido contra `NotaResposta` do contrato pinado).
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` ganha `'/v1/nfce'`; sem chave → `chave_idempotencia_ausente` (local, sem I/O).
- O binding do `NotaFlowsContract` e o `FakeNotaFlowsClient` não mudam.

**Comportamento por modo:** N/A: sem estado compartilhado (a classe não guarda estado; token é do `NotaFlowsTokenManager`).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `POST /v1/nfce` sem chave | recusa local, nenhuma requisição | N/A | `chave_idempotencia_ausente` | `NotaFlowsEmissaoApiTest::test_sem_chave_recusa_localmente` |
| principal revendedor | recusa local | N/A | `principal_invalido` | `…::test_exige_principal_delegado` |
| 202 sem `referencia` | `NotaFlowsProtocoloException` | N/A | `resposta_sem_referencia` | `…::test_resposta_sem_referencia_lanca` |
| replay `200` + `Idempotent-Replay` | `replay=true`, mesma referência | N/A | N/A | `…::test_replay_devolve_a_mesma_referencia` |

**Segurança e privilégio:** só principal delegado com escopo `notas:emitir` (já nos 5 escopos RD16); corpo/token nunca em mensagem de exceção (já garantido pelo cliente; o teste confere).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsEmissaoApiTest::test_emite_nfce_com_chave_e_corpo` | `POST /v1/nfce`, header, corpo idêntico | `FakeNotaFlowsClient` + `afirmarEnviado` | PHPUnit | falha se o caminho/verbo mudar |
| `NotaFlowsEmissaoApiTest::test_sem_chave_recusa_localmente` | local, 0 requisições | idem | idem | falha se `/v1/nfce` sair da lista |
| `NotaFlowsEmissaoApiTest::test_replay_devolve_a_mesma_referencia` | mesma chave+corpo → replay | idem | idem | falha se normalizar errado |
| `NotaFlowsEmissaoApiTest::test_mesma_chave_com_corpo_diferente_lanca_conflito` | `409 chave_idempotencia_reutilizada` | idem | idem | falha se o Fake aceitar |
| `NotaFlowsEmissaoApiTest::test_http_real_envia_authorization_e_idempotency_key` | com `NotaFlowsClient` + `Http::fake()`/`preventStrayRequests` | driver real | idem | falha se faltar o header |
| `NotaFlowsContratoPinadoTest` (existente, ajustado) | lista de rotas com chave inclui `/v1/nfce` e confere com o contrato | leitor YAML | idem | falha se a lista divergir do contrato |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest|NotaFlowsClientTest'` → todos verdes (≥ 5 novos).

**Não fazer:**
- Não montar o caminho com `{tipo}` literal — `/v1/nfce`.
- Não repetir a chamada dentro desta classe — retry é do cliente (conexão/5xx/429) e do job (D12).
- Não tratar `403` aqui — a exceção sobe para `EmitirNfceAction` (D10).

**Armadilhas:** P10 (nomes do contrato), P23 (formato da chave com teste).

### T5.5 — Contexto do venue, `EmitirNfceAction` e `EmitirNfceJob`

**Objetivo:** uma nota `aguardando` vira `pendente` (ou o estado de bloqueio/recusa/falha correto) de forma idempotente, com retry/backoff, sem duplicar e sem perder emissão por erro transitório.

**Depende de:** T5.1, T5.3, T5.4, D3, D4, D10, D11, D12.

**Contrato:**
- `App\Support\NotaFlows\ExecutarNoContextoDoVenue::executar(Venue $venue, Closure $fn): mixed` — define `tenant`, `operational_connection` (via `TenantConnectionResolver::resolve`), `operational_is_dedicated`; **restaura os anteriores** no `finally` (se não havia binding, remove-o).
- `App\Jobs\NotaFlows\EmitirNfceJob implements ShouldQueue` (`Dispatchable`, `InteractsWithQueue`, `Queueable`, `SerializesModels` **não** — recebe só `string $venueId, string $fiscalNoteId`); `afterCommit()` no construtor; `tries=6`; `backoff(): array` = `[30,120,300,900,1800]`; `middleware()` → `WithoutOverlapping($fiscalNoteId)->releaseAfter(60)->expireAfter(300)`; `handle(EmitirNfceAction $action)`: carrega o `Venue` (saas), roda `ExecutarNoContextoDoVenue` e chama `$action->execute($fiscalNoteId)`; `failed(Throwable)`: grava `falhou` `emissao_esgotada` dentro do contexto do venue.
- `App\Actions\NotaFlows\EmitirNfceAction::execute(string $fiscalNoteId): void` (roda **dentro** do contexto do venue). Passos, nesta ordem:
  1. Carrega a nota; se `estado` ∉ {`aguardando`,`falhou`,`bloqueada_provedor`,`bloqueada` com motivo retomável} → retorna sem fazer nada.
  2. **Claim atômico:** `UPDATE fiscal_notes SET estado='enviando', updated_at=now() WHERE id=? AND estado IN (…)`; 0 linhas → retorna.
  3. Se `payload` nulo: carrega comanda + `VenueFiscalSettings` do venue, chama `MontarEmissaoNfceAction`; `EmissaoNfceBloqueadaException` → estado `bloqueada` + `motivo_codigo`/`motivo_detalhe`, **sem chamada ao provedor**; em seguida, em **uma transação** `DB::connection(operacional)->transaction`: grava snapshots dos itens sem snapshot (`gravarSnapshotFiscal($s, $tentativa > 1)`; itens que já têm snapshot e `tentativa = 1` são reutilizados), grava `payload` + `payload_hash` + `valor_total`.
  4. Se `payload` existe: confere `payload_hash`; divergência → `bloqueada` `payload_adulterado`.
  5. `NotaFlowsCredencialResolver::principalDoVenue` (falha → `bloqueada` `vinculo_indisponivel`); `NotaFlowsEmissaoApi::emitirNfce(principal, chave, payload)` **fora de transação**, `tentativas_envio++`, `enviada_em`.
  6. Resposta → `pendente` (`referencia`, `ambiente`, `status_provedor`, limpa `motivo_*`). Exceções pela tabela D10: 403 → `bloqueada_provedor`; 400/409/422 → `recusada` (`motivo_detalhe.erros` sanitizado); transitórias/401/protocolo → volta a `aguardando` (mantendo o payload) e **relança** para o worker (429: `release(retryAfter)` via exceção própria `App\Exceptions\NotaFlows\EmissaoReagendadaException(int $segundos)` capturada no job).
- `App\Support\NotaFlows\NotaFlowsMensagensEmissao::paraCodigo(string $codigo): string` — frases curtas em inglês para todos os `motivo_codigo` desta fase.
- Logs estruturados `notaflows.emissao.{enviada,bloqueada,bloqueada_provedor,recusada,reagendada,falhou}` com `venue_id`, `fiscal_note_id`, `codigo`, `status_http` — **sem payload, sem token, sem segredo**.

**Comportamento por modo:**
- HTTP: N/A (esta tarefa não é chamada por requisição; só pelo job).
- Job em worker: contexto anterior nulo → define → volta a nulo; claim atômico evita envio duplo; transitória relança com backoff.
- Job `sync` dentro de requisição: contexto da requisição restaurado ao fim, inclusive quando o job falha; exceção definitiva vira estado (não propaga); a transitória **não propaga** para o pagamento: `EmitirNfceJob` em conexão `sync` captura e deixa a nota `aguardando` (a varredura a retoma).
- Erro no meio: worker morto entre claim e resposta → nota fica `enviando`; varredura (T5.6) reenvia com a **mesma chave** (replay protege).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| vínculo inexistente/inoperante | `bloqueada` sem chamada ao provedor | N/A | `vinculo_indisponivel` | `EmitirNfceActionTest::test_sem_vinculo_bloqueia_sem_chamar_o_provedor` |
| catálogo incompleto | `bloqueada` + `pendencias`; nenhum snapshot gravado | N/A | `catalogo_fiscal_incompleto` | `…::test_catalogo_incompleto_nao_grava_snapshot_nem_chama` |
| 403 `emissao_bloqueada_por_inadimplencia` | `bloqueada_provedor`, mesma chave guardada | 403 do provedor | `emissao_bloqueada_por_inadimplencia` | `…::test_403_inadimplencia_vira_estado_visivel` |
| 403 `teto_de_consumo_atingido` / `revendedor_suspenso` / `revendedor_encerrado` | `bloqueada_provedor` com o código do provedor | 403 | idem | `…::test_403_codigos_do_provedor_sao_preservados` (dataProvider, 3 casos) |
| 403 com código desconhecido | `bloqueada_provedor` `acesso_negado` | 403 | `acesso_negado` | `…::test_403_desconhecido_vira_acesso_negado` |
| 422 `troco_sem_pagamento_dinheiro` | `recusada` com `erros` | 422 | `troco_sem_pagamento_dinheiro` | `…::test_422_vira_recusada_com_erros_sanitizados` |
| 409 `chave_idempotencia_reutilizada` | `recusada` (não retry) | 409 | `chave_idempotencia_reutilizada` | `…::test_409_reutilizada_nao_e_repetida` |
| 5xx/conexão | volta a `aguardando`, relança; esgotado → `falhou` | N/A | `emissao_esgotada` | `…::test_erro_transitorio_relanca_e_esgota_em_falhou` |
| 429 com `Retry-After: 90` | `release(90)` | 429 | N/A | `EmitirNfceJobTest::test_429_respeita_retry_after` |
| 2xx sem `referencia` | `falhou`-path (retry), nunca `pendente` | N/A | `resposta_sem_referencia` | `…::test_2xx_sem_referencia_nao_marca_pendente` |
| `payload_hash` divergente | `bloqueada`, sem chamada | N/A | `payload_adulterado` | `…::test_payload_adulterado_bloqueia` |

**Segurança e privilégio:** o job roda sem usuário; o principal vem só de `NotaFlowsCredencialResolver` (nunca lê `credencial_secret` direto); `motivo_detalhe.erros` guarda só `{campo, mensagem≤200}` (nunca corpo da requisição, token ou o corpo cru do provedor); nenhum log com payload.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `EmitirNfceActionTest::test_emissao_feliz_marca_pendente_com_referencia` | `pendente`, `referencia`, `ambiente`, 1 requisição com a chave `{venue}:{attendance}:1` | `EmitirNfceJob::dispatch()` (sync) | `RefreshAllDatabases`, Fake rebindado | falha se a chave divergir da D3 |
| `EmitirNfceActionTest::test_snapshot_gravado_uma_vez` | `OrderItem.fiscal_snapshot` gravado; retry não chama `substituir` | job 2× | idem | falha se regravar/lançar |
| `EmitirNfceActionTest::test_retry_reenvia_o_mesmo_corpo_e_a_mesma_chave` | 1ª tentativa 503 → 2ª 202; corpos e chaves idênticos; **nenhuma** segunda nota | Fake programado | idem | falha se reconstruir o payload |
| `EmitirNfceActionTest::test_edicao_do_catalogo_nao_altera_o_corpo_do_reenvio` | NCM do produto mudado entre as tentativas; corpo igual | idem | idem | falha se ler o catálogo no retry |
| `EmitirNfceActionTest::test_dois_workers_enviam_uma_vez` | 2 execuções seguidas sobre a mesma nota → 1 requisição | `execute()` 2× | idem | falha sem claim atômico |
| `EmitirNfceActionTest::test_replay_do_provedor_nao_duplica` | resposta `200`+`Idempotent-Replay` → `pendente`, mesma `referencia` | Fake | idem | falha se criar segunda nota |
| `EmitirNfceActionTest::test_*` da tabela de erros (11 casos) | estado e `motivo_codigo` | Fake com exceções reais da fase-1 | idem | falha se mapear estado errado |
| `EmitirNfceActionTest::test_403_nao_dispara_nova_chave_nem_outra_rota` | após 403, 0 requisições adicionais e `tentativa` continua 1 | Fake | idem | falha se houver bypass |
| `EmitirNfceActionTest::test_logs_nao_contem_payload_nem_segredo` | varre o log capturado (`TestHandler`) | handler | idem | falha se vazar `ncm`/`valor`/token |
| `EmitirNfceJobTest::test_failed_grava_falhou_emissao_esgotada` | `failed()` | chama o ciclo de vida do job | idem | falha se não gravar |
| `ExecutarNoContextoDoVenueTest::test_dispatch_sincrono_preserva_contexto_da_requisição` | `tenant`/`operational_connection` iguais antes e depois; dentro = do venue B | `EmitirNfceJob::dispatch()` sync durante uma "requisição" do venue A | idem | falha se o `finally` limpar em vez de restaurar |
| `ExecutarNoContextoDoVenueTest::test_job_que_falha_restaura_contexto` | idem com exceção | idem | idem | idem |
| `ExecutarNoContextoDoVenueTest::test_sem_contexto_anterior_desvincula_ao_fim` | worker: bindings removidos | `executar` sem binding prévio | idem | falha se o binding vazar |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest'` → todos verdes (≥ 25 testes).
- `vendor/bin/sail artisan queue:work --once --stop-when-empty` com `QUEUE_CONNECTION=database` sobre uma nota `aguardando` (Fake local) → nota `pendente` (smoke local; o smoke real é G2, T5.9).

**Não fazer:**
- Não chamar o provedor dentro de `DB::transaction` — segura conexão e lock durante I/O; o claim é uma linha, curto.
- Não usar `DB::transaction()` sem conexão — `AGENTS.md`: usa `saas`; sempre `DB::connection(OperationalConnection::current())`.
- Não limpar o contexto no `finally` — **restaurar** (quebra a fila `sync`).
- Não reconstruir o payload em retry (D3) nem trocar a chave após 403/5xx.
- Não tratar `403` como transitório nem tentar outra credencial (D10/RD14).
- Não gravar `motivo_detalhe` com o corpo do provedor sem sanitizar.

**Armadilhas:** P1/P2 (estado compartilhado × `sync`), P5 (caminho real = `dispatch`), P12 (entrada ausente), P24 (idempotência provada pelo caminho real).

### T5.6 — Gatilhos por canal, hook no fechamento e varredura

**Objetivo:** nota criada e despachada automaticamente quando o canal está `automatico`, nunca quebrando o fechamento da comanda, com varredura que não perde emissão.

**Depende de:** T5.1, T5.5, D4, D8, D12.

**Contrato:**
- `App\Actions\NotaFlows\SolicitarEmissaoNfceAction::execute(Attendance $attendance, string $origem, ?string $usuarioId = null): FiscalNote` — em `DB::connection(operacional)->transaction`: `lockForUpdate` na `Attendance`; recusa se a comanda não está `Closed` com `Payment` liquidado, ou se existe nota **viva** (D4b); cria `FiscalNote` `aguardando` (`tentativa = max+1` — na 1ª vez `1`; chave D3; `canal` por D7; `valor_total` = `grand_total`) e `EmitirNfceJob::dispatch(venue, nota)` (`afterCommit`). Exceções: `App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException` (`codigo()` ∈ `comanda_nao_fechada`, `pagamento_nao_liquidado`, `nota_em_andamento`, `modulo_indisponivel`).
- `App\Actions\NotaFlows\AgendarEmissaoAutomaticaNfceAction::execute(Attendance $attendance): void` — **nunca lança** (try/catch `Throwable` → `report()` + log `notaflows.emissao.agendamento_falhou`). Regras: módulo `fiscal_note` ativo para o venue; `Payment` existe e liquidado; canal por D7; gatilho do canal = `automatico`; senão retorna sem efeito. Se o venue **não** está pronto (D8: `emitente_referencia`, `certificado_referencia`, `csc_configurado_em`, vínculo operável) cria a nota **já `bloqueada`** `venue_fiscal_incompleto` (sem job).
- Hook: `CloseAttendanceAction::execute` chama `app(AgendarEmissaoAutomaticaNfceAction::class)->execute($atendimentoFechado)` **somente** quando `$requirePayment === true` e após o `update` de fechamento.
- `App\Actions\NotaFlows\AtualizarGatilhosNfceAction::execute(VenueFiscalSettings $settings, GatilhoEmissao $salao, GatilhoEmissao $delivery): VenueFiscalSettings` — `forceFill` dos 2 campos; `AuditLogger` `notaflows.nfce.gatilhos_atualizados`. Rota `PUT /settings/fiscal/gatilhos` + `App\Http\Requests\Settings\AtualizarGatilhosNfceRequest` (`in:manual,automatico`, ambos obrigatórios).
- `App\Console\Commands\RetomarEmissoesNotaFlows` (`notaflows:retomar-emissoes`): para cada vínculo operável (`saas`), dentro de `ExecutarNoContextoDoVenue`, notas `aguardando` com `updated_at` < 5 min e `enviando` com `updated_at` < 10 min → `EmitirNfceJob::dispatch` (mesma chave). Agendada em `routes/console.php`: `Schedule::command('notaflows:retomar-emissoes')->everyFiveMinutes()->onOneServer()->withoutOverlapping()`. Falha em um venue → `report()` e segue; saída final `N notas reenfileiradas` e código 0.

**Comportamento por modo:**
- HTTP: o hook roda dentro da transação de `RegisterPaymentAction`; a nota e o `dispatch` são `afterCommit`: rollback ⇒ sem nota nem job.
- Job em worker / `sync`: ver T5.5.
- CLI: varredura por venue em contexto próprio, restaurado ao fim.
- Erro no meio: exceção do hook é capturada; o fechamento da comanda **sempre** conclui.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| gatilho `manual` | nada criado | N/A | N/A | `AgendarEmissaoAutomaticaNfceActionTest::test_gatilho_manual_nao_cria_nota` |
| gatilho `automatico` em outro canal | só o canal certo dispara | N/A | N/A | `…::test_gatilho_por_canal_salao_e_delivery` |
| venue sem emitente/certificado/CSC | nota `bloqueada` visível, sem job | N/A | `venue_fiscal_incompleto` | `…::test_venue_nao_pronto_cria_nota_bloqueada` |
| módulo `fiscal_note` inativo | nada criado | N/A | N/A | `…::test_modulo_inativo_nao_cria_nota` |
| exceção dentro do agendamento | fechamento conclui | N/A | N/A | `FechamentoDisparaEmissaoTest::test_falha_do_hook_nao_impede_o_fechamento` |
| segunda solicitação com nota viva | `EmissaoNfceNaoPermitidaException` | 409 (T5.7) | `nota_em_andamento` | `SolicitarEmissaoNfceActionTest::test_segunda_solicitacao_com_nota_viva_nao_cria_outra` |
| comanda aberta | recusa | 409 | `comanda_nao_fechada` | `SolicitarEmissaoNfceActionTest::test_comanda_aberta_recusa` |

**Segurança e privilégio:** gatilhos só por `owner`/`general_manager` (grupo `settings.fiscal.` existente); `AtualizarGatilhosNfceAction` é o único escritor; o hook não depende de usuário (roda no fechamento por qualquer papel — por isso nunca lança e nunca expõe erro fiscal ao atendente).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FechamentoDisparaEmissaoTest::test_pagamento_integral_em_salao_automatico_emite_nfce` | `POST payment.store` quita a comanda → nota `pendente`, 1 requisição `POST /v1/nfce` | HTTP real + fila `sync` | `RefreshAllDatabases`, Fake, venue pronto, gatilho salão `automatico` | falha se o hook for removido |
| `FechamentoDisparaEmissaoTest::test_delivery_entregue_dispara_com_gatilho_delivery` | `AdvanceDeliveryOrderStatusAction` → nota `presenca=entrega` | HTTP real | idem | falha se usar o gatilho do salão |
| `FechamentoDisparaEmissaoTest::test_pagamento_parcial_nao_dispara` | comanda aberta → 0 notas | HTTP | idem | falha se disparar antes de liquidar |
| `FechamentoDisparaEmissaoTest::test_rollback_do_pagamento_nao_deixa_nota_nem_job` | falha após o hook → 0 notas, 0 jobs (`Queue::fake`/tabela `jobs`) | HTTP com exceção forçada | idem | falha sem `afterCommit` |
| `FechamentoDisparaEmissaoTest::test_falha_do_hook_nao_impede_o_fechamento` | `AgendarEmissao…` lançando → comanda `Closed` e pagamento 200/302 | binding falso | idem | falha se o hook propagar |
| `FechamentoDisparaEmissaoTest::test_job_so_roda_apos_commit` | job só na tabela `jobs` após o commit (`QUEUE_CONNECTION=database` no teste) | HTTP | idem | falha sem `afterCommit` |
| `AgendarEmissaoAutomaticaNfceActionTest::*` (5 da tabela) | regras de gatilho/canal/módulo/pronto | action | idem | falha se ignorar o gatilho |
| `SolicitarEmissaoNfceActionTest::test_segunda_solicitacao_com_nota_viva_nao_cria_outra` | D4b | action 2× | idem | falha sem lock/regra |
| `SolicitarEmissaoNfceActionTest::test_chave_segue_a_d3` | `{venue}:{attendance}:{tentativa}` | action | idem | falha se mudar o formato |
| `GatilhosNfceTest::test_put_gatilhos_grava_e_audita` / `test_somente_owner_e_gerente` / `test_update_fiscal_da_fase_3_preserva_gatilhos` | rota, papel e interação com a fase-3 | HTTP real (papéis `attendant` e `section_manager` → 403) | idem | falha se a fase-3 zerar os gatilhos |
| `RetomarEmissoesNotaFlowsCommandTest::test_reenfileira_aguardando_e_enviando_antigos_com_a_mesma_chave` | notas de 2 venues; só as antigas e do estado certo; chave preservada | `artisan('notaflows:retomar-emissoes')` | idem | falha se criar nota nova ou ignorar um venue |
| `RetomarEmissoesNotaFlowsCommandTest::test_falha_em_um_venue_nao_interrompe_os_demais` | `report()` e continua | idem | idem | falha se abortar |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest'` → todos verdes (≥ 17 testes).
- `vendor/bin/sail artisan schedule:list | grep retomar-emissoes` → 1 linha `*/5 * * * *`.
- `vendor/bin/sail artisan route:list --name=settings.fiscal.gatilhos` → 1 rota `PUT`.

**Não fazer:**
- Não despachar o job sem `afterCommit` — o fechamento acontece dentro de transação e o worker leria estado inexistente.
- Não deixar exceção do agendamento escapar — bloquearia a cobrança por problema fiscal.
- Não criar nota quando o gatilho é `manual` — o operador decide.
- Não aceitar `automatico` como default da coluna — D8.
- Não reconstruir a nota (nova chave) na varredura — reenvio usa a mesma chave.

**Armadilhas:** P2/P3 (hook dentro de transação alheia), P1 (contexto no job `sync`), P11 (regra "nunca lança" tem teste).

### T5.7 — Ações `emitir`, `reenviar`, `reemitir` e rotas

**Objetivo:** o operador consegue emitir manualmente, reenviar sem mudar nada (seguro) e reemitir com dados corrigidos, sem jamais duplicar nota.

**Depende de:** T5.5, T5.6, D4, D9.

**Contrato:**
- `ReenviarEmissaoNfceAction::execute(FiscalNote $nota, string $usuarioId): FiscalNote` — sob `lockForUpdate`: permitido em `falhou`, `bloqueada_provedor` e `bloqueada` com `motivo_codigo` ∈ {`venue_fiscal_incompleto`, `vinculo_indisponivel`}; volta a `aguardando` e despacha o job (mesma `tentativa`/chave; `payload` preservado se existir). Outros estados → `EmissaoNfceNaoPermitidaException('estado_nao_permite_reenvio')`. Auditoria `notaflows.nfce.reenviada`.
- `ReemitirNfceAction::execute(FiscalNote $nota, string $usuarioId): FiscalNote` — sob `lockForUpdate` na comanda: permitido em `bloqueada` (motivos de dado: qualquer um **fora** de `venue_fiscal_incompleto`/`vinculo_indisponivel`) e `recusada`; **recusado** se qualquer nota da comanda tem `referencia` (`nota_ja_existe_no_provedor`, D4c) ou se há nota viva (`nota_em_andamento`); cria nota `tentativa+1` `aguardando` (chave nova) e despacha. A nota anterior permanece como histórico. Auditoria `notaflows.nfce.reemitida`.
- `App\Http\Controllers\FiscalNote\NotasController` (`emitir`, `reenviar`, `reemitir`): converte `EmissaoNfceNaoPermitidaException` em `409` JSON/flash `{codigo, message}` (mensagem de `NotaFlowsMensagensEmissao`); sucesso → redirect 303 ao painel.
- Rotas da seção 4 (`POST`).

**Comportamento por modo:**
- HTTP: transação na conexão operacional + `lockForUpdate`; dispatch `afterCommit`.
- Job/CLI: N/A (só HTTP).
- Erro no meio: rollback da transação ⇒ nenhuma nota nova nem job.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| reenviar nota `pendente` | recusa | 409 | `estado_nao_permite_reenvio` | `ReenviarEmissaoNfceActionTest::test_pendente_nao_pode_ser_reenviada` |
| reemitir com nota que tem `referencia` | recusa | 409 | `nota_ja_existe_no_provedor` | `ReemitirNfceActionTest::test_recusa_quando_ha_nota_com_referencia` |
| reemitir com nota viva | recusa | 409 | `nota_em_andamento` | `ReemitirNfceActionTest::test_recusa_com_nota_viva` |
| emitir comanda de outro venue | 404 | 404 | N/A | `NotasControllerTest::test_comanda_de_outro_venue_retorna_404` |
| papel `attendant`/`section_manager` | 403 | 403 | N/A | `NotasControllerTest::test_papeis_sem_permissao_recebem_403` |
| módulo `fiscal_note` inativo | redirect/403 do middleware | 403 | N/A | `NotasControllerTest::test_modulo_inativo_bloqueia` |
| duplo clique em "Emitir" | 1 nota, 1 job; 2ª → 409 | 409 | `nota_em_andamento` | `NotasControllerTest::test_duplo_clique_nao_duplica` |

**Segurança e privilégio:** allow-list nominal: `owner`, `general_manager` (middleware `role:`); `attendant`, `section_manager` e usuários de outro venue ficam de fora (nota/comanda resolvidas pelo `TenantScope`). `reenviar`/`reemitir` revalidam o estado sob lock (a fase-6 pode mudar o estado em paralelo). Mensagens não carregam dados do cliente final.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotasControllerTest::test_emitir_cria_nota_e_emite` | `POST fiscal-note.emitir` → nota `pendente` (fila `sync`) | HTTP real como `owner` | `RefreshAllDatabases`, Fake | falha se a rota não despachar |
| `NotasControllerTest::test_reenviar_apos_5xx_usa_a_mesma_chave` | 2 requisições, mesma chave e corpo | HTTP + Fake programado | idem | falha se gerar chave nova |
| `NotasControllerTest::test_reemitir_apos_422_cria_tentativa_2_com_nova_chave` | `tentativa=2`, chave `…:2`, snapshot substituído | HTTP | idem | falha se reutilizar a chave 1 |
| `NotasControllerTest::test_403_inadimplencia_aparece_no_painel_e_reenvio_funciona_depois` | `bloqueada_provedor` visível; após liberar (Fake 202) o reenvio → `pendente`; 0 notas novas | HTTP | idem | falha se criar nova nota |
| `NotasControllerTest::test_*` da tabela de erros (5 casos) | códigos HTTP | HTTP | idem | falha se status errado |
| `ReenviarEmissaoNfceActionTest::*` / `ReemitirNfceActionTest::*` | regras de estado | action | idem | falha se permitir estado errado |
| `ReemitirNfceActionTest::test_reemissao_nunca_gera_duas_notas_com_referencia` | cenário: nota 1 aceita (`referencia`) → `reemitir` recusada → 1 só nota com `referencia` | action | idem | falha sem a regra D4c |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest'` → todos verdes (≥ 14 testes).
- `vendor/bin/sail artisan route:list --name=fiscal-note` → 4 rotas (`index`, `emitir`, `reenviar`, `reemitir`).

**Não fazer:**
- Não unificar `reenviar` e `reemitir` — um muda o corpo (chave nova), o outro não; unir quebra a idempotência.
- Não permitir `reemitir` por "a nota parece rejeitada" sem `referencia` consultada — rejeição SEFAZ é da fase-6.
- Não confiar no estado lido antes do lock.
- Não expor a ação a `attendant`.

**Armadilhas:** P4 (autorização por papel só documentada — aqui com teste), P5, P6 (corrida duplo clique).

### T5.8 — Painel de notas (`FiscalNote/Index.vue`) e selo no pagamento

**Objetivo:** o operador vê todas as notas com estado/motivo, emite comandas sem nota e reenvia/reemite; o atendente vê o estado da nota na comanda fechada.

**Depende de:** T5.7, D9, D14.

**Contrato:**
- `FiscalNote\DashboardController::index(Request): Response` (substitui o scaffold): props `notas` (paginação 25, via `App\Http\Resources\FiscalNoteResource`: `id`, `attendance_id`, `codigo_comanda` (code ou número do pedido), `canal`, `tentativa`, `estado`, `motivo_codigo`, `mensagem` (de `NotaFlowsMensagensEmissao`), `motivo_detalhe` (pendências/erros sanitizados), `valor_total`, `referencia`, `ambiente`, `created_at`, `acoes: {reenviar: bool, reemitir: bool}`), `semNota` (comandas fechadas ≤ 30 dias com `Payment` liquidado e sem nota, 25 mais recentes: `id`, `codigo_comanda`, `canal`, `grand_total`, `closed_at`), `contagens` por estado, `filtro`. `JsonResource::withoutWrapping()` já global.
- Página `FiscalNote/Index.vue`: abas "Notes" e "Without a note"; selo de estado (cores por estado); para `bloqueada`/`recusada`/`bloqueada_provedor`/`falhou` mostra a mensagem traduzida e, se houver, a lista de pendências do catálogo com link para `settings.fiscal.catalogo.index`; botões "Issue NFC-e", "Resend", "Re-issue" conforme `acoes`; atualização automática enquanto houver nota viva (`usePoll(5000, {only: ['notas','contagens','semNota']})`) com parada quando não houver; `<EmptyState>` para listas vazias.
- Tela de pagamento (`Payment/Show.vue`): prop `fiscalNote` (nullable: `estado`, `mensagem`) adicionada em `PaymentController::show` **somente leitura**, selo visível para comanda `Closed`; sem botões de ação.
- Traduções `resources/translations/{en,es,pt}/FiscalNotes.json` com **todas** as frases de `NotaFlowsMensagensEmissao`, rótulos e estados (chave = frase em inglês).

**Comportamento por modo:** N/A: sem estado compartilhado (leitura e formulário).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `?estado=xyz` | ignora o filtro (lista completa) | 200 | N/A | `FiscalNoteDashboardTest::test_filtro_invalido_e_ignorado` |
| usuário `attendant` abre `/fiscal-note` | recusa | 403 | N/A | `FiscalNoteDashboardTest::test_atendente_nao_acessa_o_painel` |
| notas de outro venue | não listadas | 200 | N/A | `FiscalNoteDashboardTest::test_painel_lista_so_notas_do_venue` |
| `motivo_codigo` sem tradução | mensagem genérica traduzida | 200 | N/A | `FiscalNotesTraducoesTest::test_todos_os_codigos_tem_traducao_em_en_es_pt` |

**Segurança e privilégio:** painel só `owner`/`general_manager`; o resource nunca expõe `payload`, `chave_idempotencia` nem `solicitada_por`; selo do pagamento expõe apenas `estado` e `mensagem`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalNoteDashboardTest::test_painel_lista_notas_com_estado_e_motivo` | props `notas`, `contagens`, `acoes` por estado (assertInertia) | HTTP real | `RefreshAllDatabases` | falha se `acoes` ignorar o estado |
| `FiscalNoteDashboardTest::test_painel_lista_so_notas_do_venue` | ruído de 2 venues + caso positivo (não vazio) | idem | idem | falha sem `TenantScope` |
| `FiscalNoteDashboardTest::test_sem_nota_lista_comandas_fechadas_pagas_sem_nota` | positiva e negativa (com nota, aberta, > 30 dias) | idem | idem | falha se listar comanda com nota viva |
| `FiscalNoteDashboardTest::test_resource_nao_expoe_payload_chave_nem_usuario` | chaves proibidas ausentes | JSON da resposta | idem | falha se vazar |
| `FiscalNoteDashboardTest::test_atendente_nao_acessa_o_painel` / `test_filtro_invalido_e_ignorado` | 403 / 200 | idem | idem | falha se faltar o `role:` |
| `PaymentFiscalSeloTest::test_pagamento_show_expoe_estado_da_nota_somente_leitura` | prop `fiscalNote` com 2 campos | HTTP como `attendant` | idem | falha se expuser `referencia`/`payload` |
| `FiscalNotesTraducoesTest::test_todos_os_codigos_tem_traducao_em_en_es_pt` | cada frase de `NotaFlowsMensagensEmissao` existe nos 3 JSON | lê arquivos | PHPUnit | falha se faltar chave |
| `npm run build` | compila o Vue novo | `vendor/bin/sail npm run build` | CI local | falha com erro de sintaxe |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest'` → todos verdes (≥ 8 testes).
- `vendor/bin/sail npm run build` → sai com código 0 e inclui `FiscalNote/Index`.
- `vendor/bin/sail npm run lint` (se existir no projeto; senão `npx eslint resources/js/Pages/FiscalNote/Index.vue`) → sem erros.

**Não fazer:**
- Não expor `payload`/chave/usuário no resource — o painel é para operador, não para auditoria técnica.
- Não colocar botões de emissão na tela de pagamento do atendente — D9.
- Não traduzir no backend — frases em inglês, tradução no Vue (`AGENTS.md`).
- Não fazer polling infinito — só enquanto houver nota viva.

**Armadilhas:** P4 (papel só documentado → teste), P5, P23 (formato/estados com teste).

### T5.9 — Smoke real em homologação e documentação (gate G2)

**Objetivo:** provar com o provedor real que uma NFC-e de teste fica `pendente`, que o replay não duplica, e fechar as premissas (`tPag 05`/`99`, origem ≠ 0 no CRT 3, 403 de bloqueio) — ou registrar o desvio.

**Depende de:** T5.5.

**Contrato:**
- `App\Console\Commands\NotaFlowsSmokeEmissaoCommand` (`notaflows:smoke-emissao {venue} {--confirmo-homologacao}`): em venue com emitente/certificado ativos **em homologação**, cria uma comanda fictícia mínima (itens do catálogo do venue, pagamento `cash` exato) **ou** usa `--attendance=<uuid>`, emite pelo job real (`dispatchSync`), repete o envio com a mesma chave (replay), imprime `estado`, `referencia`, `ambiente`, `replay=true` e **nunca** imprime token/segredo/payload. Recusa rodar se `ambiente` ≠ `homologacao`, sem `--confirmo-homologacao`, ou em `production` sem `--force-ambiente-seguro` (inexistente: recusa sempre em `production`). Opção `--tpag-table-credit=99` para testar a alternativa da D5.
- Documentação: `docs/plans/notaflows/notaflows-roadmap.md` §6 RD12 atualizada **na revisão** (estado `fechada: table_credit=05`, com o resultado do smoke); `contracts/README.md` não muda.

**Comportamento por modo:**
- CLI: define/restaura contexto do venue via `ExecutarNoContextoDoVenue`; nada compartilhado além disso. HTTP/worker: N/A.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem `--confirmo-homologacao` | recusa, nenhuma requisição | N/A (exit 1) | N/A | `NotaFlowsSmokeEmissaoCommandTest::test_recusa_sem_confirmacao` |
| emitente em produção | recusa | N/A (exit 1) | N/A | `…::test_recusa_ambiente_de_producao` |
| venue sem emitente | recusa com instrução | N/A (exit 1) | N/A | `…::test_recusa_venue_sem_emitente` |

**Segurança e privilégio:** comando só de console; saída sem segredo, token ou corpo (teste varre a saída); não cria usuário, certificado nem credencial.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSmokeEmissaoCommandTest::test_emite_e_confirma_replay_com_fake` | `pendente`, 2 chamadas, mesma chave, `replay=true` | `artisan(...)` + Fake | `RefreshAllDatabases` | falha se gerar chave nova no replay |
| `NotaFlowsSmokeEmissaoCommandTest::test_saida_nao_contem_segredo_nem_payload` | varredura da saída | idem | idem | falha se imprimir token/`ncm` |
| `NotaFlowsSmokeEmissaoCommandTest::test_recusa_sem_confirmacao` / `test_recusa_ambiente_de_producao` / `test_recusa_venue_sem_emitente` | fail-closed | idem | idem | falha se emitir |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeEmissaoCommandTest` → 5 testes verdes.
- **Smoke real (executado na revisão/G2, não no CI):** `vendor/bin/sail artisan notaflows:smoke-emissao <venue> --confirmo-homologacao` → imprime `estado=pendente`, `referencia=<uuid>`, `replay=true`; executar também com `--tpag-table-credit=99` se o provedor recusar `05`; resultado registrado na seção 11 (coluna Evidência) e RD12 atualizada. Sem acesso à homologação (certificado pendente da conversão Cardinal — RD19), o critério fica **marcado como pendência externa** (seção 10), não como cumprido.

**Não fazer:**
- Não rodar contra produção nem tornar a opção de produção configurável.
- Não persistir/imprimir o corpo da requisição no smoke.
- Não "passar" o smoke com resposta do Fake — o critério real é o provedor.

**Armadilhas:** P9 (verificação "manual" sem rastro — aqui comando e saída registrados), P22 (aceite dependente de ambiente externo declarado como pendência).

## 7. Ordem de execução e dependências

```
T5.1 ──▶ T5.2 ──▶ T5.3 ──┐
  │                       ├──▶ T5.5 ──▶ T5.6 ──▶ T5.7 ──▶ T5.8
  └─────────▶ T5.4 ──────┘            │
                                      └──▶ T5.9 (smoke; após T5.5)
```
- Paralelo: T5.2 e T5.4 podem andar juntos após T5.1; T5.3 depende de T5.2; T5.9 depende só de T5.5.
- Gate: a implementação só abre T5.5 com T5.3 verde (o job consome o mapper).
- Gate G2 (roadmap): primeira NFC-e `pendente` real em homologação (T5.9) — pendência externa se o certificado não estiver disponível.

## 8. Critérios de saída

- [x] Mapa `tPag` fechado e testado para todos os `PaymentMethod` — verificação: `vendor/bin/sail artisan test --compact --filter='TPagMapeamentoTest|RateioFiscalTest'` → 11 testes verdes.
- [x] Payload da comanda cumpre o schema `EmissaoRequest` pinado e fecha o total sem centavo perdido — verificação: `vendor/bin/sail artisan test --compact --filter=MontarEmissaoNfceActionTest` → 17 testes verdes.
- [x] `POST /v1/nfce` exige `Idempotency-Key` e replay não duplica — verificação: `vendor/bin/sail artisan test --compact --filter='NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest'` → verdes.
- [x] Job idempotente: retry reenvia o mesmo corpo/chave; claim atômico; 403 vira estado visível sem bypass; contexto do venue restaurado em fila `sync` — verificação: `vendor/bin/sail artisan test --compact --filter='EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest'` → ≥ 25 verdes.
- [x] Gatilho por canal, hook sem quebrar o fechamento, `afterCommit`, varredura — verificação: `vendor/bin/sail artisan test --compact --filter='FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest'` → ≥ 17 verdes; `vendor/bin/sail artisan schedule:list | grep retomar-emissoes` → 1 linha.
- [x] Ações emitir/reenviar/reemitir sem duplicar nota — verificação: `vendor/bin/sail artisan test --compact --filter='NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest'` → ≥ 14 verdes.
- [x] Painel e selo no pagamento, traduções en/es/pt — verificação: `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest'` → ≥ 8 verdes; `vendor/bin/sail npm run build` → código 0.
- [x] Migrations reversíveis e models protegidos — verificação: `vendor/bin/sail artisan test --compact --filter='FiscalNoteMigrationTest|FiscalNoteModelTest'` → 7 verdes.
- [x] Controle negativo das proteções críticas (claim atômico, `afterCommit`, restauração de contexto, regra de nota viva/`referencia`, `$fillable`) — verificação: cada teste da coluna "Controle negativo" falha no experimento de remoção da proteção (protocolo de revisão, item 3); lista em `FiscalNote*Test`/`EmitirNfce*Test`.
- [x] Smoke de comando fail-closed — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeEmissaoCommandTest` → 5 verdes.
- [x] Smoke real em homologação (`pendente` + replay; `tPag 05` aceito; RD12 fechada no roadmap) — verificação executada (G2, 2026-12-29, driver real): `vendor/bin/sail artisan notaflows:smoke-emissao 01a29da1-30c8-7232-9e41-cd425a93927f --confirmo-homologacao` → exit 0, `estado=pendente`, `referencia=01a2c231-17b4-732c-9a7f-3d611f2c04e5`, `ambiente=homologacao`, `replay=true`; saída sem segredos.
- [x] Regressão das fases 1–4 e 9 — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlows` e `vendor/bin/sail artisan test --compact --filter='CatalogoFiscal|OrderItemSnapshotFiscal|MontarSnapshotFiscal|TributacaoItemMontador'` → sem falhas.
- [x] Suíte completa e estilo — verificação: `vendor/bin/sail artisan test --compact` → verde e `vendor/bin/sail bin pint --dirty --format agent` → sem alterações pendentes.
- [x] Documentação atualizada — verificação: roadmap §6 RD12 marcada `fechada` e §11 fase-5 com status da revisão; `grep -n "RD12" docs/plans/notaflows/notaflows-roadmap.md` mostra o novo estado.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Provedor recusa `tPag 05` (ou `99`) | escape por `config('notaflows.tpag_table_credit')` sem deploy de código; smoke G2 | `TPagMapeamentoTest::test_table_credit_pode_ser_trocado_por_config`; T5.9 |
| Pagamento de mesa consolidado / excedente retido como crédito de mesa não fecha a nota | bloqueio explícito e visível (D-2), nunca emitir com total errado | `MontarEmissaoNfceActionTest::test_pagamento_de_mesa_consolidado_bloqueia`, `test_pagamento_que_nao_fecha_o_total_bloqueia` |
| Duas notas para a mesma comanda (duplo clique, 2 workers, hook + manual) | `unique`, lock da comanda, claim atômico, regra D4 | `SolicitarEmissaoNfceActionTest`, `NotasControllerTest::test_duplo_clique_nao_duplica`, `EmitirNfceActionTest::test_dois_workers_enviam_uma_vez` |
| Worker morre após o envio e antes de gravar `pendente` | varredura reenvia com a mesma chave; replay protege | `RetomarEmissoesNotaFlowsCommandTest`, `EmitirNfceActionTest::test_replay_do_provedor_nao_duplica` |
| Catálogo editado entre tentativas muda o corpo e gera `409 chave_idempotencia_reutilizada` | payload persistido + hash | `test_edicao_do_catalogo_nao_altera_o_corpo_do_reenvio` |
| Contexto do venue vazando para a requisição em fila `sync` | `ExecutarNoContextoDoVenue` restaura | `ExecutarNoContextoDoVenueTest::*` |
| Falha fiscal bloqueando o caixa | hook nunca lança; `afterCommit` | `FechamentoDisparaEmissaoTest::test_falha_do_hook_nao_impede_o_fechamento` |
| Bloqueio 403 (inadimplência/teto/suspensão) silencioso | estado `bloqueada_provedor` com código e mensagem; painel | `EmitirNfceActionTest::test_403_*`, `FiscalNoteDashboardTest` |
| Vazamento de dado do cliente/segredo em payload ou log | varredura em teste | `test_payload_nao_contem_dados_do_cliente_final`, `test_logs_nao_contem_payload_nem_segredo` |
| `origem ≠ 0` no CRT 3 / `informada.icms.origem` aceita só no smoke (D-4 da fase-4) | smoke G2 com item de origem ≠ 0 | T5.9 |
| Homologação indisponível (certificado pendente — RD19) | critério real marcado pendência externa, não cumprido | seção 10 |

Armadilhas de `armadilhas.md` aplicáveis: P1/P2 (estado × `sync`), P3 (callback × transação alheia), P4/P11 (regra só documentada → teste), P5/P24 (caminho real), P6 (corrida), P10 (nomes do contrato), P12 (entrada ausente), P16/P17 (migrations), P23 (formato com teste).

## 10. Dívidas e pendências

| Item | Fase/dono | Observação |
|---|---|---|
| D-1: CPF/CNPJ do consumidor na nota (destinatário opcional) | fase futura (produto) | exige captura no checkout; `destinatario` só com `indicador_ie=9`, sem endereço |
| D-2: pagamento consolidado de mesa (1 `Payment` para N comandas) e excedente retido como crédito de mesa | fase futura (produto + fiscal) | hoje bloqueado com `pagamento_consolidado`/`pagamento_excede_total` e visível no painel |
| D-3: reemissão após rejeição SEFAZ (nota com `referencia`) e estados `autorizada`/`rejeitada`/… | fase-6 | `reemitir` recusa hoje (D4c) |
| D-4: contingência offline NFC-e | futura (produção) | contrato 1.8.0 documentado |
| D-5: `numero_item`/`informacoes_complementares` (ex.: código da comanda) na nota | fase futura | contrato permite; não é necessário no MLP |
| Regras só documentadas | — | nenhuma: papéis, `$fillable`, `afterCommit`, claim atômico e "nunca lança" têm teste |
| Pendência externa: smoke real (G2) depende de emitente+certificado ativos em homologação (conversão Cardinal — RD19) | NotaFlows / admin do venue | critério "smoke real" fica aberto até lá |
| `tPag 05`/`99` aceitos pelo provedor | smoke G2 | escape por config |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| RD11: `FiscalNote` na conexão operacional | T5.1 | migration `create_fiscal_notes_table`, `FiscalNote` | `FiscalNoteMigrationTest::test_up_cria_tabela_e_colunas_de_gatilho_com_defaults` | `FiscalNoteMigrationTest|FiscalNoteModelTest` → 7 passed (52 assertions) |
| Migration idempotente e reversível | T5.1 | 2 migrations | `FiscalNoteMigrationTest::test_up_e_idempotente`, `::test_down_reverte_sem_tocar_nas_demais_colunas` | `FiscalNoteMigrationTest|FiscalNoteModelTest` → 7 passed (52 assertions) |
| Mass assignment bloqueado / isolamento por venue | T5.1 | `FiscalNote::$fillable`, `BelongsToVenue` | `FiscalNoteModelTest::test_mass_assignment_ignorado`, `::test_scope_de_venue_filtra_notas_de_outro_venue` | `FiscalNoteMigrationTest|FiscalNoteModelTest` → 7 passed (52 assertions) |
| Unicidade `(attendance, tentativa)` | T5.1 | `unique` | `FiscalNoteModelTest::test_unique_attendance_tentativa` | `FiscalNoteMigrationTest|FiscalNoteModelTest` → 7 passed (52 assertions) |
| RD12: mapa `tPag` fechado, `table_credit=05` | T5.2 | `TPagMapeamento` | `TPagMapeamentoTest::test_mapa_fechado_rd12` | `TPagMapeamentoTest|RateioFiscalTest` → 11 passed (41 assertions) |
| Escape por config e validação | T5.2 | `config/notaflows.php` | `TPagMapeamentoTest::test_table_credit_pode_ser_trocado_por_config`, `::test_config_invalida_para_table_credit_lanca` | `TPagMapeamentoTest|RateioFiscalTest` → 11 passed (41 assertions) |
| Rateio e fechamento do total em centavos | T5.2 | `RateioFiscal` | `RateioFiscalTest::test_ratear_fecha_a_soma_com_acrescimo`, `::test_linha_de_emissao_exata` | `TPagMapeamentoTest|RateioFiscalTest` → 11 passed (41 assertions) |
| Mapper pedido→`EmissaoRequest` (itens, pagamentos, troco, presença) | T5.3 | `MontarEmissaoNfceAction` | `MontarEmissaoNfceActionTest::test_salao_cash_com_troco_monta_payload_completo`, `::test_delivery_usa_presenca_entrega_e_pickup_presencial` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Adicionais somados (fase-4 D8) | T5.3 | idem | `MontarEmissaoNfceActionTest::test_adicionais_somam_no_valor_unitario` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Payload cumpre o schema pinado | T5.3 | idem | `MontarEmissaoNfceActionTest::test_payload_valida_contra_o_schema_emissao_request_pinado` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Troco > 0 exige dinheiro (validar no mapper) | T5.3 | idem | `MontarEmissaoNfceActionTest::test_troco_sem_dinheiro_bloqueia` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Fail-closed local (catálogo, consolidado, totais, valor zero) | T5.3 | `EmissaoNfceBloqueadaException` | `MontarEmissaoNfceActionTest::test_catalogo_incompleto_bloqueia_a_nota_inteira`, `::test_pagamento_de_mesa_consolidado_bloqueia`, `::test_pagamento_que_nao_fecha_o_total_bloqueia`, `::test_item_com_valor_zero_bloqueia` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Sem dado do cliente final no payload | T5.3 | idem | `MontarEmissaoNfceActionTest::test_payload_nao_contem_dados_do_cliente_final` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| Mapper não persiste | T5.3 | idem | `MontarEmissaoNfceActionTest::test_execute_nao_persiste_nada` | `MontarEmissaoNfceActionTest` → 17 passed (136 assertions) |
| `Idempotency-Key` obrigatória em `/v1/nfce` | T5.4 | `NotaFlowsRotas`, `NotaFlowsEmissaoApi` | `NotaFlowsEmissaoApiTest::test_sem_chave_recusa_localmente` | `NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest|NotaFlowsClientTest` → 51 passed (523 assertions) |
| Replay idempotente | T5.4 | `NotaFlowsEmissaoApi` | `NotaFlowsEmissaoApiTest::test_replay_devolve_a_mesma_referencia`, `::test_mesma_chave_com_corpo_diferente_lanca_conflito` | `NotaFlowsEmissaoApiTest|NotaFlowsContratoPinadoTest|NotaFlowsClientTest` → 51 passed (523 assertions) |
| RD13: chave `{venue}:{pedido}:{tentativa}` | T5.5/T5.6 | `SolicitarEmissaoNfceAction` | `EmitirNfceActionTest::test_emissao_feliz_marca_pendente_com_referencia`, `SolicitarEmissaoNfceActionTest::test_chave_segue_a_d3` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| Retry com mesmo corpo/chave; sem nota duplicada | T5.5 | `EmitirNfceAction`/`EmitirNfceJob` | `EmitirNfceActionTest::test_retry_reenvia_o_mesmo_corpo_e_a_mesma_chave`, `::test_dois_workers_enviam_uma_vez` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| Snapshot gravado uma vez (fase-4) | T5.5 | idem | `EmitirNfceActionTest::test_snapshot_gravado_uma_vez` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| RD14: 403 viram estado visível, sem bypass | T5.5/T5.8 | estado `bloqueada_provedor` | `EmitirNfceActionTest::test_403_inadimplencia_vira_estado_visivel`, `::test_403_codigos_do_provedor_sao_preservados`, `::test_403_nao_dispara_nova_chave_nem_outra_rota` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| 422/409 definitivos viram `recusada` | T5.5 | idem | `EmitirNfceActionTest::test_422_vira_recusada_com_erros_sanitizados`, `::test_409_reutilizada_nao_e_repetida` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| Transitórios: backoff, `Retry-After`, esgotado → `falhou` | T5.5 | `EmitirNfceJob` | `EmitirNfceActionTest::test_erro_transitorio_relanca_e_esgota_em_falhou`, `EmitirNfceJobTest::test_429_respeita_retry_after`, `::test_failed_grava_falhou_emissao_esgotada` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| Contexto do venue restaurado (sync/worker/erro) | T5.5 | `ExecutarNoContextoDoVenue` | `ExecutarNoContextoDoVenueTest::test_dispatch_sincrono_preserva_contexto_da_requisição`, `::test_job_que_falha_restaura_contexto`, `::test_sem_contexto_anterior_desvincula_ao_fim` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| Logs sem payload/segredo | T5.5 | log `notaflows.emissao.*` | `EmitirNfceActionTest::test_logs_nao_contem_payload_nem_segredo` | `EmitirNfceActionTest|EmitirNfceJobTest|ExecutarNoContextoDoVenueTest` → 31 passed (157 assertions) |
| RD4: gatilho por venue/canal | T5.6 | colunas + `AgendarEmissaoAutomaticaNfceAction` | `AgendarEmissaoAutomaticaNfceActionTest::test_gatilho_por_canal_salao_e_delivery`, `::test_gatilho_manual_nao_cria_nota` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Disparo no fechamento (salão e delivery), `afterCommit` | T5.6 | hook em `CloseAttendanceAction` | `FechamentoDisparaEmissaoTest::test_pagamento_integral_em_salao_automatico_emite_nfce`, `::test_delivery_entregue_dispara_com_gatilho_delivery`, `::test_rollback_do_pagamento_nao_deixa_nota_nem_job`, `::test_job_so_roda_apos_commit` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Hook nunca quebra o fechamento | T5.6 | `AgendarEmissaoAutomaticaNfceAction` | `FechamentoDisparaEmissaoTest::test_falha_do_hook_nao_impede_o_fechamento` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Venue não pronto vira nota `bloqueada` visível | T5.6 | idem | `AgendarEmissaoAutomaticaNfceActionTest::test_venue_nao_pronto_cria_nota_bloqueada` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Config de gatilhos por papel e preservação pela fase-3 | T5.6 | `AtualizarGatilhosNfceAction`, rota | `GatilhosNfceTest::test_put_gatilhos_grava_e_audita`, `::test_somente_owner_e_gerente`, `::test_update_fiscal_da_fase_3_preserva_gatilhos` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Varredura reenfileira sem perder emissão | T5.6 | `RetomarEmissoesNotaFlows` + schedule | `RetomarEmissoesNotaFlowsCommandTest::test_reenfileira_aguardando_e_enviando_antigos_com_a_mesma_chave`, `::test_falha_em_um_venue_nao_interrompe_os_demais` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Nota viva única por comanda | T5.6 | `SolicitarEmissaoNfceAction` | `SolicitarEmissaoNfceActionTest::test_segunda_solicitacao_com_nota_viva_nao_cria_outra` | `FechamentoDisparaEmissaoTest|AgendarEmissaoAutomaticaNfceActionTest|SolicitarEmissaoNfceActionTest|GatilhosNfceTest|RetomarEmissoesNotaFlowsCommandTest` → 21 passed (105 assertions) |
| Action manual de emissão (HTTP) | T5.7 | `NotasController::emitir` | `NotasControllerTest::test_emitir_cria_nota_e_emite`, `::test_duplo_clique_nao_duplica` | `NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest` → 17 passed (107 assertions) |
| Reenviar usa a mesma chave; reemitir usa chave nova | T5.7 | `ReenviarEmissaoNfceAction`, `ReemitirNfceAction` | `NotasControllerTest::test_reenviar_apos_5xx_usa_a_mesma_chave`, `::test_reemitir_apos_422_cria_tentativa_2_com_nova_chave` | `NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest` → 17 passed (107 assertions) |
| Nunca duas notas com `referencia` | T5.7 | `ReemitirNfceAction` | `ReemitirNfceActionTest::test_reemissao_nunca_gera_duas_notas_com_referencia`, `::test_recusa_quando_ha_nota_com_referencia` | `NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest` → 17 passed (107 assertions) |
| Papéis e isolamento das ações | T5.7 | middleware `role:` + TenantScope | `NotasControllerTest::test_papeis_sem_permissao_recebem_403`, `::test_comanda_de_outro_venue_retorna_404` | `NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest` → 17 passed (107 assertions) |
| 403 visível e recuperável no painel | T5.7/T5.8 | idem | `NotasControllerTest::test_403_inadimplencia_aparece_no_painel_e_reenvio_funciona_depois` | `NotasControllerTest|ReenviarEmissaoNfceActionTest|ReemitirNfceActionTest` → 17 passed (107 assertions) |
| Painel de notas (estado/motivo/ações) | T5.8 | `FiscalNote/Index.vue`, `FiscalNoteResource` | `FiscalNoteDashboardTest::test_painel_lista_notas_com_estado_e_motivo`, `::test_painel_lista_so_notas_do_venue`, `::test_sem_nota_lista_comandas_fechadas_pagas_sem_nota` | `FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest` → 8 passed (949 assertions) |
| Resource sem campos internos; papéis | T5.8 | `FiscalNoteResource` | `FiscalNoteDashboardTest::test_resource_nao_expoe_payload_chave_nem_usuario`, `::test_atendente_nao_acessa_o_painel` | `FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest` → 8 passed (949 assertions) |
| Selo de estado no pagamento | T5.8 | `PaymentController::show` | `PaymentFiscalSeloTest::test_pagamento_show_expoe_estado_da_nota_somente_leitura` | `FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest` → 8 passed (949 assertions) |
| Traduções en/es/pt | T5.8 | `FiscalNotes.json` ×3 | `FiscalNotesTraducoesTest::test_todos_os_codigos_tem_traducao_em_en_es_pt` | `FiscalNoteDashboardTest|PaymentFiscalSeloTest|FiscalNotesTraducoesTest` → 8 passed (949 assertions) |
| Smoke fail-closed e saída sem segredo | T5.9 | `NotaFlowsSmokeEmissaoCommand` | `NotaFlowsSmokeEmissaoCommandTest::test_recusa_sem_confirmacao`, `::test_saida_nao_contem_segredo_nem_payload`, `::test_emite_e_confirma_replay_com_fake` | `NotaFlowsSmokeEmissaoCommandTest` → 5 passed (35 assertions) |
| Smoke real `pendente` + RD12 fechada | T5.9 | comando em homologação | `notaflows:smoke-emissao` (execução real) | G2 (2026-12-29, driver real): `notaflows:smoke-emissao 01a29da1-30c8-7232-9e41-cd425a93927f --confirmo-homologacao` → exit 0, `estado=pendente`, `referencia=01a2c231-17b4-732c-9a7f-3d611f2c04e5`, `ambiente=homologacao`, `replay=true`; tPag `05` aceito pelo provedor (RD12 confirmada); saída sem segredos |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` verde e `vendor/bin/sail bin pint --dirty --format agent` sem alterações pendentes; `vendor/bin/sail npm run build` com código 0.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido, por exemplo com `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-5-emissao-nfce.md --nivel grande --testes`).
3. Experimentos de remoção (a suíte precisa falhar para cada um): (a) remover o claim atômico do `EmitirNfceAction`; (b) remover `afterCommit` do job; (c) trocar a restauração por limpeza em `ExecutarNoContextoDoVenue`; (d) reconstruir o payload em retry; (e) remover a regra "nota com `referencia` bloqueia reemissão"; (f) pôr `estado` em `$fillable`; (g) remover `/v1/nfce` de `EXIGEM_CHAVE_IDEMPOTENCIA`; (h) tratar 403 como transitório.
4. Cada célula da matriz de modos de execução (seção 5) tem teste pelo caminho real (`dispatch()` na fila `sync`, HTTP, `artisan`); conferir também uma execução com `QUEUE_CONNECTION=database` e `queue:work --once`.
5. Confirmar que nenhum teste usa `float` para dinheiro e que `payload`/token/segredo não aparecem em log, resposta ou painel.
6. Os critérios de saída são marcados somente com evidência; o status do plano muda só nesta revisão (`venus-revisa-plano`); o smoke real, se não executável, permanece pendência externa registrada na seção 10.
