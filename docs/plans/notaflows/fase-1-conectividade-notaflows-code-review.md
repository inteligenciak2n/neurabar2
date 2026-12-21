# fase-1 — Conectividade NotaFlows — Code review da implementação

> Revisão de 2026-12-21 do commit `15d7e6ac9589fb8d5666ef6d0691cf3dfe5a48b3` contra o [plano](fase-1-conectividade-notaflows.md). Baseline do épico: `a71188f7c302250e2c15bd6ee8a27626297750bd`. Modo: fechamento de todos os achados (`sol-roda-plano`).

## 1. Resumo

- Qualidade automática: `vendor/bin/sail composer test` → **4 skipped, 1132 passed (7762 assertions)**, exit 0 (baseline `4 skipped, 1055 passed / 7136 assertions`; delta **+77 passed**, todos da fase, mesmos 4 skipped — sem regressão).
- `vendor/bin/sail bin pint --test` (arquivos da fase) → **passed**, sem pendências.
- `verificar_spec.py --testes` → **46 testes nomeados, 0 ausentes**.
- Veredito: **aderente** em todos os critérios automatizados e na matriz de rastreabilidade; **um critério de saída pendente — "Smoke real em homologação" (gate G1)** — por dependência externa (credencial do revendedor sem o escopo `organizacoes:provisionar`), registrada na spec (§9) e no roadmap (§10/RD16). Não é achado de código.
- Limitações da revisão: não reproduzi o smoke real (evidência humana registrada no progress); lock single-flight validado com store `array` (simulação) — prova com Redis real é dívida D-1; não rodei experimentos de remoção (já registrados no progress, 6 experimentos).

## 2. Achados

Nenhum achado de código (Crítica/Alta/Média/Baixa). O único item em aberto é um **critério de saída pendente por dependência externa**, não um defeito:

| # | Severidade | Tarefa | Local | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| — | (pendência externa, não achado) | T1.8 / critério "Smoke real em homologação" | `.env` (credencial), não código | `notaflows:smoke` real executado: `/v1/status` 200 (fluxo chegou à 2ª chamada), mas `GET /v1/revendedor/organizacoes` → `403 escopo_insuficiente`; exit 1 | progress T1.8 + seção Dívidas; spec §9 "Credencial revendedor sem escopo"; roadmap §10/RD16 | Conceder `organizacoes:provisionar` à credencial do revendedor (NotaFlows/operação) e reexecutar o smoke até exit 0; decisão humana sobre aprovar com pendência ou bloquear |

## 3. Pontos conformes (matriz de critérios da spec auditada)

| Critério de saída (§8) | Comando executado | Resultado observado | Estado |
|---|---|---|---|
| Contratos 2.0.0 pinados e íntegros | `(cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS)` | `v1.yaml: SUCESSO`, `v1-revendedor.yaml: SUCESSO` | ✅ |
| Binding e fail-closed por ambiente | `--filter=NotaFlowsBindingTest` | 5 passed (12 assertions) | ✅ |
| Mapeamento problem+json completo | `--filter=NotaFlowsProblemaTest` | 18 passed (94 assertions) ≥ 12 | ✅ |
| Autenticação, cache TTL<900, principals, single-flight, segredo ausente | `--filter=NotaFlowsTokenManagerTest` | 12 passed (79 assertions) ≥ 12 | ✅ |
| Cliente: retry seguro, 401, Idempotency-Key, replay | `--filter=NotaFlowsClientTest` | 27 passed (292 assertions) ≥ 22 | ✅ |
| Deriva cliente×contrato | `--filter=NotaFlowsContratoPinadoTest` | 6 passed (70 assertions) | ✅ |
| Fake fiel ao real | `--filter="FakeNotaFlowsClientTest\|NotaFlowsValidadorRequisicaoTest"` | 6 passed (64 assertions) | ✅ |
| Smoke (automatizado) | `--filter=NotaFlowsSmokeCommandTest` | 3 passed (15 assertions) | ✅ |
| **Smoke real em homologação (G1)** | `NOTA_FLOWS_DRIVER=real ... notaflows:smoke` (evidência humana no progress) | exit 1 — `403 escopo_insuficiente` em orgs | ⛔ pendente (externo) |
| Nenhuma requisição real na suíte | `grep -rln preventStrayRequests tests/Feature/NotaFlows tests/Unit/NotaFlows` | presente nas 5 classes que usam `Http::fake` | ✅ |
| Controles negativos executados | `grep -c 'remoção' ...-progress.md` | 8 (≥ 5); 6 experimentos de remoção registrados | ✅ |
| Formatação | `vendor/bin/sail bin pint --test <arquivos da fase>` | `result: passed` | ✅ |
| Suíte completa sem regressão | `vendor/bin/sail composer test` | 4 skipped, 1132 passed (7762 assertions), exit 0 | ✅ |
| Documentação | `contracts/README.md` existe + `test_readme_menciona_versao_pinada` | README presente; teste incluso no `ContratoPinadoTest` (6 passed) | ✅ |

Rastreabilidade (§11): 46 testes nomeados existem e passam; contratos PHP (§4.2) conferidos por leitura — assinaturas de `NotaFlowsContract`, `NotaFlowsPrincipal`, `NotaFlowsResposta`, `NotaFlowsTokenManager`, `NotaFlowsRotas`, exceções (§4.3) e mapeamento de erros conformes. D7 local, elegibilidade de retry (POST sem chave nunca repete), renovação por 401 única, mascaramento de secret (`__debugInfo`/`__serialize`), hashes pinados — todas implementadas conforme spec.

## 4. Próximos passos

1. Decisão humana sobre o critério "Smoke real em homologação" (pendente por escopo externo): aprovar a fase com dívida registrada, ou manter `Em implementação` até o smoke retornar exit 0 (ver questão em aberto).
2. Conceder `organizacoes:provisionar` à credencial do revendedor e reexecutar `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:smoke` → exit 0 com `status:` e `organizacoes: N`.
3. Dívidas registradas (não bloqueiam código): D-1 (lock em Redis real, fase-2), D-2 (`NOTA_FLOWS_CACHE_STORE=redis` em produção), D-3..D-6 conforme §10.

## 5. Validação das correções

Não aplicável (primeira rodada; nenhum achado de código a corrigir).
