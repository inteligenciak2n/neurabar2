# fase-11 — CPF/CNPJ do consumidor na NFC-e (plano detalhado)

> **Status: Implementada** (2026-12-30) · **Nível:** grande (dado pessoal/LGPD, contrato público NotaFlows, cruza delivery guest, salão, mapper e painel). Estados: `fluxo.md` §4 da skill. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 8).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md). Depende de: fase-5 ([spec](fase-5-emissao-nfce.md)), fase-6 (reemissão após `rejeitada`). Decisão herdada: **RD22** (confirmada), requisito §5 item 13; RD15 (destinatário inline). Base normativa: `docs/plans/notaflows/contracts/v1.yaml` schema `Destinatario`; `AGENTS.md` (i18n frontend, `DB::connection()->transaction`). Fecha a dívida **fase-5 D-1**.

## 1. Objetivo e fora de escopo

**Objetivo:** o consumidor pode informar CPF ou CNPJ na finalização (checkout do delivery e pagamento/fechamento da comanda no salão); quando informado, a NFC-e sai com `destinatario` (`documento`, `nome` quando seguro, `indicador_ie=9`); sem documento, nada muda. Documento inválido é barrado antes de gravar (422) e, defensivamente, antes de emitir (fail-closed). Após rejeição, o operador corrige o documento e reemite pelo fluxo existente.

**Fora de escopo:** cadastro de cliente (`Customer`) → feature futura; endereço/IE/`id_estrangeiro` no destinatário (a NFC-e não aceita) → não haverá; CPF obrigatório → não haverá; criptografia em repouso do payload/coluna → dívida D-1 (seção 10); mascaramento no painel além do campo `documento_consumidor_mascarado` → nada mais.

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Mapper não monta `destinatario` | `payload` sai com emitente, serie, itens, pagamentos, valor_total, troco, presenca | `app/Actions/NotaFlows/MontarEmissaoNfceAction.php` (`$payload = [...]`); `MontarEmissaoNfceActionTest.php:195` asserta ausência |
| Payload persistido na 1ª execução e imutável (hash) | `fiscal_notes.payload` (cast `array`) + `payload_hash`; reenvio usa o mesmo corpo; adulteração → `bloqueada/payload_adulterado` | `EmitirNfceAction.php:100-137`; `FiscalNote::casts()` |
| Payload não é exposto no painel | `FiscalNoteResource` não inclui `payload`; `FiscalNote::$hidden` não o lista (mas nenhuma rota o serializa) | `app/Http/Resources/FiscalNoteResource.php`, `grep payload app/Http/Controllers` |
| `customer_identifier` guarda nome/etiqueta | delivery: nome do cliente; salão: texto livre/etiqueta de comanda | `PlaceDeliveryOrderAction::createAttendance`; `Attendance::$fillable` |
| Emissão automática dispara dentro do fechamento | `CloseAttendanceAction` chama `AgendarEmissaoAutomaticaNfceAction` após `update(Closed)`; chamado de `RegisterPaymentAction` | `CloseAttendanceAction.php:30-55` |
| Reemissão cria nova tentativa/chave e **remonta** o payload no job | `ReemitirNfceAction` (só `Bloqueada/Recusada/Rejeitada`), nova `chave_idempotencia` | `ReemitirNfceAction.php`, `FiscalNoteEstado::podeReemitir()` |
| Entradas de captura | delivery: `StoreDeliveryOrderRequest` → `PlaceDeliveryOrderAction`; UI `resources/js/Components/Guest/Delivery/DeliveryCheckoutPanel.vue`; salão: `StorePaymentRequest` → `RegisterPaymentAction::execute/executeSelected`; UI `resources/js/Pages/Payment/Index.vue` (`useForm` ~l.1261) | leitura dos arquivos |
| `ValidTaxId` pronto (CPF/CNPJ com dígitos; aceita máscara) | `app/Rules/ValidTaxId.php` | leitura |
| Contrato `Destinatario` | `documento`, `nome`, `indicador_ie` (int); `endereco`/`inscricao_estadual`/`id_estrangeiro` proibidos na NFC-e | `contracts/v1.yaml:5720-5746` |
| Migrations operacionais idempotentes (`Schema::hasColumn`) | padrão em `database/migrations/operational/` (último: `2027_01_01_100000_add_cancelamento_to_fiscal_notes_table.php`) | leitura |
| Mensagens de erro de emissão com lista `CODIGOS` | `app/Support/NotaFlows/NotaFlowsMensagensEmissao.php` + `resources/translations/*/FiscalNotes.json` | leitura; `FiscalNotesTraducoesTest` |
| Baseline de testes | rodar antes de iniciar | `vendor/bin/sail artisan test --compact --filter=NotaFlows` (registrar contagem no progress) |

## 3. Decisões

- **D1 (RD22) — coluna `attendances.customer_document`**: `string(14)` nullable, **só dígitos** (11=CPF, 14=CNPJ). Opções: coluna em `attendances` (escolhida) × coluna em `payments` × reaproveitar `customer_identifier`. Motivo: o mapper lê a `Attendance`; a emissão é por comanda; `customer_identifier` continua nome (RD22). Consequência: o atributo entra em `Attendance::$hidden` para não vazar em props Inertia/JSON genéricos.
- **D2 — normalização única no model**: mutator `Attendance::customerDocument` remove não-dígitos e grava `null` se vazio. Requests validam com `ValidTaxId` e normalizam em `prepareForValidation`. Motivo: uma só regra de armazenamento; o mapper revalida (defesa em profundidade).
- **D3 — captura**: delivery: `customer_document` (top-level, opcional) em `StoreDeliveryOrderRequest` → gravado na criação da `Attendance`. Salão: `customer_document` opcional em `StorePaymentRequest`; `RegisterPaymentAction` grava **antes** de liquidar/fechar, na mesma transação operacional (a emissão automática dispara no fechamento e lê o documento). Em `executeSelected` aplica-se a todas as comandas alvo. Campo vazio **não apaga** valor já existente (apagar só pela correção D6).
- **D4 — `destinatario` no mapper**: documento presente e válido → `destinatario = {documento, indicador_ie: 9}` + `nome` **somente** no canal delivery, com `customer_identifier` aparado (2–60 caracteres após `trim`; fora disso, omite `nome`). No salão nunca envia `nome` (`customer_identifier` pode ser etiqueta de comanda/observação interna). Nunca `endereco`, `inscricao_estadual`, `id_estrangeiro`. Ausente → chave `destinatario` inexistente (comportamento atual). Presente porém inválido (dados corrompidos) → `EmissaoNfceBloqueadaException('documento_consumidor_invalido')`.
- **D5 — corpo congelado**: o destinatário entra no `payload` gravado na 1ª execução (`fiscal_notes.payload`, hash). Alterar `customer_document` depois **não** muda o corpo daquela tentativa (replay/idempotência estáveis, mesmo corpo por chave).
- **D6 — correção após rejeição**: nova action `AtualizarDocumentoConsumidorAction` (papéis `owner`/`general_manager`, rota no grupo `fiscal-note`) permite definir/limpar o documento **somente** quando a nota informada está `Rejeitada` e é a mais recente da comanda e nenhuma outra nota da comanda é `viva()`. A reemissão segue `ReemitirNfceAction` (nova tentativa, nova chave `{venue}:{attendance}:{tentativa}`, payload remontado com o documento atual). Em qualquer outro estado: 409 `documento_nao_editavel`.
- **D7 — LGPD**: documento completo **nunca** em log, exceção, `motivo_detalhe`, `AuditLog`, resposta de erro ou tradução. `AuditLog` guarda só `{tem_documento: bool, tipo: cpf|cnpj}`. Painel: `FiscalNoteResource` ganha `documento_consumidor_mascarado` (CPF `***.456.789-**`, CNPJ `**.***.678/0001-**`, `null` se ausente); o documento completo nunca é serializado. Aviso na UI de que sem documento a nota sai sem identificação.
- **D8 — smoke real opcional**: nota com CPF de teste em homologação (Cardinal) — gate humano, fora dos critérios obrigatórios.

## 4. Modelo de dados / contratos externos

- Migration operacional `database/migrations/operational/2027_01_02_100000_add_customer_document_to_attendances_table.php`: `string('customer_document', 14)->nullable()` após `customer_identifier`; idempotente (`hasTable`/`hasColumn`); `down()` remove a coluna se existir.
- Payload NotaFlows (adição): `destinatario: {"documento":"<11|14 dígitos>","indicador_ie":9[,"nome":"<2-60>"]}`.
- Rotas: `POST /delivery/.../pedido` (existente) ganha `customer_document`; `POST /payment/{attendance}` (existente) ganha `customer_document`; nova `PATCH /fiscal-note/notas/{fiscalNote}/documento-consumidor` (nome `fiscal-note.documento-consumidor`), corpo `{customer_document: string|null}`; 303 (Inertia) ou JSON; erros: 422 validação, 409 `documento_nao_editavel`.
- Códigos novos em `NotaFlowsMensagensEmissao::CODIGOS`: `documento_consumidor_invalido` ("The customer tax id on this order is invalid. Correct it and reissue."), `documento_nao_editavel` ("The customer tax id can only be changed on a rejected note."), com tradução em `resources/translations/*/FiscalNotes.json` (os 3 locales existentes).

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP | Worker (`EmitirNfceJob`) | Job `sync` na requisição | CLI | Teste |
|---|---|---|---|---|---|
| Persistência do documento (`Attendance.customer_document`) | requisição define na transação operacional do pagamento/pedido; rollback junto se falhar | N/A: job só lê | N/A | N/A | transação do teste |
| Corpo congelado (`fiscal_notes.payload`) | N/A | 1ª execução monta (com destinatário) e grava; retries reusam | idem | N/A | — |
| Reemissão | HTTP: action edita documento (transação, lock da comanda) e `ReemitirNfceAction` dispara job novo | job remonta com documento atual | idem | N/A | — |

Interações: (1) gravar o documento **depois** de `CloseAttendanceAction` perderia a nota automática sem destinatário — por isso a gravação precede o fechamento (teste `FechamentoComCpfDisparaEmissaoComDestinatarioTest`); (2) edição de documento × payload congelado: edição só vale para tentativa futura, por isso exige nota `Rejeitada`; (3) `AuditLogger` × documento: auditoria só com flags (D7).

## 6. Tarefas

### T11.1 — Coluna, model e validação compartilhada

**Objetivo:** `Attendance` guarda `customer_document` normalizado e oculto; requests rejeitam documento inválido.

**Depende de:** D1, D2.

**Contrato:**
- Migration da seção 4; `Attendance::$fillable[] = 'customer_document'`, `$hidden = ['customer_document']`; mutator `customerDocument(): Attribute` (set: `preg_replace('/\D/','',…)`, vazio→`null`).
- `StoreDeliveryOrderRequest` e `StorePaymentRequest`: regra `'customer_document' => ['nullable', 'string', 'max:18', new ValidTaxId]` e `prepareForValidation()` que converte string vazia/espaços em `null` (não toca no valor se não enviado).
- `AttendanceFactory`: estado `comDocumentoConsumidor(string $documento = '52998224725')`.

**Comportamento por modo:** HTTP: valida e normaliza; Worker/sync/CLI: N/A (sem estado compartilhado).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| CPF com dígito verificador errado | 422, nada gravado | 422 | erro de validação em `customer_document` | `DocumentoConsumidorRequestsTest::test_cpf_invalido_e_barrado_nos_dois_fluxos` |
| 12 dígitos (nem CPF nem CNPJ) | 422 | 422 | idem | `…::test_tamanho_invalido_e_barrado` |
| Ausente/vazio | passa, `null` | — | — | `…::test_documento_e_opcional` |
| Com máscara (`529.982.247-25`) | grava `52998224725` | — | — | `…::test_mascara_e_normalizada_para_digitos` |

**Segurança e privilégio:** guest delivery e operador de pagamento já autenticados pelas rotas existentes; nenhuma rota/permissão nova. O valor não aparece em mensagem de validação (a regra `ValidTaxId` não ecoa o valor).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `DocumentoConsumidorRequestsTest` (4 casos acima) | validação+normalização nos dois requests | `postJson` nas rotas reais | `CriaTenantParaTeste`/padrão dos testes de delivery e pagamento | falha se `ValidTaxId` for removida da regra |
| `AttendanceCustomerDocumentModelTest::test_atributo_oculto_em_serializacao` | `toArray()/toJson()` não contém `customer_document` | model | testing | falha se remover de `$hidden` |
| `AttendanceCustomerDocumentMigrationTest::test_migration_idempotente_e_reversivel` | roda 2× sem erro; `down()` remove | `Schema` | testing | falha se faltar `hasColumn` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='DocumentoConsumidorRequestsTest|AttendanceCustomerDocument'` → todos verdes (≥ 6 testes).

**Não fazer:**
- Não reusar nem sobrescrever `customer_identifier` — RD22 o mantém como nome.
- Não editar migration existente de `attendances` — criar nova.

**Armadilhas:** migrations em `operational/` rodam por tenant (P de migração idempotente); `$hidden` quebra consumidores que liam o campo — nenhum existe (campo novo).

### T11.2 — Captura no checkout do delivery e no pagamento do salão

**Objetivo:** o documento chega à `Attendance` antes do fechamento, nos dois fluxos.

**Depende de:** T11.1, D3.

**Contrato:**
- `PlaceDeliveryOrderAction::createAttendance(...)` recebe `?string $customerDocument` (de `$validated['customer_document'] ?? null`) e o grava.
- `RegisterPaymentAction::registerPayment()` e `executeSelected()`: se `$validated['customer_document']` preenchido, `Attendance::query()->whereKey(<alvos>)->update(['customer_document'=>…])` — **via model/mutator** (não `DB::table`) — dentro da transação já aberta com `DB::connection(OperationalConnection::current())`, **antes** de chamar `CloseAttendanceAction`. Vazio não altera.
- UI delivery `DeliveryCheckoutPanel.vue`: campo opcional "CPF/CNPJ na nota (opcional)" com máscara visual e texto "Sem CPF/CNPJ a nota fiscal sai sem identificação"; envia `customer_document`. UI `Payment/Index.vue`: mesmo campo no `useForm` (`customer_document`), texto via `__()`; chaves novas em `resources/translations/*/` dos componentes correspondentes.

**Comportamento por modo:** HTTP: atômico com o pagamento (falha do pagamento → documento não gravado); job sync: se `QUEUE_CONNECTION=sync`, a emissão automática roda após o fechamento já lendo o documento; erro no meio: rollback da transação operacional.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | Teste |
|---|---|---|---|
| Pagamento falha após validar documento | documento não persiste | 422 | `CapturaDocumentoConsumidorTest::test_falha_no_pagamento_nao_grava_documento` |
| Documento enviado sem pagamento válido | idem | 422 | idem |

**Segurança e privilégio:** sem novos papéis; documento nunca em `Log::`/`report()` (ver T11.5).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CapturaDocumentoConsumidorTest::test_checkout_delivery_grava_documento` | atendimento nasce com documento normalizado; `customer_identifier` continua o nome | `POST` rota de pedido delivery | padrão `PlaceDeliveryOrderTest` | falha se a action não repassar o campo |
| `…::test_pagamento_salao_grava_documento_antes_de_fechar` | após `POST payment.store` o atendimento está `Closed` e com documento | `POST` rota de pagamento | padrão testes de pagamento | falha se a gravação ocorrer após o fechamento |
| `…::test_pagamento_de_varias_comandas_aplica_a_todas` | `executeSelected` grava em todas as alvo e só nelas (comanda ruído sem documento) | `POST` com `attendance_ids` | idem | falha se atualizar comanda não selecionada |
| `…::test_campo_vazio_nao_apaga_documento_existente` | vazio preserva | `POST` | idem | falha se zerar |
| `FechamentoComCpfDisparaEmissaoComDestinatarioTest` | emissão automática (fake) sai com `destinatario` | `POST payment.store` + `Http::fake` + fila `sync` | `PreparaEmissaoNfce` | falha se o documento for gravado após `CloseAttendanceAction` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='CapturaDocumentoConsumidorTest|FechamentoComCpfDisparaEmissaoComDestinatarioTest'` → 5 testes verdes.
- `npm run build` (via `vendor/bin/sail npm run build`) → sem erro.

**Não fazer:**
- Não gravar o documento em `Payment` nem em `Customer`/`CustomerAddress` — escopo é a comanda.
- Não usar `DB::transaction()` sem conexão (AGENTS.md: conexão operacional).

**Armadilhas:** race entre fechamento e leitura do documento (interação 1, seção 5).

### T11.3 — Mapper: `destinatario` na emissão

**Objetivo:** `MontarEmissaoNfceAction` inclui o destinatário conforme D4 e o corpo gravado o contém.

**Depende de:** T11.1, D4, D5.

**Contrato:**
- `MontarEmissaoNfceAction::execute()` — após montar `$payload`, se `$attendance->customer_document !== null`: valida com `ValidTaxId` (via `Validator::make`) e adiciona `$payload['destinatario']`; inválido → `EmissaoNfceBloqueadaException('documento_consumidor_invalido')` (sem o valor no contexto). Helper privado `destinatario(Attendance, CanalFiscal): array`.
- `nome`: apenas se canal Delivery e `mb_strlen(trim($customer_identifier))` entre 2 e 60 (usa `mb_substr` de segurança); nunca outro campo.
- `NotaFlowsMensagensEmissao`: códigos `documento_consumidor_invalido` e `documento_nao_editavel` + traduções.

**Comportamento por modo:** função pura (sem estado compartilhado): `N/A`; worker/sync idênticos.

**Erros e fail-closed:**
| Entrada | Resultado | Teste |
|---|---|---|
| Documento armazenado inválido (inserido direto no banco) | nota `bloqueada` com `documento_consumidor_invalido`, nada enviado ao provedor | `MontarEmissaoNfceActionTest::test_documento_armazenado_invalido_bloqueia` e `EmitirNfceActionTest::test_documento_invalido_bloqueia_sem_http` |
| Sem documento | payload sem chave `destinatario` | `…::test_sem_documento_nao_monta_destinatario` (mantém o assert existente) |

**Segurança e privilégio:** o motivo/contexto da exceção e `motivo_detalhe` não contêm o documento; `payload` não é exposto (D7).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `MontarEmissaoNfceActionTest::test_cpf_monta_destinatario_com_indicador_ie_9` | `destinatario == {documento, indicador_ie:9}` (salão: sem `nome`), sem `endereco`/`inscricao_estadual`/`id_estrangeiro` | action | `PreparaEmissaoNfce` | falha se acrescentar `endereco` |
| `…::test_cnpj_monta_destinatario` | 14 dígitos aceitos | action | idem | falha se só aceitar CPF |
| `…::test_delivery_inclui_nome_apenas_quando_valido` | nome 2–60 enviado; 1 char, vazio ou 80 chars omitido; salão nunca envia nome mesmo com `customer_identifier` preenchido | action | idem | falha se enviar `customer_identifier` no salão |
| `EmitirNfceActionTest::test_payload_gravado_contem_destinatario_e_replay_usa_o_mesmo_corpo` | `fiscal_notes.payload.destinatario` presente; reenvio após alterar `customer_document` mantém o corpo e o `payload_hash` | `EmitirNfceJob` fila sync + `Http::fake` (asserta corpo do request) | `PreparaEmissaoNfce` | falha se o corpo for remontado no retry |
| `NotaFlowsMensagensEmissaoTest`/`FiscalNotesTraducoesTest` (existentes, estendidos) | códigos novos têm mensagem e tradução nos 3 locales | existente | testing | falha se faltar tradução |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='MontarEmissaoNfceActionTest|EmitirNfceActionTest|FiscalNotesTraducoesTest'` → verdes, incluindo os 6 novos.

**Não fazer:**
- Não enviar `nome` vindo de `customer_identifier` no salão — pode ser texto interno.
- Não montar `destinatario` com `documento` vazio nem `indicador_ie` diferente de 9.

**Armadilhas:** corpo canônico/hash: a chave nova é incluída no hash automaticamente (`ordenarChaves`); não mexer no algoritmo.

### T11.4 — Correção do documento após rejeição + reemissão

**Objetivo:** o operador corrige o documento de uma nota `rejeitada` e reemite com nova chave e novo corpo.

**Depende de:** T11.3, D6.

**Contrato:**
- `App\Actions\NotaFlows\AtualizarDocumentoConsumidorAction::execute(FiscalNote $nota, ?string $documento, string $usuarioId): void` — transação em `DB::connection(OperationalConnection::current())`, `lockForUpdate` da `Attendance` e das notas da comanda; exige `$nota->estado === Rejeitada`, ser a maior `tentativa` e nenhuma outra nota `viva()`; senão `EmissaoNfceNaoPermitidaException('documento_nao_editavel')`. Atualiza `customer_document` (via mutator) e registra `AuditLogger::record('notaflows.nfce.documento_consumidor_atualizado', $attendance, ['tem_documento'=>bool,'tipo'=>…], ['tem_documento'=>bool,'tipo'=>…])` (nunca o número).
- `NotasController::atualizarDocumento(FiscalNote, AtualizarDocumentoConsumidorRequest, AtualizarDocumentoConsumidorAction)`; request com `customer_document` `['nullable','string','max:18', new ValidTaxId]`; rota `PATCH /fiscal-note/notas/{fiscalNote}/documento-consumidor` no grupo existente (`module:fiscal_note`, `role:owner,general_manager`), `throttle:10,1`.
- `FiscalNoteResource`: `documento_consumidor_mascarado` (D7) e `acoes.editar_documento` (true só em `Rejeitada` mais recente). `resources/js/Pages/FiscalNote/Index.vue`: na linha da nota rejeitada, campo/ação "Corrigir CPF/CNPJ" que faz `PATCH` e, após sucesso, o operador usa o botão Reemitir existente.

**Comportamento por modo:** HTTP: atômico com lock; sem job. Erro no meio: rollback (documento e auditoria juntos; o `AuditLogger` nunca lança).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| Nota `autorizada`/`pendente`/outra ≠ rejeitada | recusa | 409 | `documento_nao_editavel` | `AtualizarDocumentoConsumidorActionTest::test_so_edita_nota_rejeitada` |
| Existe tentativa mais nova | recusa | 409 | `documento_nao_editavel` | `…::test_recusa_nota_que_nao_e_a_mais_recente` |
| Documento inválido | 422 | 422 | validação | `…::test_documento_invalido_e_barrado` |
| Papel diferente de `owner`/`general_manager` | 403 | 403 | — | `…::test_papel_sem_permissao_recebe_403` |

**Segurança e privilégio:** allow-list: `owner`, `general_manager` (mesmo grupo de reemitir). Excluídos: garçom/caixa. Auditoria sem o número.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `ReemissaoComDocumentoCorrigidoTest::test_corrige_documento_reemite_com_nova_chave_e_novo_corpo` | rejeitada (documento A) → PATCH (B) → `POST reemitir` → nova tentativa, nova `chave_idempotencia`, `Http::fake` recebe `destinatario.documento == B`; tentativa 1 mantém o payload com A | rotas HTTP + fila sync | `PreparaEmissaoNfce`, papel `owner` | falha se a reemissão reaproveitar o `payload` antigo |
| `…::test_limpar_documento_reemite_sem_destinatario` | `null` remove a chave | idem | idem | falha se manter o antigo |
| `AtualizarDocumentoConsumidorActionTest` (4 casos acima) | guardas | HTTP | `owner`/`waiter` | cada caso falha se a guarda for removida |
| `…::test_auditoria_nao_contem_documento` | `AuditLog.before/after` sem o número (comparar a string completa e os 11 dígitos) | HTTP | idem | falha se o documento for gravado |
| `FiscalNoteResourceTest::test_mascara_documento_e_nao_expoe_payload` | `documento_consumidor_mascarado` mascarado; resposta sem `payload` nem número completo | resource/Inertia | idem | falha se serializar o número |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='ReemissaoComDocumentoCorrigidoTest|AtualizarDocumentoConsumidorActionTest|FiscalNoteResourceTest'` → verdes (≥ 8).

**Não fazer:**
- Não permitir edição em `autorizada`/`pendente` — a nota já foi enviada com outro documento.
- Não reescrever `fiscal_notes.payload` de tentativa existente — só a nova tentativa remonta.

**Armadilhas:** a regra de reemissão (`nota_ja_existe_no_provedor`) continua valendo; não contorná-la.

### T11.5 — LGPD, aceite ponta a ponta e documentação

**Objetivo:** provar que o documento não vaza e que o fluxo fim a fim funciona (fake); documentar a operação.

**Depende de:** T11.2–T11.4.

**Contrato:** teste `DocumentoConsumidorNaoVazaTest`: executa fechamento com CPF, emissão e rejeição (`Http::fake`), captura `Log`/`report()` e inspeciona `AuditLog`, `motivo_detalhe`, resposta do painel e exceções; nenhum contém os 11 dígitos nem a forma mascarada completa. Atualizar `docs/plans/notaflows/` (seção de runbook na própria spec, seção 10) com o passo "smoke real opcional".

**Comportamento por modo:** `N/A: sem estado compartilhado`.

**Erros e fail-closed:** `N/A: tarefa de verificação`; falhas viram falha de teste.

**Segurança e privilégio:** reforça D7; sem permissões novas.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `DocumentoConsumidorNaoVazaTest::test_documento_nao_aparece_em_log_auditoria_ou_resposta` | ausência do número em todos os canais | fluxo HTTP + job sync + `Log::spy()` | `PreparaEmissaoNfce` | adicionar `Log::info(..., [$doc])` temporário faz o teste falhar (experimento de remoção na revisão) |
| `DocumentoConsumidorPontaAPontaTest::test_com_cpf_emite_com_destinatario_e_sem_cpf_emite_sem` | os dois caminhos na mesma configuração (caso positivo + negativo) | `POST payment.store` ×2 + `Http::fake` | idem | falha se ambos produzirem o mesmo corpo |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='DocumentoConsumidorNaoVazaTest|DocumentoConsumidorPontaAPontaTest'` → 2 testes verdes.
- `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.

**Não fazer:**
- Não logar o documento "só em debug" — nenhum nível é permitido.

**Armadilhas:** assertar ausência apenas de string mascarada deixa passar o número cru; comparar os dígitos completos.

## 7. Ordem de execução e dependências

T11.1 → T11.2 e T11.3 (paralelas) → T11.4 → T11.5. A migration (T11.1) deve existir antes de qualquer teste de captura.

## 8. Critérios de saída

- [x] Coluna, model oculto e validação nos dois requests — verificação: `vendor/bin/sail artisan test --compact --filter='DocumentoConsumidorRequestsTest|AttendanceCustomerDocument'` → 7 passed (44 assertions)
- [x] Captura delivery e salão antes do fechamento — verificação: `vendor/bin/sail artisan test --compact --filter='CapturaDocumentoConsumidorTest|FechamentoComCpfDisparaEmissaoComDestinatarioTest'` → 6 passed (25 assertions)
- [x] Mapper com `destinatario` correto e corpo congelado — verificação: `vendor/bin/sail artisan test --compact --filter='MontarEmissaoNfceActionTest|EmitirNfceActionTest|FiscalNotesTraducoesTest'` → 57 passed (1779 assertions)
- [x] Correção + reemissão com nova chave/corpo — verificação: `vendor/bin/sail artisan test --compact --filter='ReemissaoComDocumentoCorrigidoTest|AtualizarDocumentoConsumidorActionTest|FiscalNoteResourceTest'` → 13 passed (242 assertions)
- [x] Sem vazamento e ponta a ponta — verificação: `vendor/bin/sail artisan test --compact --filter='DocumentoConsumidorNaoVazaTest|DocumentoConsumidorPontaAPontaTest'` → 2 passed (54 assertions)
- [x] Controle negativo: removendo `ValidTaxId` de um request, ou gravando o documento após o fechamento, ou ecoando o documento em log, a suíte falha — verificação: 4 experimentos de remoção executados na revisão (E1–E4), todos fizeram a suíte falhar e foram revertidos (ver `fase-11-cpf-na-nota-code-review.md` §4)
- [x] Suíte e QA — verificação: `vendor/bin/sail artisan test --compact` → 4 skipped, 2021 passed (17001 assertions); `vendor/bin/sail bin pint --dirty --format agent` → passed; `vendor/bin/sail npm run build` → sem erro
- [x] Roadmap §11 com status refletido — verificação: `grep -n "fase-11" docs/plans/notaflows/notaflows-roadmap.md` → linha 268 com `Implementada`

**Definição de pronto:** todos os critérios acima marcados pela revisão com evidência; nenhum achado Crítico/Alto aberto.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Documento gravado depois do fechamento → nota automática sem CPF | gravar antes de fechar, mesma transação | `FechamentoComCpfDisparaEmissaoComDestinatarioTest` |
| Vazamento do CPF (log, auditoria, painel, props Inertia) | `$hidden`, auditoria por flags, máscara, sem `payload` no resource | `DocumentoConsumidorNaoVazaTest`, `FiscalNoteResourceTest`, `AttendanceCustomerDocumentModelTest` |
| `nome` interno do salão enviado ao fisco | nome só no delivery e 2–60 chars | `test_delivery_inclui_nome_apenas_quando_valido` |
| SEFAZ rejeita CPF inativo/inexistente (dígitos válidos) | vira `rejeitada` visível; corrigir e reemitir | `ReemissaoComDocumentoCorrigidoTest` |
| Edição indevida de nota já enviada | guardas D6 | `AtualizarDocumentoConsumidorActionTest` |

## 10. Dívidas e pendências

- **D-1:** `fiscal_notes.payload` e `attendances.customer_document` ficam em texto claro no banco do tenant (consistente com o restante do payload); criptografia em repouso/retenção ficam para a fase futura de LGPD (dono: produto/segurança). Regra "não logar" é imposta por teste (T11.5), não por docblock.
- **D-2:** smoke real em homologação com CPF de teste (opcional; Cardinal ativa) — pendência humana.
- **D-3:** vínculo com `Customer`/CRM (reuso do CPF entre pedidos) — fora, feature futura.

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Coluna normalizada e oculta | T11.1 | migration `…add_customer_document_to_attendances_table`, `Attendance` | `AttendanceCustomerDocumentModelTest`, `…MigrationTest` | T11.1 7 passed (44 assertions) |
| Validar com `ValidTaxId` (CPF ou CNPJ) | T11.1 | `StoreDeliveryOrderRequest`, `StorePaymentRequest` | `DocumentoConsumidorRequestsTest` | T11.1 7 passed (44 assertions) |
| Captura no delivery | T11.2 | `PlaceDeliveryOrderAction`, `DeliveryCheckoutPanel.vue` | `CapturaDocumentoConsumidorTest::test_checkout_delivery_grava_documento` | T11.2 6 passed (25 assertions) |
| Captura no salão antes de fechar | T11.2 | `RegisterPaymentAction`, `Payment/Index.vue` | `FechamentoComCpfDisparaEmissaoComDestinatarioTest` | T11.2 6 passed (25 assertions) |
| `destinatario` com `indicador_ie=9`, sem endereço | T11.3 | `MontarEmissaoNfceAction` | `MontarEmissaoNfceActionTest::test_cpf_monta_destinatario_com_indicador_ie_9` | T11.3 57 passed (1779 assertions) |
| Sem documento → sem destinatário | T11.3 | idem | `…::test_sem_documento_nao_monta_destinatario` | idem |
| Documento inválido bloqueia (fail-closed) | T11.3 | `EmissaoNfceBloqueadaException('documento_consumidor_invalido')` | `EmitirNfceActionTest::test_documento_invalido_bloqueia_sem_http` | idem |
| Corpo congelado/replay estável | T11.3 | `EmitirNfceAction` (inalterada) | `EmitirNfceActionTest::test_payload_gravado_contem_destinatario_e_replay_usa_o_mesmo_corpo` | idem |
| Correção e reemissão com nova chave | T11.4 | `AtualizarDocumentoConsumidorAction`, rota `fiscal-note.documento-consumidor` | `ReemissaoComDocumentoCorrigidoTest` | T11.4 13 passed (242 assertions) |
| Máscara no painel, sem payload | T11.4 | `FiscalNoteResource` | `FiscalNoteResourceTest::test_mascara_documento_e_nao_expoe_payload` | idem |
| Auditoria sem o número | T11.4 | `AuditLogger::record` | `AtualizarDocumentoConsumidorActionTest::test_auditoria_nao_contem_documento` | idem |
| Sem vazamento em log/exceção | T11.5 | — | `DocumentoConsumidorNaoVazaTest` | T11.5 2 passed (54 assertions) |
| Fluxo com e sem CPF | T11.5 | — | `DocumentoConsumidorPontaAPontaTest` | idem |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` verde e `vendor/bin/sail bin pint --dirty --format agent` limpo.
2. Cada linha da matriz tem artefato e teste existentes (nome conferido com `verificar_spec.py --testes`).
3. Experimentos de remoção: tirar `ValidTaxId`; mover a gravação para depois do fechamento; logar o documento; incluir `nome` no salão — a suíte deve falhar em cada um.
4. Cada célula da matriz de modos (seção 5) tem teste pelo caminho real (HTTP + fila `sync`).
5. Critérios de saída marcados somente com evidência; o status muda só na revisão.
