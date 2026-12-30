# fase-10 — Code review da implementação

> Revisão de 2026-12-30 do commit `917cab9caeb63b34293ffc048465172c4ea86afe` (branch `fase-10-ativacao-producao`) contra o [plano](fase-10-ativacao-producao.md). Baseline do épico: `393bd961e9ca4f62b36d5273ca70aa86abe289ee`. Modo: **fechamento de todos os achados** (`sol-roda-plano`).

## 1. Resumo

**Veredito: código aderente — não aprovado (bloqueado em gate humano).** Toda a implementação (T10.1–T10.10) está conforme o plano, com suíte verde e os 4 experimentos de remoção das proteções críticas confirmando que os testes provam as proteções. **Um único critério de saída (§8) segue sem evidência executada:** o smoke real em homologação (`notaflows:smoke-ativacao --testar` e `--ida-volta --confirmo-chave-global-desligada`), que é gate humano da Sol e exige confirmação escrita da NotaFlows de que `FISCAL_PRODUCAO_HABILITADA` está desligada e os gatilhos do venue estão em manual. Per §8 "Definição de pronto" e §12.5, esse critério só é marcado com evidência do smoke real; a aprovação (`Implementada`) fica bloqueada até decisão humana (ver §4).

- Qualidade: `tests/Feature/NotaFlows tests/Unit/NotaFlows` → **934 passed (9539 assertions)**, exit 0. Suíte completa relatada pelo autor: `4 skipped, 1989 passed` (não re-executada integralmente nesta revisão — ver limitações).
- `verificar_spec.py --nivel grande --testes` → `52 testes nomeados, 0 ausentes`.
- Achados: **nenhum** (Crítica/Alta/Média/Baixa).

**Limitações da revisão:** não re-executei a suíte completa do projeto (`artisan test --compact`), o `pint` nem o `npm run build` (confiando nas saídas registradas no progress file e na suíte NotaFlows + testes de UI executados aqui); não executei o smoke real (gate humano); não consultei banco real (esta fase não toca banco — D1, sem migration).

## 2. Achados

Nenhum achado. As quatro proteções críticas do §12.3 foram submetidas a experimento de remoção e a suíte **falhou em cada uma**, confirmando que os testes provam as proteções:

| Proteção removida (temporariamente) | Teste | Resultado | Restauração |
|---|---|---|---|
| Gate D3 (`producao_checklist_incompleto`) em `AlternarAmbienteEmitenteNotaFlowsAction` | `test_producao_recusada_sem_certificado_testado` | **1 failed** (PATCH enviado sem o gate; Fake sem resposta) | `git checkout` (diff vazio) |
| Confirmação explícita (`ambiente_confirmacao_ausente`) | `test_producao_exige_confirmacao` | **1 failed** (PATCH enviado sem confirmação) | restaurado |
| `role:owner,general_manager` dos grupos `settings`+`fiscal` | `test_papeis_sem_permissao_recebem_403` | **1 failed** (esperado 403, recebeu 302) | restaurado |
| Restrição "gate só em `erro`+`producao`" em `FiscalNoteResource` | `test_gate_so_em_producao` | **1 failed, 13 assertions** (gate apareceu em homologação) | restaurado |

Working tree limpa após os experimentos (`git status --short` vazio; `HEAD` inalterado em `917cab9`).

## 3. Pontos conformes

- **D1** — sem migration/coluna; `testado_em` lido ao vivo de `GET /v1/certificados` (certificado escolhido pela regra de CNPJ do venue). Código: `ConsultarSituacaoFiscalNotaFlowsAction::aplicarCertificado` (linhas 250–303).
- **D2** — `pronto` por ambiente vigente; bloco `producao.{pronto,pendencias}` independente. Código: `ConsultarSituacaoFiscalNotaFlowsAction` (linhas 95–129).
- **D3/D4** — gate local fail-closed + confirmação `confirmar=true` para produção; volta a homologação livre; no-op sem PATCH. Código: `AlternarAmbienteEmitenteNotaFlowsAction` (linhas 78–96).
- **D5** — `testar`/`PATCH` sem `Idempotency-Key` e sem retry automático (`NotaFlowsRotas` intocado — 13 rotas). Código: `NotaFlowsConfiguracaoFiscalApi::testarCertificado`/`atualizarAmbienteEmitente` (linhas 191–258).
- **D6** — mapeamento 409 `certificado_nao_ativo`, 422 `emitente_nao_encontrado`→`emitente_inconsistente`, 502/503 `sefaz_*`; `200 disponivel!==true` ⇒ `certificado_nao_aprovado`. Código: `NotaFlowsConfiguracaoFiscalException::deErroDoProvedor` (linhas 61–117), `TestarCertificadoNotaFlowsAction` (linha 68–72).
- **D7/D8** — classificação defensiva por tokens exatos (case-insensitive, com precedência), tipos `plataforma`/`venue`/`pre_envio`, texto original preservado. Código: `MotivoGateProducao` (linhas 12–61), `FiscalNoteResource` (linhas 58–60).
- **D9** — auditoria `certificado_testado`/`ambiente_alterado` com before/after e `confirmado`; logs de falha sem corpo/segredo. Código: `TestarCertificadoNotaFlowsAction` (74–85), `AlternarAmbienteEmitenteNotaFlowsAction` (115–126).
- **D10** — bloco estático de pré-requisitos da plataforma em `Fiscal.vue` + runbook.
- **D11** — smoke guardado (`ambiente_proibido`, `confirmacao_ausente`, `gatilho_automatico_ativo`, `notas_pendentes_de_envio`), restaura `homologacao` no `finally` (exit 2 com `restauracao_falhou`). Código: `NotaFlowsSmokeAtivacaoCommand` (linhas 39–177).
- Rotas novas `settings.fiscal.certificado.testar` (POST) e `settings.fiscal.ambiente` (PUT) no grupo `role:owner,general_manager` + `throttle:5,1`; `AlternarAmbienteFiscalRequest` valida `ambiente` e `confirmar` no servidor. Código: `routes/web/operational.php:310–311`, `AlternarAmbienteFiscalRequest`.

## 4. Próximos passos

1. **Decisão humana (Sol) sobre o smoke real** — critério de saída §8 sem evidência (gate humano). Ver pergunta devolvida no fechamento da revisão. Opções: (a) executar o smoke real agora e re-revisar para aprovar; (b) aprovar como `Implementada` adiando o smoke para o go-live (registrando D-3); (c) manter em `Em revisão` até o smoke.
2. Ao aprovar: marcar os checkboxes da §8, preencher a coluna `Evidência` da §11 e atualizar o status da spec (`Planejada` → `Implementada`) e a linha `fase-10` do índice do roadmap (`Em revisão` → `Implementada`).
3. Pendências já registradas e fora do escopo desta revisão (não bloqueiam o código): **D-3** (formato real do `motivo` dos gates — depende do smoke), **D-1/D-2** remanescentes (fase futura), **D-4/D-5/D-6** (monitoramento/runbook).

## 5. Comandos executados (pass/fail)

| Comando | Resultado |
|---|---|
| `git rev-parse HEAD` | `917cab9…` (ok) |
| `git status --short` | vazio (ok) |
| `python3 verificar_spec.py … --nivel grande --testes` | `52 testes nomeados, 0 ausentes` (pass) |
| `vendor/bin/sail artisan route:list --name=settings.fiscal` | 14 rotas, inclui as 2 novas (pass) |
| `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows tests/Unit/NotaFlows` | 934 passed (9539 assertions) (pass) |
| `… --filter='TestarCertificadoNotaFlowsActionTest\|AlternarAmbienteEmitenteNotaFlowsActionTest\|VenueFiscalAtivacaoControllerTest\|NotaFlowsSmokeAtivacaoCommandTest'` | 50 passed (226 assertions) — 15+15+13+7 ≥ mínimos 9/12/9/6 (pass) |
| `… --filter='NotaFlowsConfiguracaoFiscalApiTest\|NotaFlowsContratoPinadoTest\|…\|SincronizarFiscalNoteActionTest'` (demais filtros de aceite) | 109 passed (3191 assertions) (pass) |
| Experimento remoção gate D3 → `test_producao_recusada_sem_certificado_testado` | falha esperada (pass do controle negativo); restaurado |
| Experimento remoção confirmação → `test_producao_exige_confirmacao` | falha esperada; restaurado |
| Experimento remoção `role:` → `test_papeis_sem_permissao_recebem_403` | falha esperada (302≠403); restaurado |
| Experimento remoção restrição `erro`+`producao` → `test_gate_so_em_producao` | falha esperada; restaurado |
| `test -f runbook-ativacao-producao.md` e `grep -c FISCAL_PRODUCAO_HABILITADA` | `ok` / `3` (pass) |
| Smoke real (`notaflows:smoke-ativacao …`) | **não executado — gate humano** (ver seção 6) |

## 6. Fechamento do smoke real (2026-12-30)

Re-revisão em modo de fechamento, escopo mínimo: o critério de saída §8 do smoke real. O smoke foi executado pela Sol em homologação (venue Cardinal `01a29da1-30c8-7232-9e41-cd425a93927f`, driver real), 2026-12-30:

| Passo | Comando | Resultado observado |
|---|---|---|
| Testar certificado | `notaflows:smoke-ativacao <venue> --testar` | **exit 0** · `testar: ok` · `testado_em: 2026-12-30T13:58:27+00:00` (certificado testado contra a SEFAZ de homologação e `testado_em` gravado no provedor) |
| Ida/volta | `notaflows:smoke-ativacao <venue> --ida-volta --confirmo-chave-global-desligada` | **exit 0** · `ambiente_anterior: homologacao` · `ambiente: producao` (PATCH aceito) · `ambiente_final: homologacao` (volta aceita) — **sem emissão de nota** |

Confirmação de `FISCAL_PRODUCAO_HABILITADA` desligada fornecida pelo usuário (NotaFlows); gatilhos do venue em manual (guarda D11 respeitada).

**Veredito final: APROVADO (`Implementada`).** O critério de saída do smoke real está cumprido com evidência executada; não há achados abertos. Estado da spec aplicado: `Planejada` → `Implementada`; linha `fase-10` do índice do roadmap → `Implementada`; checkboxes da §8 marcados e coluna `Evidência` da §11 preenchida.

**Pendências restantes (não bloqueiam — dívidas registradas na §10 da spec):**
- **D-3** — formato real do `motivo` dos gates de produção: não observável no smoke (não houve nota em `erro` em produção); classificação continua defensiva por tokens exatos, degradando para "sem classificação" com `motivo_provedor` preservado.
- **D-1** (edição de dados cadastrais via PATCH) e **D-2** (substituir/revogar/renovar certificado) — remanescentes para fase futura.
- **D-4/D-5/D-6** — ambiente não cacheado; pré-requisitos da plataforma só informados; classificação monitorada no smoke (sem ação nesta fase).
