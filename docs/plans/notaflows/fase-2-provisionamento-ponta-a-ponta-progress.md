# fase-2 — progresso da implementação

Plano: [fase-2-provisionamento-ponta-a-ponta.md](fase-2-provisionamento-ponta-a-ponta.md) · Baseline: `vendor/bin/sail artisan test --compact --filter=NotaFlows` → `Tests: 79 passed (636 assertions)` · Baseline da fase (phase-1): `4 skipped, 1134 passed (7772 assertions)` · Branch: `fase-2-provisionamento-ponta-a-ponta` (épico `9c4e67a3a1e08c0535774e74b7fb70b653d6ad6f`)

## Tarefas
| Tarefa | Estado (pendente/feita) | Comando de aceite | Saída observada |
|---|---|---|---|
| T2.1 — Ajustes fase-1 (chaves, escopos por principal, config) | feita | `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` | `Tests: 87 passed (702 assertions)` ao fim de T2.1 (79 → 87; +3 token +1 validador +1 alias contrato +3 data provider cliente real) |
| T2.2 — Migration, enum, model, factory, relação | feita | `--filter=NotaFlowsOrganizacao` · `migrate:status --database=saas --path=database/migrations/saas \| grep create_notaflows_organizacoes` | `Tests: 9 passed (47 assertions)` · `2026_12_22_000000_create_notaflows_organizacoes_table ... [3] Ran` |
| T2.3 — `NotaFlowsOrganizacoesApi` | feita | `--filter=NotaFlowsOrganizacoesApiTest` | `Tests: 12 passed (64 assertions)` |
| T2.4 — Provisionamento idempotente e recuperável | feita | `--filter=ProvisionarOrganizacaoNotaFlowsActionTest` | `Tests: 24 passed (168 assertions)` |
| T2.5 — Rotação da credencial delegada | feita | `--filter=RotacionarCredencialNotaFlowsActionTest` | `Tests: 9 passed (63 assertions)` |
| T2.6 — Encerramento do vínculo | feita | `--filter=EncerrarVinculoNotaFlowsActionTest` | `Tests: 8 passed (45 assertions)` |
| T2.7 — `NotaFlowsCredencialResolver` + guarda de segredo | feita | `--filter=CredencialResolverTest` · `--filter=NotaFlowsSegredoPermitidoTest` · `grep -rn "credencial_secret" app --include=*.php` | `Tests: 10 passed (19 assertions)` (4 casos de data provider contados) · `Tests: 2 passed (12 assertions)` · ocorrências só em `NotaFlowsOrganizacao`, `NotaFlowsCredencialResolver` e 3 actions (T2.4–T2.6) |
| T2.8 — Reconciliação com `GET /v1/revendedor/organizacoes` | feita | `--filter=ReconciliarOrganizacoesCommandTest` · `schedule:list \| grep notaflows:reconciliar` | `Tests: 12 passed (59 assertions)` · `0 6 * * * php artisan notaflows:reconciliar` (1 linha) |
| T2.9 — Comandos de operação e backoffice | feita | `--filter="VenueNotaFlowsControllerTest\|ProvisionarNotaFlowsCommandTest"` · `route:list --name=notaflows` · `npm run build` | `Tests: 22 passed (161 assertions)` · 5 rotas (`show` com `platform_role:super_admin,finance,registration`; ações e `reconciliar` com `platform_role:super_admin`) · `built in 4.87s`, exit 0 |
| T2.10 — Documentação, smoke e fechamento | feita (código/testes; smoke real pendente de gate humano) | `--compact tests/Unit/NotaFlows tests/Feature/NotaFlows` · `pint --dirty` · `composer test` · `verificar_spec.py --testes` | `Tests: 195 passed (1341 assertions)` (≥79+70) · `{"tool":"pint","result":"passed"}` · `4 skipped, 1250 passed (8477 assertions)` · `67 testes nomeados, 0 ausentes` · smoke real em homologação **não executado** (gate humano / premissas D-5) |

## Desvios aprovados
| # | Trecho do plano | Conflito | Decisão do usuário | Data |
|---|---|---|---|---|
| — | — | nenhum desvio de contrato/decisão | — | — |

## Observações de implementação (sem desvio de contrato)
- `migrate:status --database=saas` sem `--path` retorna `No migrations found` neste projeto (comportamento preexistente: as migrations ficam em `database/migrations/saas` + `saas/support`); o aceite de T2.2 foi verificado com `--path=database/migrations/saas` → `Ran`.
- `NotaFlowsContratoPinadoTest::test_hashes_conferem` (nome referenciado pela fase-1) foi preservado; T2.10 nomeia `test_hash_dos_contratos_pinados_nao_mudou` (existente), implementado como alias que executa o mesmo teste para satisfazer `verificar_spec.py --testes` sem quebrar a verificação da fase-1.
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` ganhou as 3 rotas de provisionamento (10 total); o teste de contrato pinado agora procura cada operação `post` em `v1.yaml` e `v1-revendedor.yaml` e aceita `Idempotency-Key` tanto via `$ref` ao componente quanto inline (rotação).
- `docs/plans/notaflows/contracts/README.md` atualizado com as 6 rotas da fase-2 e a premissa D-5 (≤40 linhas, validado por `NotaFlowsContratoPinadoTest`).
- `NotaFlowsOrganizacao::limparCredencialLocal()` centraliza a limpeza das colunas de credencial para a reconciliação (D10) sem espalhar referências a `credencial_secret` fora da allow-list.
- `NotaFlowsOrganizacao` usa `$table = 'notaflows_organizacoes'` explícito (pluralização do Eloquent geraria `nota_flows_organizacaos`).

## Rastreabilidade (requisito → artefato → teste → saída)
| Requisito | Artefato | Teste | Saída |
|---|---|---|---|
| Rotas de provisionamento exigem `Idempotency-Key` | `NotaFlowsRotas` | `NotaFlowsValidadorRequisicaoTest::test_rotas_de_provisionamento_exigem_chave` | incluído em `tests/Unit/NotaFlows tests/Feature/NotaFlows` → 195 passed |
| Delegado pede só seus escopos (RD16) | `NotaFlowsPrincipal`, `NotaFlowsTokenManager` | `NotaFlowsTokenManagerTest::test_delegado_envia_somente_seus_escopos`, `test_delegado_sem_escopos_omite_scope`, `test_revendedor_continua_enviando_oauth_scope` | idem |
| Vínculo na `saas`, 1 por venue (RD1, RD11) | migration, `NotaFlowsOrganizacao` | `NotaFlowsOrganizacaoModelTest::test_venue_id_e_unico`, `test_relacao_venue_e_conexao_saas` | `--filter=NotaFlowsOrganizacao` → 9 passed |
| Credencial criptografada (RD10) | cast `encrypted` | `test_secret_fica_criptografado_no_banco` | idem |
| Segredo não vaza | `$hidden`, allow-list Inertia | `test_secret_nao_vaza_em_serializacao`, `test_mass_assignment_nao_aceita_secret`, `VenueNotaFlowsControllerTest::test_show_nao_expoe_segredo` | 9 passed · 22 passed |
| Cliente das 6 rotas do revendedor | `NotaFlowsOrganizacoesApi` | `NotaFlowsOrganizacoesApiTest` (12) | 12 passed |
| Provisionar org com `usuario_inicial` e `escopos` (RD1, RD16) | `ProvisionarOrganizacaoNotaFlowsAction` | `test_fluxo_feliz_chega_a_ativo` | 24 passed |
| Replay idempotente sem duplicar (RD13) | chave `neurabar:org:{venue}` | `test_chave_de_idempotencia_do_provisionamento_e_estavel`, `test_replay_da_organizacao_nao_duplica_linha` | idem |
| Retomada por passo persistido | estados + corpo congelado | `test_falha_na_credencial_retoma_do_passo_persistido`, `test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo` | idem |
| Recuperação do secret 1× por rotação | passo 6 | `test_credencial_sem_segredo_recupera_por_rotacao`, `test_409_nome_duplicado_recupera_por_rotacao` | idem |
| Validar documento/usuário/venue ativo | passo 1 | `test_cnpj_invalido_falha_fechado`, `test_sem_documento_falha_fechado`, `test_venue_inativo_nao_cria_linha_nem_chama_api`, `test_sem_usuario_inicial_falha_fechado` | idem |
| Rotação grava segredo e invalida token | `RotacionarCredencialNotaFlowsAction` | `test_rotacao_grava_novo_segredo_e_audita`, `test_rotacao_invalida_token_em_cache` | 9 passed |
| Encerrar vínculo e apagar credencial local | `EncerrarVinculoNotaFlowsAction` | `test_encerrar_apaga_credencial_e_marca_encerrado`, `test_encerrar_invalida_token_em_cache` | 8 passed |
| Resolver único e isolamento | `NotaFlowsCredencialResolver` | `CredencialResolverTest::test_isolamento_entre_venues`, `test_principal_nao_e_serializavel`; `NotaFlowsSegredoPermitidoTest::test_segredo_so_e_referenciado_por_classes_permitidas` | 10 passed · 2 passed |
| Reconciliação (comando + schedule) | `ReconciliarOrganizacoesNotaFlowsAction`, `notaflows:reconciliar` | `ReconciliarOrganizacoesCommandTest::test_suspensa_remota_vira_suspenso_local`, `test_schedule_registrado` | 12 passed |
| `revendedor_suspenso` sinalizado, sem alterar estado | `ultimo_erro_codigo`, alerta Vue | `test_revendedor_suspenso_nao_altera_estado`, `VenueNotaFlowsControllerTest::test_revendedor_suspenso_exibe_alerta` | 24 passed · 22 passed |
| Status e ações no backoffice (papéis) | `VenueNotaFlowsController`, `Show.vue` | `VenueNotaFlowsControllerTest::test_finance_so_le_nao_age`, `test_nao_platform_nao_acessa`, `test_venue_de_outra_corporation_404` | 22 passed |
| Comandos sem imprimir segredo | 3 comandos | `ProvisionarNotaFlowsCommandTest::test_provisiona_e_nao_imprime_segredo`, `test_rotaciona_credencial_e_nao_imprime_segredo`, `test_encerra_vinculo_com_force_e_nao_imprime_segredo` | 22 passed |
| Smoke real em homologação | procedimento manual | evidência humana | **pendente** (gate humano; premissas D-5) |

## Suíte completa e QA
- `vendor/bin/sail composer test` (executada uma vez no fechamento): `Tests: 4 skipped, 1250 passed (8477 assertions)`, `Duration: 88.69s`, exit 0. Delta vs baseline da fase: `+116 passed`, mesmos `4 skipped`.
- `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows`: `Tests: 195 passed (1341 assertions)` (fase-1: 79 → delta +116; meta ≥ 149).
- `vendor/bin/sail bin pint --dirty --format agent`: `{"tool":"pint","result":"passed"}`.
- `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-2-provisionamento-ponta-a-ponta.md --nivel grande --testes`: `67 testes nomeados, 0 ausentes` (exit 0).
- `vendor/bin/sail npm run build`: `✓ built in 4.87s`, exit 0.
- `vendor/bin/sail artisan route:list --name=notaflows`: 5 rotas com middlewares da seção 4.2 (`-v` conferido).
- `vendor/bin/sail artisan schedule:list | grep notaflows:reconciliar`: 1 linha (`0 6 * * *`).
- `vendor/bin/sail artisan migrate:status --database=saas --path=database/migrations/saas | grep create_notaflows_organizacoes`: `[3] Ran`.

## Dívidas e observações fora de escopo
- **Smoke real de homologação (T2.10)** não foi executado por ser gate humano com efeito externo (criar/rotacionar organização real na NotaFlows). Procedimento pendente: `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:provisionar <venue>` → `notaflows:reconciliar` → `notaflows:rotacionar-credencial <venue>` → repetir provisionar (no-op); se o provedor rejeitar os 5 escopos por `escopos_maximos`/`limite_organizacoes`, parar e registrar decisão humana (D3/RD16).
- **D-5 (premissas externas):** formato real dos campos de `POST .../credenciais` (extração tolerante `dados.*`/raiz implementada) e paginação `apos_id`/`proximo_apos_id` só se confirmam no smoke real; token delegado será validado na primeira chamada delegada da fase-3 (não testado contra o provedor aqui, conforme instrução).
- Dívidas herdadas D-1, D-2, D-3, D-4 e D-6 permanecem como registradas na spec (seção 10).
- Experimentos de remoção das proteções críticas (protocolo de revisão §12 item 3) não foram executados nesta implementação; ficam para a revisão da Venus.
