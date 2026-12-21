# fase-2 — Code review da implementação

> Revisão de 2026-12-21 do commit `a859fcf424c7e00661a0c2f738fd7e345e1a94b4` contra o [plano](fase-2-provisionamento-ponta-a-ponta.md). Baseline da fase: `9c4e67a3a1e08c0535774e74b7fb70b653d6ad6f` (`git diff 9c4e67a3..HEAD`). Modo: fechamento de todos os achados (sol-roda-plano). Nível: grande.

## 1. Resumo

- Suíte completa (`vendor/bin/sail composer test`): **4 skipped, 1250 passed (8477 assertions)**, exit 0 (rodada desta revisão, 86.97s).
- Suíte da fase (`artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows`): **195 passed (1341 assertions)** (fase-1: 79; delta +116; meta ≥ 149).
- `verificar_spec.py --nivel grande --testes`: **67 testes nomeados, 0 ausentes**.
- `bin pint --dirty --format agent`: `{"tool":"pint","result":"passed"}`.
- `migrate:status --database=saas --path=database/migrations/saas`: `create_notaflows_organizacoes_table [3] Ran`.
- `route:list --name=notaflows`: 5 rotas (`show` com `platform_role:super_admin,finance,registration`; 4 ações com `platform_role:super_admin`).
- `schedule:list | grep notaflows:reconciliar`: 1 linha (`0 6 * * *`).
- `grep -rn "credencial_secret" app`: ocorrências só na allow-list (`NotaFlowsOrganizacao`, resolver, 3 actions).

**Veredito: parcialmente aderente (bloqueado no gate humano do smoke — T2.10).** O código e os testes atendem a todos os critérios de saída verificáveis por suíte; o único critério sem evidência é o **smoke real em homologação** (T2.10 / critério §8 item 11 e critério macro da fase-2 no roadmap), que tem efeito externo (cria organização/credencial reais na NotaFlows) e é tratado pelo plano como gate humano. Sem essa evidência a fase não pode ser aprovada. **Limitação da revisão:** não reproduzi o smoke real (efeito externo); as premissas D-5 (campos de `POST .../credenciais`, paginação `apos_id`/`proximo_apos_id`, aceite dos 5 escopos por `escopos_maximos`) permanecem dependentes dele.

## 2. Achados

Nenhum achado de código (Crítica/Alta/Média/Baixa). A implementação foi lida integralmente (actions, API, resolver, token manager, principal, validador, migration, modelo, controller, commands, rotas, Vue) e nenhum desvio de contrato foi encontrado.

| # | Severidade | Tarefa | Arquivo:linha | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| — | — | T2.10 | (procedimento manual) | Smoke real em homologação **não executado**; critério de saída §8 item 11 e critério macro do roadmap sem evidência | progress file (linha 17/66); `NOTA_FLOWS_DRIVER=real` não rodado nesta fase | Decisão humana (opções na seção 4) |

## 3. Pontos conformes (com evidência)

- **Idempotência nas 10 rotas** (`NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` = 7 + 3 de provisionamento): `test_rotas_de_provisionamento_exigem_chave` + `test_rotas_que_exigem_chave_tem_idempotency_key_no_spec` (10) → verde.
- **Escopos por principal (RD16):** `NotaFlowsTokenManager::escopoDoPrincipal()` omite `scope` para delegado sem escopos e usa `escopos_vinculo` (5 escopos, sem `organizacoes:provisionar`); `config/notaflows.php:escopos_vinculo` = exatamente RD16. Testes `test_delegado_envia_somente_seus_escopos`, `test_delegado_sem_escopos_omite_scope`, `test_revendedor_continua_enviando_oauth_scope` → verde.
- **Tabela `notaflows_organizacoes` na `saas`:** migration nova com `venue_id` unique, `organizacao_uuid` unique, `index estado`, `down()` = `dropIfExists`; `Venue::notaFlowsOrganizacao(): HasOne`; modelo `$connection='saas'`, `$table` explícito.
- **Segredo criptografado e oculto:** cast `encrypted`, `$hidden=['credencial_secret']`, `credencial_secret`/`credencial_client_id` fora de `$fillable` (só `forceFill` nas actions/resolver). `test_secret_fica_criptografado_no_banco`, `test_secret_nao_vaza_em_serializacao`, `test_mass_assignment_nao_aceita_secret` → verde.
- **Provisionamento idempotente/recuperável (D4–D6, D11):** lock por venue com `block(5)`/`finally` release, validação local antes de I/O, corpo congelado, chaves determinísticas, recuperação por rotação, falha de gravação logada sem segredo e recuperável. 24 testes → verde.
- **Rotação (D8) e Encerramento (D10):** `invalidar()` pós-gravação; encerrar apaga credencial só após sucesso do provedor; `limparCredencialLocal()` para reconciliação. 9 e 8 testes → verde.
- **Resolver único (D8) e allow-list:** `NotaFlowsCredencialResolver::principalDoVenue()`; `test_segredo_so_e_referenciado_por_classes_permitidas` varre `app/`; grep confirma allow-list. 10 + 2 testes → verde.
- **Reconciliação (D9):** só leitura no provedor, escrita local restrita, divergências só reportadas (exit 2), schedule 06:00. 12 testes → verde.
- **Backoffice/comandos (D12, D13):** allow-list nominal no Inertia (nunca o model), sem segredo em props/flash/CLI, papéis corretos. 22 testes + `npm run build` exit 0 → verde.
- **Sem HTTP dentro de transação:** `test_transacao_nao_envolve_http` → verde.

### Experimentos de remoção (protocolo §12 item 3) — todos com controle negativo confirmado

| Proteção | Experimento | Teste | Resultado |
|---|---|---|---|
| cast `encrypted` | `'encrypted'` → `'string'` | `test_secret_fica_criptografado_no_banco` | **falha** (confirma proteção) |
| `$hidden` | remover `'credencial_secret'` do `$hidden` | `test_secret_nao_vaza_em_serializacao` | **falha** |
| `invalidar()` pós-rotação | comentar `$this->tokens->invalidar(...)` | `test_rotacao_invalida_token_em_cache` | **falha** |
| escopos por principal | delegado passa a usar `oauth_scope` do revendedor | `test_delegado_envia_somente_seus_escopos` | **falha** |
| corpo congelado | `corpo_provisionamento` recalculado a cada execução | `test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo` | **falha** |
| chave persistida de rotação | `persistirChaveRotacao` vira no-op | `test_falha_de_rede_mantem_segredo_antigo_e_chave` | **falha** |
| ordem apagar×chamar | limpar credencial **antes** do `DELETE` | `test_falha_do_provedor_preserva_credencial` | **falha** |
| allow-list do segredo | arquivo novo em `app/` referenciando `credencial_secret` | `test_segredo_so_e_referenciado_por_classes_permitidas` | **falha** |

Todas as edições temporárias foram revertidas (`git checkout`); working tree limpo ao final.

## 4. Matriz de critérios de saída (§8)

| Critério | Evidência | Estado |
|---|---|---|
| Rotas exigem chave + token delegado com escopos próprios | `tests/Unit/NotaFlows tests/Feature/NotaFlows` 195 passed | aprovado |
| Tabela `saas` com segredo criptografado sem vazamento | `--filter=NotaFlowsOrganizacao` 9 passed; migração `[3] Ran` | aprovado |
| Provisionamento idempotente/recuperável | `--filter=ProvisionarOrganizacaoNotaFlowsActionTest` 24 passed | aprovado |
| Rotação grava segredo e invalida token | `--filter=RotacionarCredencialNotaFlowsActionTest` 9 passed | aprovado |
| Encerramento apaga credencial após sucesso | `--filter=EncerrarVinculoNotaFlowsActionTest` 8 passed | aprovado |
| Resolver único + isolamento | `--filter=CredencialResolverTest` 10 passed; grep allow-list | aprovado |
| Reconciliação agendada, só reporta divergências | `--filter=ReconciliarOrganizacoesCommandTest` 12 passed; schedule 1 linha | aprovado |
| Backoffice/comandos sem expor segredo | `--filter="VenueNotaFlowsControllerTest\|ProvisionarNotaFlowsCommandTest"` 22 passed; build exit 0 | aprovado |
| Controle negativo dos mecanismos críticos | 8 experimentos de remoção (seção 3) | aprovado |
| Suíte completa + formatação | `composer test` 4 skipped/1250 passed; pint passed | aprovado |
| **Smoke real em homologação** | **não executado (gate humano; efeito externo)** | **pendente de decisão humana** |

## 5. Próximos passos

1. Decisão humana sobre o smoke real (T2.10) — opções abaixo.
2. Executado o smoke (ou aprovada a pendência), re-rodar os comandos de aceite e, se o provedor rejeitar os 5 escopos por `escopos_maximos`/`limite_organizacoes`, PARAR e registrar pendência externa (D3/RD16) sem reduzir escopos.
3. Confirmar no smoke as premissas D-5 (campos de resposta de `POST .../credenciais`, paginação `apos_id`/`proximo_apos_id`) — extração tolerante e limite de 50 páginas já implementados como mitigação.

**Pergunta de decisão humana (bloqueio):** o critério de saída §8 item 11 e o critério macro da fase-2 exigem execução real do provisionamento em homologação (efeito externo: cria organização/credencial reais). Aprovar exige essa evidência (a skill não presume evidência ausente).

## 6. Re-revisão — validação das correções e fechamento do smoke (2026-12-21)

> Rodada de re-revisão (modo fechamento) do commit `c196879f671a4c362a4b780f41e3fd92ed2c3e62` contra o baseline da rodada anterior `be5c5dc`. Escopo: diff `be5c5dc..HEAD` + critérios dependentes + suíte completa. Decisão humana do smoke real **resolvida** (executada pela Sol em homologação; evidências abaixo).

### 6.1 Correções validadas (diff `be5c5dc..HEAD`)

| # | Correção | Arquivos | Validação |
|---|---|---|---|
| 1 | `provisionar()` extrai `uuid`/`estado` da **raiz (201)** ou de **`dados` (replay 200)** | `NotaFlowsOrganizacoesApi` | `test_provisionar_extrai_recurso_da_raiz_no_201_e_de_dados_no_replay_200` |
| 2 | `oauth_scope` default com 6 escopos do MLP (token do revendedor) | `config/notaflows.php`, `.env.example` | `config:show notaflows.oauth_scope`; `test_revendedor_continua_enviando_oauth_scope` |
| 3 | **RD16 confirmada**: `escopos_vinculo` (6) = `organizacoes:provisionar` + 5 do MLP (pré-condição do provedor, imutável) | `config/notaflows.php`, action, factory, spec D3/RD16 | `test_fluxo_feliz_chega_a_ativo` (assert 6 no vínculo) |
| 4 | `escopos_credencial_delegada` (5) separado; `organizacoes:provisionar` não concedível à credencial (422 real) | `config`, action, resolver | `test_fluxo_feliz_chega_a_ativo` (assert 5 na credencial), `CredencialResolverTest::test_devolve_principal_delegado_com_escopos` (5, sem `organizacoes:provisionar`) |
| 5 | 409 `chave_idempotencia_reutilizada` na credencial → incrementa `tentativa_credencial` e reenvia 1× com chave nova | action | `test_409_chave_idempotencia_reutilizada_incrementa_tentativa_e_reenvia`, `test_409_chave_idempotencia_reutilizada_persistente_propaga` |
| 6 | 403 `escopo_insuficiente` na credencial fail-closed, **sem retry** | action | `test_escopo_insuficiente_na_credencial_propaga_sem_retry` |

Nenhuma regressão identificada no diff das correções; contratos públicos preservados (a mudança do resolver de `$vinculo->escopos` → `config('notaflows.escopos_credencial_delegada')` está refletida na spec §4.2/T2.7 e é coerente: a coluna `escopos` guarda o vínculo (6), o principal delegado pede os 5 concedíveis).

### 6.2 Smoke real em homologação (T2.10) — evidência humana (Sol)

- `notaflows:provisionar` (driver real): exit 0 — org `1226b410-a720-4f75-9049-58cac7936f95` (201, vínculo ativo de 6 escopos); credencial delegada `01a29a4a-c865-704d-83ef-ea79c5a5dd3b`; estado local `ativo`.
- `notaflows:reconciliar`: exit 0, 0 divergências (org de diagnóstico encerrada via `DELETE /v1/organizacoes/{uuid}/vinculo` → 204).
- `notaflows:rotacionar-credencial`: exit 0.
- Replay de `notaflows:provisionar`: exit 0 (no-op idempotente, mesma org/credencial).
- Observação operacional: em Sail, `NOTA_FLOWS_DRIVER=real` deve ir dentro do container (`docker compose exec -e …`), não exportado no host.

### 6.3 Comandos desta rodada (resultados)

| Comando | Resultado |
|---|---|
| `vendor/bin/sail composer test` | pass — **4 skipped, 1255 passed (8514 assertions)**, 86.75s, exit 0 |
| `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` | pass — **200 passed (1378 assertions)** |
| `vendor/bin/sail bin pint --dirty --format agent` | pass (`{"tool":"pint","result":"passed"}`) |
| `verificar_spec.py --nivel grande --testes` | pass — **67 testes nomeados, 0 ausentes** |

Nota de transparência: a primeira execução de `composer test` nesta rodada acusou 9 falhas transitórias (`column "preferred_phone_hand" ... does not exist`) por execução paralela de duas suítes contra os mesmos bancos de teste — cenário documentado em `tests/RefreshAllDatabases.php:29-33`. Re-executada isoladamente, a suíte passa limpa (contagem acima); os 9 casos não têm relação com a fase-2.

### 6.4 Veredito final

**Aprovado.** Zero achados de código; todas as correções pós-smoke validadas por teste; smoke real em homologação com evidência humana registrada; todos os critérios de saída (§8) atendidos com evidência. Pendências restantes: **nenhuma** impeditiva (D-1 a D-6 seguem como dívidas com dono na spec §10).
