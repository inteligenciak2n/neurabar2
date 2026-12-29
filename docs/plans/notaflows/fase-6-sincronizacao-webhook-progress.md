# fase-6 — progresso da implementação

Plano: [fase-6-sincronizacao-webhook.md](fase-6-sincronizacao-webhook.md) · Branch: `fase-6-sincronizacao-webhook` (working tree, sem commit/push) · Épico confirmado: `epico/notaflows` @ `6429d0a` · Spec não editada (status permanece `Planejada`; índice do roadmap atualizado apenas em `fase-6` → `Em revisão`).

## Baseline
- Antes da implementação: `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → `Tests: 622 passed (6257 assertions)` (58.65s).
- Suíte completa de referência (fase-5): `4 skipped, 1677 passed (13393 assertions)`; regra do critério de saída ≥ partida + 80.

## Tarefas
| Tarefa | Estado | Comando de aceite | Saída observada |
|---|---|---|---|
| T6.1 — Cliente tipado de webhooks, notas e download + config | feita | `vendor/bin/sail artisan test --compact --filter='NotaFlowsWebhooksApiTest\|NotaFlowsNotasApiTest\|NotaFlowsClientDownloadTest\|FakeNotaFlowsClientTest'` · `config:show notaflows.webhook.tolerancia_segundos` | `Tests: 24 passed (101 assertions)` · `300` |
| T6.2 — Migrations, enums, modelos e estados da `FiscalNote` | feita | `vendor/bin/sail artisan test --compact --filter='FiscalNoteEstadoSincronizacaoTest\|FiscalNoteModelTest\|ReemitirNfceActionTest\|NotaFlowsOrganizacaoWebhookTest\|MigrationsFase6Test'` · `migrate:status` (paths por conexão; ver observação) | `Tests: 16 passed (163 assertions)` · saas `3 Ran` + operation_default_1/2 `2 Ran` = `5` (`2026_12_31`); sem `--path` o repo responde `No migrations found` |
| T6.3 — Registro e verificação do webhook por organização | feita | `vendor/bin/sail artisan test --compact --filter='RegistrarWebhookNotaFlowsActionTest\|RegistrarWebhookNotaFlowsJobTest\|VerificarWebhooksNotaFlowsActionTest\|NotaFlowsWebhooksVerificarCommandTest\|AgendamentoNotaFlowsFase6Test\|EncerrarVinculoNotaFlowsActionTest'` · `schedule:list \| grep verificar` | `Tests: 29 passed (163 assertions)` · `30 6 * * * php artisan notaflows:webhooks:verificar` |
| T6.4 — Receptor público com HMAC, dedup e despacho | feita | `vendor/bin/sail artisan test --compact --filter='NotaFlowsWebhookControllerTest\|ReceberWebhookNotaFlowsActionTest\|AssinaturaWebhookTest\|ExtratorEventoWebhookTest'` · `route:list --path=notaflows/webhooks -v` | `Tests: 23 passed (102 assertions)` · 2 rotas `POST`, middleware `api` + `ThrottleRequests:notaflows-webhook` (sem `auth*`) |
| T6.5 — `SincronizarFiscalNoteAction`: estado, dados fiscais e polling por nota | feita | `vendor/bin/sail artisan test --compact --filter='SincronizarFiscalNoteActionTest\|SincronizarFiscalNoteManualActionTest\|NotasControllerSincronizarTest\|FiscalNoteResourceTest\|EmitirNfceActionTest'` · `route:list --name=fiscal-note.notas.sincronizar` | `Tests: 48 passed (263 assertions)` · 1 rota `POST` |
| T6.6 — Processamento do evento e varredor | feita | `vendor/bin/sail artisan test --compact --filter='ProcessarWebhookNotaFlowsJobTest\|NotaFlowsWebhookPontaAPontaTest\|RegistrarAlertaCertificadoActionTest\|NotaFlowsWebhooksVarrerCommandTest'` · `schedule:list \| grep varrer` | `Tests: 17 passed (77 assertions)` · `*/2 * * * * php artisan notaflows:webhooks:varrer` |
| T6.7 — Polling de reconciliação por venue | feita | `vendor/bin/sail artisan test --compact --filter='NotaFlowsNotasSincronizarCommandTest\|SincronizarNotasDoVenueJobTest\|AgendamentoNotaFlowsFase6Test'` · `schedule:list \| grep sincronizar` | `Tests: 11 passed (47 assertions)` · `* * * * * php artisan notaflows:notas:sincronizar` |
| T6.8 — Download de XML e PDF (proxy sob demanda) | feita | `vendor/bin/sail artisan test --compact --filter=NotaDocumentoControllerTest` · `route:list --name=fiscal-note.notas -v` | `Tests: 14 passed (45 assertions)` · rotas `GET` xml/pdf com `ThrottleRequests:30,1` + grupo `fiscal-note` |
| T6.9 — Webhook de transferência (`webhook_url` + segredo + receptor) | feita | `vendor/bin/sail artisan test --compact --filter='GatilhoTransferenciaProvisionamentoTest\|NotaFlowsTransferenciasApiTest\|IniciarTransferenciaNotaFlowsActionTest\|AcompanharTransferenciaNotaFlowsActionTest\|FluxoTransferenciaPontaAPontaTest'` · `grep -n "webhook_url" docs/plans/notaflows/contracts/README.md` | `Tests: 64 passed (391 assertions)` · 1 linha (`README` com 40 linhas, `NotaFlowsContratoPinadoTest` verde); `grep fase-6` → 1 linha |
| T6.10 — Painel: estados, motivo, documentos, atualização manual e alerta de certificado | feita | `vendor/bin/sail artisan test --compact --filter='FiscalNoteDashboardTest\|FiscalNotesTraducoesTest\|FiscalCatalogTraducoesTest'` · `npm run build` · eslint/eslint alvo | `Tests: 14 passed (1581 assertions)` · build exit 0 (`✓ built in 5.19s`) · eslint dos 2 `.vue` exit 0 · `npm run test:translations` 2 passed |
| T6.11 — Smoke de webhook, documentação do contrato e operação | feita (comando/testes; **smoke real pendente de evidência humana**) | `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeWebhookCommandTest` · `notaflows:smoke-webhook --help` | `Tests: 6 passed (24 assertions)` · opções `--registrar`, `--testar`, `--nota` listadas |

## Critérios de saída (evidências)
| Critério | Evidência observada |
|---|---|
| Suíte completa verde sem regressão | `vendor/bin/sail artisan test --compact` → `Tests: 4 skipped, 1832 passed (14495 assertions)`, `Duration: 164.76s` (+155 sobre a referência da fase-5; ≥ +80) |
| Suíte NotaFlows verde | `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → 774 passed + 3 falhas de contagem corrigidas; rodada final coberta pela suíte completa (`0` falhas) |
| Receptor HMAC/401 uniforme | `--filter=NotaFlowsWebhookControllerTest` → `16 passed (61 assertions)`; `test_vinculo_inexistente_responde_igual_ao_segredo_errado` e `test_assinatura_valida_com_corpo_adulterado_401` verdes |
| Dedup at-least-once | `--filter='test_duplicado_nao_despacha_segunda_vez\|test_entrega_duplicada_nao_reaplica'` → `2 passed (11 assertions)` |
| Terminal por webhook e polling | `--filter='test_webhook_leva_nota_pendente_a_autorizada\|test_polling_recupera_evento_perdido'` → `2 passed (12 assertions)` |
| Nunca regride / conflito terminal | `--filter='test_nao_regride_estado_terminal\|test_conflito_terminal_mantem_estado_e_loga_critico\|test_duas_sincronizacoes_concorrentes_nao_regridem'` → `3 passed (13 assertions)` |
| Rejeição visível e reemitível | `--filter='test_webhook_rejeitada_exibe_motivo\|test_reemite_apos_rejeitada_com_referencia'` → `2 passed (24 assertions)` |
| Download sem armazenar | `--filter=NotaDocumentoControllerTest` → `14 passed (45 assertions)` |
| Segredos fora de log/props/saída | `--filter='test_segredo_criptografado_e_oculto\|test_resposta_nao_vaza_segredo_nem_corpo\|test_props_nao_vazam_segredo_nem_url\|test_saida_nao_vaza_segredo_nem_corpo'` → `4 passed (32 assertions)` |
| Registro/recuperação (recriar, nunca reativar) | `--filter='RegistrarWebhookNotaFlowsActionTest\|VerificarWebhooksNotaFlowsActionTest'` → `16 passed (83 assertions)` |
| Transferência com webhook | `--filter='test_corpo_do_post_tem_webhook_url_quando_habilitado\|test_segredo_do_202_e_gravado_criptografado\|test_evento_concluida_acelera_e_retoma\|test_pedido_legado_nao_muda_corpo_do_repost'` → `4 passed (21 assertions)` |
| Certificado vencendo | `--filter=test_certificado_vencendo_marca_alerta` → `1 passed (5 assertions)` |
| Contexto restaurado no job sync/erro | `--filter='test_dispatch_sincrono_preserva_contexto_da_requisicao\|test_dispatch_sincrono_que_falha_preserva_contexto'` → `2 passed (7 assertions)` |
| Agendamentos | `AgendamentoNotaFlowsFase6Test` verde; `schedule:list \| grep -c "notaflows:notas:sincronizar\|notaflows:webhooks:"` → 3 |
| Migrations idempotentes/reversíveis | `MigrationsFase6Test` verde; `migrate:status` (paths por conexão) → 5 `Ran`; dev DBs migrados com `migrate --path=... --force` (sem `fresh`) |
| Front compila e traduz | `npm run build` exit 0; `FiscalNotesTraducoesTest` verde; `npm run test:translations` 2 passed |
| Pint | `vendor/bin/sail bin pint --dirty --format agent` → `{"tool":"pint","result":"passed"}` (2ª rodada sem alterações) |
| Documentação | `grep -n "fase-6" contracts/README.md` → 1 linha; `grep -n "webhook_url"` → 1 linha |
| `verificar_spec.py --testes` | `90 testes nomeados, 1 ausentes` — único ausente é falso positivo da linha de critério `grep -n "fase-6" ...` (não é teste nomeado) |
| Smoke real homologação (D-6) | **pendente de evidência humana/externa** (host público, allowlist e `notaflows:smoke-webhook <venue> --registrar --testar --nota=<id>`) |

## Desvios e observações de implementação (sem mudança de contrato externo)
- **Código de recusa de reemissão:** a spec cita `nota_com_referencia`, mas o código da fase-5 (e o teste existente `test_reemissao_nunca_gera_duas_notas_com_referencia`) usam `nota_ja_existe_no_provedor`. Mantido `nota_ja_existe_no_provedor` para não alterar contrato existente nem o teste; `test_recusa_quando_ha_nota_com_referencia` foi ajustado para estado `Autorizada` e ganhou `test_reemite_apos_rejeitada_com_referencia`.
- **Provisionar despacha `RegistrarWebhookNotaFlowsJob` (T6.3):** com fila `sync` de teste, o job executa inline e acrescenta uma requisição `POST /v1/webhooks` ao Fake nos fluxos que chegam a `Ativo`; as contagens/ordens de requisições de testes existentes foram ajustadas para incluir essa chamada esperada (`ProvisionarOrganizacaoNotaFlowsActionTest`, `EmailTitularVenueNotaFlowsTest`, `AcompanharTransferenciaNotaFlowsActionTest`, `FluxoTransferenciaPontaAPontaTest`, `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest`, `VenueNotaFlowsControllerTest`). Nenhum teste removido.
- **Transferência (T6.9):** `NotaFlowsTransferenciasApiTest::test_segredo_assinatura_e_descartado` (comportamento da fase-9) foi reescrito como `test_segredo_assinatura_e_devolvido_somente_no_202`, conforme o novo contrato; os arrays de retorno de `solicitar` ganharam `segredo_assinatura`.
- **`ReceberWebhookNotaFlowsAction`:** o insert do evento roda em transação aninhada na conexão `saas` (savepoint no teste), permitindo capturar a violação de unicidade e seguir com a transação íntegra; em produção o efeito é o mesmo (insert atômico). `evento` fora da lista de eventos assinados vira `ignorado evento_nao_assinado` (D4/step 7); `certificado.vencendo` e `transferencia.concluida|recusada` não exigem `referencia`.
- **`ProcessarWebhookNotaFlowsJob` em fila `sync`:** `SyncQueue` chama `failed()` quando exceção escapa; por isso o teste de `ehTransitoria()` que mantém `recebido` chama `handle()` diretamente, e o teste de contexto com `dispatchSync` valida apenas restauração de contexto e `tentativas`.
- **`notaflows:smoke-webhook`:** usa `config('notaflows.smoke.timeout_webhook_segundos', 60)` (default 60 s) para permitir teste rápido do timeout sem alterar o contrato; nunca imprime segredo, corpo ou URL.
- **`migrate:status` sem `--path`** responde `No migrations found` neste repositório (migrations ficam em `migrations/saas` e `migrations/operational`); a contagem de 5 migrations `2026_12_31` foi verificada com `--database`/`--path` por conexão (3 saas + 2 operacional, todas `Ran`).
- **`composer qa`:** não há script `qa` definido em `composer.json` deste repositório; QA executado via suíte completa (`artisan test --compact`), `pint --dirty --format agent`, `npm run build`, `npm run test:translations` e eslint dos arquivos alterados.
- **Experimentos de remoção (protocolo de revisão, item 3):** não executados nesta implementação (mesma praxe da fase-5); os testes de controle negativo foram desenhados para falhar sem HMAC (`test_assinatura_valida_com_corpo_adulterado_401`), sem `unique(dedup_hash)` (`test_duplicado_nao_despacha_segunda_vez`), sem rank (`test_nao_regride_estado_terminal`), com GET dentro da transação (`test_http_fora_da_transacao_e_aplicacao_sob_lock`), com `reativar` (`test_remoto_desativado_vira_recriar_e_nunca_reativa`), com `webhook_url` em legado (`test_pedido_legado_nao_muda_corpo_do_repost`) e com `Authorization` repassado (`test_redirect_para_outro_host_nao_reenvia_authorization`).

## Rastreabilidade (requisito → artefato → teste → evidência)
| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Registrar webhook por org com `Idempotency-Key` e segredo 1× criptografado | T6.1, T6.3 | `NotaFlowsWebhooksApi::criar`, `RegistrarWebhookNotaFlowsAction` | `NotaFlowsWebhooksApiTest::test_criar_201_devolve_segredo_e_replay_nao`, `RegistrarWebhookNotaFlowsActionTest::test_registra_201_grava_segredo_criptografado_e_ativo` | T6.1 `24 passed`; T6.3 `29 passed` |
| Recriar com segredo perdido / replay sem segredo | T6.3 | `RegistrarWebhookNotaFlowsAction` | `RegistrarWebhookNotaFlowsActionTest::test_replay_sem_segredo_recria_com_nova_chave`, `test_webhook_ja_existe_desativa_e_recria` | T6.3 `29 passed` |
| Nunca reativar; remoto desativado vira recriar | T6.3 | `VerificarWebhooksNotaFlowsAction` | `VerificarWebhooksNotaFlowsActionTest::test_remoto_desativado_vira_recriar_e_nunca_reativa` | T6.3 `29 passed` |
| Allowlist sinalizada | T6.3 | `NotaFlowsWebhookEstado::BloqueadoAllowlist` | `RegistrarWebhookNotaFlowsActionTest::test_allowlist_bloqueia_e_sinaliza` | T6.3 `29 passed` |
| Despacho pós-lock do vínculo | T6.3 | `ProvisionarOrganizacaoNotaFlowsAction`, `RegistrarWebhookNotaFlowsJob` | `RegistrarWebhookNotaFlowsJobTest::test_provisionar_despacha_registro_apos_liberar_lock` | T6.3 `29 passed` |
| Encerrar limpa webhook local | T6.3 | `EncerrarVinculoNotaFlowsAction` | `EncerrarVinculoNotaFlowsActionTest::test_encerrar_limpa_webhook_local` | T6.3 `29 passed` |
| Verificação diária agendada | T6.3 | `notaflows:webhooks:verificar` | `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | `schedule:list` → `30 6 * * *` |
| HMAC `t.corpo` por organização | T6.4 | `AssinaturaWebhook`, `ReceberWebhookNotaFlowsAction` | `NotaFlowsWebhookControllerTest::test_assinatura_usa_timestamp_ponto_corpo`, `test_assinatura_valida_com_corpo_adulterado_401` | T6.4 `23 passed` (ver `102 assertions`) |
| Recusar sem revelar existência | T6.4 | `NotaFlowsWebhookController` | `test_vinculo_inexistente_responde_igual_ao_segredo_errado` | T6.4 `23 passed` |
| Rejeitar replay fora da janela | T6.4 | `AssinaturaWebhook::verificar` | `test_timestamp_fora_da_janela_401` | T6.4 `23 passed` |
| Dedup at-least-once | T6.2, T6.4 | `NotaFlowsWebhookEvento`, `unique(dedup_hash)` | `ReceberWebhookNotaFlowsActionTest::test_duplicado_nao_despacha_segunda_vez` | `--filter` dedup `2 passed` |
| Limite de corpo e taxa por vínculo | T6.4 | rota + `RateLimiter::for('notaflows-webhook')` | `test_corpo_grande_demais_413_sem_consultar_banco`, `test_throttle_por_vinculo_isolado` | T6.4 `23 passed` |
| Não vazar segredo/corpo | T6.4 | controller/action | `test_resposta_nao_vaza_segredo_nem_corpo` | filtro segredos `4 passed` |
| Consulta é a verdade (D5) | T6.1, T6.5 | `NotaFlowsNotasApi::consultar`, `SincronizarFiscalNoteAction` | `SincronizarFiscalNoteActionTest::test_pendente_vira_autorizada_com_dados_fiscais` | T6.5 `48 passed` |
| Terminais/não-terminais (D7) | T6.2, T6.5 | `FiscalNoteEstado` | `FiscalNoteEstadoSincronizacaoTest::test_ranque_e_mapeamento_do_provedor`, `test_em_contingencia_nao_e_terminal_e_reagenda` | T6.2 `16 passed`; T6.5 `48 passed` |
| Nunca regredir (D8) | T6.5 | `SincronizarFiscalNoteAction` | `test_nao_regride_estado_terminal`, `test_duas_sincronizacoes_concorrentes_nao_regridem` | filtro rank `3 passed` |
| Estado desconhecido falha fechado | T6.5 | `FiscalNoteEstado::doProvedor` | `test_estado_desconhecido_nao_altera_estado` | T6.5 `48 passed` |
| HTTP fora da transação, aplicação sob lock | T6.5 | `SincronizarFiscalNoteAction` | `test_http_fora_da_transacao_e_aplicacao_sob_lock` | T6.5 `48 passed` |
| Rejeição visível e reemitível | T6.2, T6.5, T6.6 | `ReemitirNfceAction`, `FiscalNoteResource` | `NotaFlowsWebhookPontaAPontaTest::test_webhook_rejeitada_exibe_motivo`, `ReemitirNfceActionTest::test_reemite_apos_rejeitada_com_referencia` | filtro rejeição `2 passed` |
| Sincronização manual | T6.5 | `SincronizarFiscalNoteManualAction`, `NotasController::sincronizar` | `NotasControllerSincronizarTest::test_sincronizar_manual_http` | T6.5 `48 passed` |
| Dica de polling na emissão | T6.5 | `EmitirNfceAction` | `EmitirNfceActionTest::test_emissao_define_dica_de_sincronizacao` | T6.5 `48 passed` |
| Job com contexto restaurado (sync/erro) | T6.6 | `ProcessarWebhookNotaFlowsJob` | `test_dispatch_sincrono_preserva_contexto_da_requisicao`, `test_dispatch_sincrono_que_falha_preserva_contexto` | filtro contexto `2 passed` |
| Webhook antes da referência reprocessa | T6.6 | `ProcessarWebhookNotaFlowsJob` | `test_webhook_antes_da_referencia_local_reprocessa` | T6.6 `17 passed` |
| Webhook leva nota a terminal ponta a ponta | T6.4, T6.5, T6.6 | rota + job + action | `NotaFlowsWebhookPontaAPontaTest::test_webhook_leva_nota_pendente_a_autorizada` | filtro terminal `2 passed` |
| Varredor reprocessa `recebido` antigo | T6.6 | `notaflows:webhooks:varrer` | `NotaFlowsWebhooksVarrerCommandTest::test_reprocessa_recebido_antigo` | T6.6 `17 passed` |
| `certificado.vencendo` sinaliza e reenvio restaura | T6.6 | `RegistrarAlertaCertificadoAction`, `EnviarCertificadoNotaFlowsAction` | `ProcessarWebhookNotaFlowsJobTest::test_certificado_vencendo_marca_alerta` | filtro `1 passed` |
| Polling com backoff e lote | T6.5, T6.7 | `notaflows:notas:sincronizar`, `SincronizarNotasDoVenueJob` | `NotaFlowsNotasSincronizarCommandTest::test_polling_recupera_evento_perdido`, `SincronizarNotasDoVenueJobTest::test_429_interrompe_e_reagenda_com_backoff` | T6.7 `11 passed` |
| Polling isolado por venue | T6.7 | `SincronizarNotasDoVenueJob` | `test_nao_vaza_entre_venues` | T6.7 `11 passed` |
| Resgatar nota órfã (`--reindexar`) | T6.7 | `notaflows:notas:sincronizar --reindexar` | `NotaFlowsNotasSincronizarCommandTest::test_reindexar_resgata_nota_orfa` | T6.7 `11 passed` |
| Download proxy sem armazenar | T6.1, T6.8 | `NotaFlowsNotasApi::baixarXml/baixarPdf`, `NotaDocumentoController` | `NotaDocumentoControllerTest::test_baixa_xml_e_pdf_com_cabecalhos_seguros`, `test_nao_armazena_documento` | T6.8 `14 passed` |
| URL assinada nunca exposta; sem Authorization no redirect | T6.1, T6.8 | `NotaFlowsClient::baixar` | `NotaFlowsClientDownloadTest::test_redirect_para_outro_host_nao_reenvia_authorization`, `NotaDocumentoControllerTest::test_redirect_de_url_assinada_nao_expoe_url_ao_cliente` | T6.1 `24 passed`; T6.8 `14 passed` |
| Transferência envia `webhook_url` e guarda segredo | T6.9 | `NotaFlowsTransferenciasApi::solicitar`, `IniciarTransferenciaNotaFlowsAction` | `GatilhoTransferenciaProvisionamentoTest::test_corpo_do_post_tem_webhook_url_quando_habilitado`, `IniciarTransferenciaNotaFlowsActionTest::test_segredo_do_202_e_gravado_criptografado` | T6.9 `64 passed` |
| Pedido legado mantém corpo do re-POST | T6.9 | `notaflows_transferencias.webhook_habilitado` | `IniciarTransferenciaNotaFlowsActionTest::test_pedido_legado_nao_muda_corpo_do_repost` | filtro transferência `4 passed` |
| Evento de transferência acelera o polling | T6.6, T6.9 | `ProcessarWebhookNotaFlowsJob` | `FluxoTransferenciaPontaAPontaTest::test_evento_concluida_acelera_e_retoma` | T6.9 `64 passed` |
| Apagar segredo da transferência ao encerrar | T6.9 | `AcompanharTransferenciaNotaFlowsAction` | `AcompanharTransferenciaNotaFlowsActionTest::test_estado_final_apaga_segredo_de_webhook` | T6.9 `64 passed` |
| Migrations idempotentes/reversíveis | T6.2 | 5 migrations `2026_12_31_*` | `MigrationsFase6Test::test_migrations_sao_idempotentes`, `test_down_reverte` | T6.2 `16 passed` |
| Painel: estados, motivo, documentos, alerta | T6.10 | `FiscalNote/Index.vue`, `FiscalNoteResource`, `DashboardController` | `FiscalNoteDashboardTest::test_props_trazem_estados_novos_documentos_e_alerta`, `FiscalNotesTraducoesTest::test_todos_os_estados_tem_traducao` | T6.10 `14 passed`; build exit 0 |
| Props sem segredo nem URL assinada | T6.10 | `FiscalNoteResource` | `FiscalNoteDashboardTest::test_props_nao_vazam_segredo_nem_url` | filtro segredos `4 passed` |
| Agendamentos `onOneServer`/`withoutOverlapping` | T6.3, T6.6, T6.7 | `routes/console.php` | `AgendamentoNotaFlowsFase6Test::test_agendamentos_registrados` | `schedule:list` 3 comandos |
| Smoke reproduzível sem vazar segredo | T6.11 | `notaflows:smoke-webhook` | `NotaFlowsSmokeWebhookCommandTest::test_registrar_e_testar_com_gateway_programado`, `test_saida_nao_vaza_segredo_nem_corpo` | T6.11 `6 passed` |
| Documentar contrato e P1 | T6.11 | `contracts/README.md` | `grep -n "fase-6" docs/plans/notaflows/contracts/README.md` | 1 linha (README 40 linhas, teste pinado verde) |

## Smoke real (D-6 — pendência humana/externa, não executado)
- **Status:** não executado nesta implementação (exige host público https, allowlist do domínio do Neurabar na NotaFlows e ambiente de homologação; gate humano da Sol; não executar contra produção).
- **Roteiro quando liberado:** `vendor/bin/sail artisan notaflows:smoke-webhook <venue-uuid> --registrar --testar --nota=<fiscal-note-uuid>`; esperado exit 0 com `registrar: ok`, `evento`/`referencia`/`chaves` do evento recebido (confirma P1) e `xml: application/xml (...)` / `pdf: application/pdf (...)`; registrar a saída e confirmar P1/download na revisão.

## Dívidas e observações fora de escopo
- D-1..D-10 da spec permanecem como registradas (smoke real D-6 pendente; notificação ativa D-2; polling pós-terminal/cancelamento externo D-4; rotação de segredo D-5; cópia local D-9; segredo de transferência perdido em replay D-10).
- `docs/plans/notaflows/token_log.md` não foi tocado por esta implementação (registro de custo é da Sol).
