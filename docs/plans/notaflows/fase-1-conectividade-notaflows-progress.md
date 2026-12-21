# fase-1 — progresso da implementação

Plano: [fase-1-conectividade-notaflows.md](fase-1-conectividade-notaflows.md) · Baseline: `vendor/bin/sail composer test` → `Tests: 4 skipped, 1055 passed (7136 assertions)` (77.58s) · Branch: `fase-1-conectividade-notaflows` @ `17e64d4` (épico `a71188f7c302250e2c15bd6ee8a27626297750bd`)

## Tarefas
| Tarefa | Estado (pendente/feita) | Comando de aceite | Saída observada |
|---|---|---|---|
| T1.1 — Configuração, `.env.example` e binding seguro | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsBindingTest` · `vendor/bin/sail artisan config:show notaflows.contract_version` | `Tests: 5 passed (12 assertions)` · `notaflows.contract_version ... 2.0.0` |
| T1.2 — Contratos 2.0.0 pinados | feita | `(cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS)` · `--filter=NotaFlowsContratoPinadoTest` | `v1.yaml: SUCESSO` / `v1-revendedor.yaml: SUCESSO` (sha256 idênticos ao §4.5; `info.version: 2.0.0`) · `Tests: 6 passed (70 assertions)` (inclui T1.6/T1.9) |
| T1.3 — Exceções tipadas e leitor de problem+json | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsProblemaTest` | `Tests: 18 passed (94 assertions)` |
| T1.4 — `NotaFlowsPrincipal` e `NotaFlowsTokenManager` | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsTokenManagerTest` | `Tests: 14 passed (89 assertions)` (12 originais + 2 da correção de `scope`) |
| T1.5 — `NotaFlowsClient` (driver real) | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsClientTest` | `Tests: 27 passed (292 assertions)` (7 rotas do data provider contadas individualmente) |
| T1.6 — Teste de deriva: cliente × contrato pinado | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest` | `Tests: 6 passed (70 assertions)` |
| T1.7 — `FakeNotaFlowsClient` (driver fake) | feita | `vendor/bin/sail artisan test --compact --filter="FakeNotaFlowsClientTest\|NotaFlowsValidadorRequisicaoTest"` | `Tests: 6 passed (63 assertions)` |
| T1.8 — Comando de smoke real (`notaflows:smoke`) | feita (automatizado); smoke real validado após correção do `scope` | `--filter=NotaFlowsSmokeCommandTest` · `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:smoke` | `Tests: 3 passed (15 assertions)` · 1ª execução (antes da correção): `403 escopo_insuficiente`, exit `1` · após a correção e invalidação do token cacheado: `status: degradado` / `organizacoes: 0`, exit `0` (saída sem segredos; ver Correção pós-G1) |
| T1.9 — Documentação e fechamento | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlows` · `vendor/bin/sail bin pint --dirty --format agent` · `python3 .../verificar_spec.py <spec> --testes` · `vendor/bin/sail composer test` | `Tests: 79 passed (636 assertions)` · pint sem pendências · `46 testes nomeados, 0 ausentes` · `Tests: 4 skipped, 1134 passed (7772 assertions)` (ver seção Suíte completa) |

## Desvios aprovados
| # | Trecho do plano | Conflito | Decisão do usuário | Data |
|---|---|---|---|---|
| 1 | §4.4 (pedido OAuth sem `scope`) e T1.4 "Não fazer" ("Não passar `scope` no `POST` token") | O gate G1 real mostrou que o servidor NotaFlows devolve token com `scopes: []` quando o campo `scope` está ausente, causando `403 escopo_insuficiente` em `GET /v1/revendedor/organizacoes`; com `scope` no corpo form-urlencoded os escopos são concedidos (evidência empírica da Sol, matriz A/B/C/D) | Correção autorizada pela Sol: `NotaFlowsTokenManager` envia `scope` quando `config('notaflows.oauth_scope')` é string não vazia (default `organizacoes:provisionar notas:emitir notas:consultar` via `NOTA_FLOWS_OAUTH_SCOPE`; vazio/ausente omite o campo) e ajuste mínimo do §4.4 da spec | 2026-12-21 |

## Correção pós-G1 — envio de `scope` OAuth
- **Achado (causa raiz):** `NotaFlowsTokenManager::solicitarToken()` não enviava `scope`; o provedor emite token com `scopes: []` e `GET /v1/revendedor/organizacoes` devolve `403 escopo_insuficiente`.
- **Evidência empírica da Sol (matriz A/B/C/D, API real):** sem `scope` → `scopes: []`; com `scope` no corpo `application/x-www-form-urlencoded` (único ou múltiplos separados por espaço; `%3A`/`%20` ou literal funcionam igual) → escopos concedidos.
- **Correção:** `NotaFlowsTokenManager` inclui `scope` no corpo do `POST /oauth/token` quando `config('notaflows.oauth_scope')` é string não vazia (valor enviado exatamente como configurado; `null`/vazio/só espaços omitem o campo); `config/notaflows.php` ganhou `oauth_scope` (`NOTA_FLOWS_OAUTH_SCOPE`, default `organizacoes:provisionar notas:emitir notas:consultar`); `.env.example` documenta a chave; `.env` local (não versionado) recebeu o mesmo valor; spec §4.4 atualizada (ajuste mínimo autorizado).
- **Testes:** `NotaFlowsTokenManagerTest::test_pedido_de_token_inclui_scope_da_config` (corpo form inclui `scope` igual à config), `test_pedido_de_token_omite_scope_sem_config` (`null`, `''`, `'   '` → campo ausente); `test_invalid_client_vira_autenticacao` ajustado para `! array_key_exists('scope', $request->data())` e `setUp` fixa `oauth_scope => null`.
- **Comandos da correção:** `vendor/bin/sail artisan test --compact --filter=NotaFlowsTokenManagerTest` → `Tests: 14 passed (89 assertions)`; `--filter=NotaFlows` → `Tests: 79 passed (636 assertions)`; `vendor/bin/sail bin pint --dirty --format agent` → `passed`; `vendor/bin/sail artisan config:show notaflows.oauth_scope` → `organizacoes:provisionar notas:emitir notas:consultar`; `vendor/bin/sail composer test` → `Tests: 4 skipped, 1134 passed (7772 assertions)` (81.12s), exit 0.
- **Validação real (G1):** 1ª execução do smoke após a correção ainda deu `403 escopo_insuficiente` porque o token antigo (`scopes: []`) estava no cache `database` (TTL 840 s); após `NotaFlowsTokenManager::invalidar(NotaFlowsPrincipal::revendedor())`, `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:smoke` → `status: degradado` / `organizacoes: 0`, exit `0` (evidência sem segredos; `status: degradado` é resposta 200 legítima de `/v1/status`).

## Controles negativos (experiências de remoção)
| # | Proteção | Experimento de remoção | Teste que falhou (evidência) | Restaurado |
|---|---|---|---|---|
| 1 | D7 — Idempotency-Key obrigatória nas 7 rotas (validação local) | remoção da checagem `NotaFlowsRotas::exigeChaveIdempotencia()` no `NotaFlowsValidadorRequisicao::validar` | `NotaFlowsClientTest::test_rota_de_configuracao_sem_chave_nao_envia` → `Tests: 7 failed (7 assertions)` | sim (código restaurado; teste verde) |
| 2 | Elegibilidade de retry (POST sem chave nunca repete) | remoção da regra de elegibilidade (`$permiteRepeticao = true`) no `NotaFlowsClient::requisitar` | `NotaFlowsClientTest::test_post_sem_chave_nao_e_repetido` → `Tests: 1 failed` (assert de count de requisições) | sim |
| 3 | Segredo fora da chave de cache | remoção do hash da chave de cache (secret concatenado em `NotaFlowsPrincipal::chaveCache`) | `NotaFlowsTokenManagerTest::test_chave_de_cache_e_valores_nao_contem_secret` → `Tests: 1 failed` | sim |
| 4 | Segredo/token fora do log | remoção da regra "sem token no log" (linha `Log::info` com `token` adicionada temporariamente no `NotaFlowsClient`) | `NotaFlowsClientTest::test_log_nao_contem_segredos_nem_corpo` → `Tests: 1 failed` | sim |
| 5 | Fake recusado fora de local/testing | remoção da guarda de ambiente no `AppServiceProvider::resolveNotaFlowsDriver` (`'fake'` sempre permitido) | `NotaFlowsBindingTest::test_fake_recusado_fora_de_local_e_testing` → `Tests: 1 failed`; no experimento apareceu um falso-verde do teste (catch de `RuntimeException` engolia `AssertionFailedError` do `fail()`), corrigido para capturar e afirmar a exceção | sim |
| 6 | Hashes dos contratos pinados | remoção de integridade: 1 byte novo anexado a `docs/plans/notaflows/contracts/v1.yaml` | `sha256sum -c SHA256SUMS` → `v1.yaml: FALHOU`; `NotaFlowsContratoPinadoTest::test_hashes_conferem` → `Tests: 1 failed` | sim (`v1.yaml` restaurado; `sha256sum -c` → `SUCESSO` nos 2) |

## Rastreabilidade (requisito → artefato → teste → saída)
| Requisito | Artefato | Teste | Saída |
|---|---|---|---|
| Specs 2.0.0 pinados e íntegros | `docs/plans/notaflows/contracts/{v1.yaml,v1-revendedor.yaml,SHA256SUMS,README.md}` | `NotaFlowsContratoPinadoTest::test_hashes_conferem`, `test_versao_pinada_igual_a_config` | 6 passed (70 assertions) |
| Config de timeouts/retry/versão/driver; `.env.example` | `config/notaflows.php`, `.env.example` | `NotaFlowsBindingTest` (5) | 5 passed (12 assertions); `config:show notaflows.contract_version` → 2.0.0 |
| Binding por ambiente, fake nunca em produção | `AppServiceProvider::resolveNotaFlowsDriver` | `NotaFlowsBindingTest` | 5 passed |
| Mapeamento de erros problem+json | `app/Exceptions/NotaFlows/*`, `NotaFlowsProblema` | `NotaFlowsProblemaTest` | 18 passed (94 assertions) |
| Autenticação OAuth2 por principal, cache TTL < 900, single-flight | `NotaFlowsPrincipal`, `NotaFlowsPrincipalTipo`, `NotaFlowsTokenManager`, `NotaFlowsResposta` | `NotaFlowsTokenManagerTest` (14) | 14 passed (89 assertions) |
| Escopo OAuth no pedido de token (correção G1) | `NotaFlowsTokenManager`, `config/notaflows.php` (`oauth_scope`) | `NotaFlowsTokenManagerTest::test_pedido_de_token_inclui_scope_da_config`, `test_pedido_de_token_omite_scope_sem_config` | 14 passed (89 assertions) |
| Cliente: validação local, retry seguro, 401, replay, multipart, logs | `NotaFlowsClient`, `NotaFlowsRotas`, `NotaFlowsValidadorRequisicao`, `NotaFlowsCabecalhos` | `NotaFlowsClientTest` (27) | 27 passed (292 assertions) |
| Deriva cliente×spec | `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` × specs | `NotaFlowsContratoPinadoTest` | 6 passed |
| Fake fiel ao real | `FakeNotaFlowsClient` + validador comum | `FakeNotaFlowsClientTest`, `NotaFlowsValidadorRequisicaoTest` | 6 passed (63 assertions) |
| Smoke automatizado | `App\Console\Commands\NotaFlowsSmokeCommand` | `NotaFlowsSmokeCommandTest` (3) | 3 passed (15 assertions) |
| Smoke real (gate G1 manual) | comando `notaflows:smoke` com credenciais do `.env` | execução manual (seção T1.8) | após a correção do `scope` e invalidação do token em cache: `status: degradado` / `organizacoes: 0`, exit 0 |
| Documentação do processo de pin | `docs/plans/notaflows/contracts/README.md` (≤40 linhas) | `NotaFlowsContratoPinadoTest::test_readme_menciona_versao_pinada` | 6 passed |

## Suíte completa
- `vendor/bin/sail composer test` (rodada da correção pós-G1, executada uma vez): `Tests: 4 skipped, 1134 passed (7772 assertions)`, `Duration: 81.12s`, exit 0.
- Sem regressão: baseline `4 skipped, 1055 passed (7136 assertions)`; delta `+79 passed` (77 da fase + 2 da correção de `scope`), mesmos `4 skipped`.

## Dívidas e observações fora de escopo
- **Smoke real (gate G1) — resolvido pela correção do `scope`:** a 1ª execução deu `403 escopo_insuficiente` (token emitido sem `scope` → `scopes: []`); após a correção, o smoke real retornou exit 0 (`status: degradado`, `organizacoes: 0`). Observação operacional: após deploy da correção, um token antigo sem escopo ainda em cache (TTL de até 840 s no store configurado) pode causar `403 escopo_insuficiente` transitório até expirar/invalidar (`NotaFlowsTokenManager::invalidar()`).
- Spec: §4.4 atualizada com o ajuste mínimo autorizado (envio de `scope` via `notaflows.oauth_scope`) e, em micro-ajuste de consistência, a linha superada "Não passar `scope` no `POST` token" em T1.4 "Não fazer" foi substituída por "- Não enviar `scope` arbitrário: usar apenas o valor de `config('notaflows.oauth_scope')` (env `NOTA_FLOWS_OAUTH_SCOPE`), omitindo o campo quando a config for vazia." — a inconsistência apontada acima está corrigida; restante da spec intocado.
- `.env` local recebeu `NOTA_FLOWS_OAUTH_SCOPE` (arquivo ignorado pelo git, não versionado); `.env.example` documenta a mesma chave com o default.
- Lock de single-flight testado com store `array` (simulação de concorrência via releitura sob lock); prova com Redis real e dois processos continua sendo a dívida D-1 da spec (fase-2).
- `__debugInfo()`/`__serialize()` mascaram/bloqueiam o secret conforme contrato (testado com `print_r`, `var_dump`, `json_encode` e `serialize`); no PHP, `var_export()` e o cast `(array)` ainda expõem propriedades privadas de qualquer objeto — limitação da linguagem, fora do controle do `__debugInfo` (não usado pelo código).
- `NotaFlowsResposta` ganhou o getter aditivo `cabecalhos()` (normalizado) para o fake propagar cabeçalhos no replay; os métodos do contrato (§4.2) seguem com as assinaturas exatas.
- Status do plano e do índice do roadmap transicionados para `Em implementação` no início e `Em revisão` no fechamento (convenção `fluxo.md` §4), sem alterar contrato/decisões/checkboxes.
