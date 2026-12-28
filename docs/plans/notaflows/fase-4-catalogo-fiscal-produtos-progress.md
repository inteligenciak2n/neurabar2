# fase-4 — progresso da implementação

Plano: [fase-4-catalogo-fiscal-produtos.md](fase-4-catalogo-fiscal-produtos.md) · Baseline: árvore limpa no commit `a39ee99` (branch `fase-4-catalogo-fiscal-produtos`, épico `1e558d4`); referência da suíte NotaFlows da fase-3: `Tests: 307 passed` · Branch/commit: `fase-4-catalogo-fiscal-produtos` (sem commit)

## Tarefas
| Tarefa | Estado (pendente/feita) | Comando de aceite | Saída observada |
|---|---|---|---|
| T4.1 — Migrations, enum, models e proteção contra mass assignment | feita | `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalMigrationTest\|CatalogoFiscalModelTest'` · `migrate --database=operation_default_{1,2} --path=database/migrations/operational` · `migrate:status --database=operation_default_1 --path=database/migrations/operational \| rg 2026_12_29` | `Tests: 9 passed (104 assertions)` · 4 migrations `DONE` em ambos os bancos · 4 linhas `2026_12_29_* [3] Ran` |
| T4.2 — Regras de validação e Form Requests do catálogo fiscal | feita | `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalRegrasTest\|CatalogoFiscalRequestsTest'` | `Tests: 10 passed (44 assertions)` |
| T4.3 — Resolver de dados fiscais (herança item → padrão do venue) | feita | `vendor/bin/sail artisan test --compact --filter=CatalogoFiscalResolverTest` | `Tests: 10 passed (50 assertions)` |
| T4.4 — Montador de tributação (matriz D4) | feita | `vendor/bin/sail artisan test --compact --filter=TributacaoItemMontadorTest` | `Tests: 9 passed (60 assertions)` |
| T4.5 — Snapshot fiscal do item (contrato para a fase-5) | feita | `vendor/bin/sail artisan test --compact --filter='MontarSnapshotFiscalItemActionTest\|OrderItemSnapshotFiscalTest'` | `Tests: 15 passed (65 assertions)` (14 testes nomeados + 1 extra de `quantidade < 1`) |
| T4.6 — Pendências do catálogo fiscal | feita | `vendor/bin/sail artisan test --compact --filter=ConsultarPendenciasCatalogoFiscalActionTest` | `Tests: 7 passed (27 assertions)` |
| T4.7 — Actions de edição do catálogo fiscal (padrões, item, combo, lote) | feita | `vendor/bin/sail artisan test --compact --filter='AtualizarPadroesCatalogoFiscalActionTest\|AtualizarDadosFiscaisProdutoActionTest\|AtualizarDadosFiscaisComboActionTest\|AtualizarDadosFiscaisEmLoteActionTest'` | `Tests: 10 passed (74 assertions)` |
| T4.8 — Controller, rotas e tela `FiscalCatalog.vue` | feita | `--filter='CatalogoFiscalControllerTest\|FiscalCatalogTraducoesTest'` · `route:list --name=settings.fiscal.catalogo` · `npm run build` · `pint --dirty --format agent` | `Tests: 16 passed (448 assertions)` · 5 rotas · `✓ built in 5.28s` (execução final; exit 0) · `{"tool":"pint","result":"passed"}` |
| T4.9 — Guardas transversais e teste de ponta a ponta | feita | `--filter='CatalogoFiscalPontaAPontaTest\|CatalogoFiscalGuardasTest'` · `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` | `Tests: 8 passed (184 assertions)` · `Tests: 470 passed (4246 assertions)` |

## Desvios aprovados
| # | Trecho do plano | Conflito | Decisão do usuário | Data |
|---|---|---|---|---|
| — | — | Nenhum desvio de contrato identificado | — | — |

## Observações de implementação
- `NotaFlowsSegredoPermitidoTest::acoesFiscais()` passou a selecionar por nome explícito as 4 ações fiscais de configuração da fase-3 que falam com o provedor (`CadastrarEmitenteNotaFlowsAction`, `EnviarCertificadoNotaFlowsAction`, `DefinirCscNotaFlowsAction`, `ConsultarSituacaoFiscalNotaFlowsAction`). O regex anterior (`/Fiscal|Certificado|Csc|Emitente/`) passou a casar também as ações locais do catálogo (`MontarSnapshotFiscalItemAction`, `ConsultarPendenciasCatalogoFiscalAction`, `AtualizarPadroesCatalogoFiscalAction`), que por definição não usam credencial do provedor. As asserções do guarda (4 ações, uso de `NotaFlowsCredencialResolver`/`principalDoVenue`, sem persistência de arquivo/segredo) foram preservadas.
- Existem factories duplicadas para `Product`/`Combo` em `database/factories/` e `database/factories/Menu/`; o estado `comDadosFiscais()` foi adicionado nos dois locais (os models resolvem a factory de `Database\Factories\Menu\*`), conforme D1/T4.1.
- `CatalogoFiscalMigrationTest` troca temporariamente a conexão padrão do `Schema` para `operation_default_1` ao chamar `$migration->up()/down()` diretamente (os arquivos operacionais não fixam `$connection`, para continuarem migráveis nos dois pools).
- `CatalogoFiscalResolver` resolve `csosn` somente no CRT 1/CRT ausente (CRT 3 ignora CSOSN, D4); no snapshot `csosn` é sempre `null` no CRT 3.
- `ConsultarPendenciasCatalogoFiscalAction::venue` lista `crt` (quando ausente/inválido) e defaults obrigatórios ausentes/inválidos (`cfop`, `unidade`, `origem`, `perfil_tributario`, e `csosn` só no CRT 1); com `$padroes = null` lista `crt`,`cfop`,`unidade`,`origem`,`perfil_tributario`.
- `verificar_spec.py --testes`: `156 testes nomeados, 1 ausentes` — o único "ausente" é falso positivo da linha 689 da rastreabilidade (`python3 .../verificar_spec.py`, comando de aceite, não um teste). A spec não foi editada (instrução da Sol).
- `verificar_spec.py --nivel grande`: `9 tarefas, 0 erros, 0 avisos`.

## Suíte completa e QA
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows`: `Tests: 470 passed (4246 assertions)`, exit 0.
- `vendor/bin/sail artisan test --compact`: `Tests: 4 skipped, 1558 passed (11789 assertions)`, `Duration: 168.48s`, exit 0 (4 skips pré-existentes; 94 testes novos verdes; sem regressão de fase-1/2/3/9, Menu e demais).
- `vendor/bin/sail bin pint --dirty --format agent`: `{"tool":"pint","result":"passed"}`.
- `vendor/bin/sail npm run build`: `✓ built in 13.66s` na primeira execução e `✓ built in 5.28s` (execução final após remover variável não usada no Vue), exit 0.
- `vendor/bin/sail artisan route:list --name=settings.fiscal.catalogo`: 5 rotas (`index`, `padroes`, `produtos.update`, `combos.update`, `lote`).
- `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-4-catalogo-fiscal-produtos.md --testes`: `156 testes nomeados, 1 ausentes` (falso positivo da linha 689 — comando de aceite do índice).
- `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-4-catalogo-fiscal-produtos.md --nivel grande`: `9 tarefas, 0 erros, 0 avisos`.
- `git diff --stat docs/plans/notaflows/contracts`: vazio (contratos pinados intactos).
- Migrations novas aplicadas nos bancos locais de desenvolvimento (`operation_default_1` e `operation_default_2`) via `migrate --path=database/migrations/operational`; nenhum `migrate:fresh` fora do banco de teste.

## Rastreabilidade (requisito → artefato → teste → saída)
| Requisito | Artefato | Teste | Saída |
|---|---|---|---|
| Colunas fiscais em produtos/combos, padrões no venue e snapshot no item | 4 migrations operacionais novas + `PerfilTributario` | `CatalogoFiscalMigrationTest` (5) | `Tests: 9 passed (104 assertions)` (com `CatalogoFiscalModelTest`) |
| Sem mass assignment / cardápio não altera dados fiscais | `Product`, `Combo`, `OrderItem`, `VenueFiscalSettings` | `CatalogoFiscalModelTest` (4) | idem |
| Regras de formato e requests | `CatalogoFiscalRegras`, 3 Form Requests | `CatalogoFiscalRegrasTest` (6) + `CatalogoFiscalRequestsTest` (4) | `Tests: 10 passed (44 assertions)` |
| Resolver herança item → padrão + fail-closed completo | `CatalogoFiscalResolver`, `DadosFiscaisItem`, `CatalogoFiscalIncompletoException` | `CatalogoFiscalResolverTest` (10) | `Tests: 10 passed (50 assertions)` |
| Matriz D4 + schema pinado | `TributacaoItemMontador` | `TributacaoItemMontadorTest` (9) | `Tests: 9 passed (60 assertions)` |
| Snapshot v1, tudo-ou-nada, adicionais, imutabilidade | `MontarSnapshotFiscalItemAction`, `SnapshotFiscalItem`, `OrderItem::gravarSnapshotFiscal`, `SnapshotFiscalJaGravadoException` | `MontarSnapshotFiscalItemActionTest` (11) + `OrderItemSnapshotFiscalTest` (4) | `Tests: 15 passed (65 assertions)` |
| Pendências (ativos, combos, padrões, sem cache) | `ConsultarPendenciasCatalogoFiscalAction` | `ConsultarPendenciasCatalogoFiscalActionTest` (7) | `Tests: 7 passed (27 assertions)` |
| Edição com allow-list, auditoria e lote atômico | `AtualizarPadroesCatalogoFiscalAction`, `AtualizarDadosFiscaisProdutoAction`, `AtualizarDadosFiscaisComboAction`, `AtualizarDadosFiscaisEmLoteAction` | 4 classes de teste (10) | `Tests: 10 passed (74 assertions)` |
| Controller, rotas protegidas, tela e traduções | `VenueFiscalCatalogController`, `VenueFiscalController::edit`, `FiscalCatalog.vue`, `Fiscal.vue`, `FiscalCatalog.json` | `CatalogoFiscalControllerTest` (15) + `FiscalCatalogTraducoesTest` (1) | `Tests: 16 passed (448 assertions)` · build exit 0 · 5 rotas |
| Ponta a ponta catálogo → `itens[]` fake + guardas | testes de integração | `CatalogoFiscalPontaAPontaTest` (5) + `CatalogoFiscalGuardasTest` (3) | `Tests: 8 passed (184 assertions)` · `tests/Feature/NotaFlows`: `470 passed` |

## Dívidas e observações fora de escopo
- D-1..D-7 da spec permanecem como registradas (CSOSN 101/500 e CST ICMS CRT 3 fora do MLP; `informada.icms.origem` e `cst=04` em `informada` a validar no smoke da fase-5; `substituir=true` decidido pela fase-5).
- `ConsultarPendenciasCatalogoFiscalAction` segue o desenho da fase-4 (sem filtro por venue em `products`, cujo isolamento é por conexão); o controller filtra produtos do venue via `category.menu.venue_id` e o combo pelo `TenantScope`/`venue_id`.
- Índice do roadmap atualizado: `fase-4` → `Em revisão` (demais fases intocadas). Status da spec permaneceu `Planejada` por instrução explícita da Sol ("não editar a spec").
