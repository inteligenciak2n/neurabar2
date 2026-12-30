# fase-3 — progresso da implementação

Plano: [fase-3-configuracao-fiscal-api.md](fase-3-configuracao-fiscal-api.md) · Baseline: `vendor/bin/sail artisan test --compact --filter=NotaFlows` → `Tests: 200 passed (1378 assertions)` · Branch: `fase-3-configuracao-fiscal-api` (épico `1ebb6a04402526078948b583cdc9edcde65437d4`)

## Tarefas
| Tarefa | Estado (pendente/feita) | Comando de aceite | Saída observada |
|---|---|---|---|
| T3.1 — Camada de API fiscal | feita | `vendor/bin/sail artisan test --compact --filter=NotaFlowsConfiguracaoFiscalApiTest` | `Tests: 13 passed (67 assertions)` |
| T3.2 — Migration, model e factory | feita | `--filter="VenueFiscalSettingsMigrationTest\|VenueFiscalSettingsModelTest"` · `--filter=VenueFiscalSettings` · `migrate:status --database=operation_default_1 --path=database/migrations/operational \| rg venue_fiscal_settings` | `Tests: 8 passed (92 assertions)` · `Tests: 16 passed (145 assertions)` (inclui `UpdateVenueFiscalSettingsRequestTest`) · `2026_12_22_100000_create_venue_fiscal_settings_table ... [2] Ran` |
| T3.3 — Validação dos dados fiscais | feita | `vendor/bin/sail artisan test --compact --filter="VenueFiscalSettingsRequest\|VenueFiscalCertificateRequest\|VenueFiscalCscRequest"` | `Tests: 12 passed (84 assertions)` |
| T3.4 — Action de cadastro de emitente (+ série) | feita | `vendor/bin/sail artisan test --compact --filter=CadastrarEmitenteNotaFlowsActionTest` | `Tests: 19 passed (110 assertions)` |
| T3.5 — Action de envio do certificado A1 | feita | `--filter=EnviarCertificadoNotaFlowsActionTest` · `rg -n -- "->store\(\|->storeAs\(\|->move\(\|Storage::" app/Actions/NotaFlows/EnviarCertificadoNotaFlowsAction.php app/Http/Controllers/Settings/VenueFiscalController.php` | `Tests: 11 passed (213 assertions)` · sem saída (exit 1) |
| T3.6 — Action de definição do CSC | feita | `vendor/bin/sail artisan test --compact --filter=DefinirCscNotaFlowsActionTest` | `Tests: 8 passed (159 assertions)` |
| T3.7 — Situação fiscal ao vivo | feita | `vendor/bin/sail artisan test --compact --filter=ConsultarSituacaoFiscalNotaFlowsActionTest` | `Tests: 8 passed (71 assertions)` |
| T3.8 — Controller, rotas e tela Settings fiscal | feita | `--filter="VenueFiscalControllerTest\|NotaFlowsMensagensFiscaisTest"` · `npm run build` · `route:list --name=settings.fiscal` · `rg -n "localStorage\|sessionStorage\|console\." resources/js/Pages/Settings/Fiscal.vue` | `Tests: 17 passed (610 assertions)` · `✓ built in 4.85s` (exit 0) · 6 rotas · sem saída |
| T3.9 — Smoke real das premissas (D14) | feita (código/testes; **smoke manual pendente — gate humano da Sol**) | `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeFiscalCommandTest` | `Tests: 6 passed (47 assertions)`; comando `notaflows:smoke-fiscal` implementado com driver real + Actions; não executado contra homologação/produção (instrução do gate) |
| T3.10 — Guardas transversais | feita | `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` · mutação `->store(` em Action fiscal · `pint --dirty --format agent` | `Tests: 279 passed (2521 assertions)` · mutação: `Tests: 1 failed (6 assertions)`; restaurado: `Tests: 1 passed (6 assertions)` · `{"tool":"pint","result":"passed"}` |

## Desvios aprovados
| # | Trecho do plano | Conflito | Decisão do usuário | Data |
|---|---|---|---|---|
| — | — | Nenhum desvio de contrato identificado | — | — |

## Suíte completa e QA
- `vendor/bin/sail artisan test --compact`: `Tests: 4 skipped, 1362 passed (10008 assertions)`, `Duration: 109.14s`, exit 0 (baseline da fase: `4 skipped, 1255 passed` no fechamento da fase-2; delta `+107 passed`). A primeira execução da suíte completa acusou `SettingsIndexCardsTest` (lista de cards esperada sem o novo card fiscal); teste atualizado e suíte reexecutada até verde.
- `vendor/bin/sail artisan test --compact --filter=NotaFlows`: `Tests: 307 passed (2872 assertions)` (`tests/Feature/NotaFlows` = 279 + `tests/Unit/NotaFlows` = 28).
- `vendor/bin/sail bin pint --dirty --format agent`: `{"tool":"pint","result":"passed"}`.
- `vendor/bin/sail npm run build`: `✓ built in 4.85s`, exit 0.
- `vendor/bin/sail artisan route:list --name=settings.fiscal`: 6 rotas (`edit`, `update`, `emitente`, `certificado`, `csc`, `situacao`).
- `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-3-configuracao-fiscal-api.md --testes`: `68 testes nomeados, 3 ausentes` — os 3 "ausentes" são falsos positivos do script para os padrões wildcard `Classe::*` da tabela de rastreabilidade (linhas 659, 670 e 673): `UpdateVenueFiscalSettingsRequestTest::*` (8 testes), `VenueFiscalControllerTest::*` (14 testes) e `NotaFlowsSmokeFiscalCommandTest::*` (6 testes) existem e passam; `NotaFlowsMensagensFiscaisTest::*` (3 testes) também. Spec não editada por instrução explícita da Sol.
- `rg -n "smoke-fiscal" docs/plans/notaflows | wc -l` → `7`.

## Rastreabilidade (requisito → artefato → teste → saída)
| Requisito | Artefato | Teste | Saída |
|---|---|---|---|
| Camada de API fiscal com principal delegado | `NotaFlowsConfiguracaoFiscalApi` | `NotaFlowsConfiguracaoFiscalApiTest` (13) | `13 passed (67 assertions)` |
| Persistência fiscal operacional sem segredos | migration + `VenueFiscalSettings` + factory + `Venue::fiscalSettings()` | `VenueFiscalSettingsMigrationTest` / `VenueFiscalSettingsModelTest` | `8 passed (92 assertions)` |
| Validação fiscal (UF×IBGE, IE, CEP, CRT) e `$dontFlash` | `UpdateVenueFiscalSettingsRequest`, `CodigoMunicipioDaUf`, `SendVenueFiscalCertificateRequest`, `SetVenueFiscalCscRequest`, `bootstrap/app.php` | `UpdateVenueFiscalSettingsRequestTest` (8), `SendVenueFiscalCertificateRequestTest` (2), `SetVenueFiscalCscRequestTest` (2) | `12 passed (84 assertions)` |
| Emitente idempotente, 409 confirmado por leitura, série/reparo, estado após confirmação | `CadastrarEmitenteNotaFlowsAction` | `CadastrarEmitenteNotaFlowsActionTest` (19) | `19 passed (110 assertions)` |
| Certificado A1 sem persistir/logar PFX/senha | `EnviarCertificadoNotaFlowsAction` | `EnviarCertificadoNotaFlowsActionTest` (11) | `11 passed (213 assertions)` |
| CSC sem persistir/logar código; PUT sem retry | `DefinirCscNotaFlowsAction` | `DefinirCscNotaFlowsActionTest` (8) | `8 passed (159 assertions)` |
| "Pronto para emitir" ao vivo, nunca pronto em erro | `ConsultarSituacaoFiscalNotaFlowsAction` | `ConsultarSituacaoFiscalNotaFlowsActionTest` (8) | `8 passed (71 assertions)` |
| UI/HTTP, gates de papel/módulo, erros por campo, sem vazamento | `VenueFiscalController`, rotas `settings.fiscal.*`, `Fiscal.vue`, `NotaFlowsMensagensFiscais`, traduções `Fiscal.json` | `VenueFiscalControllerTest` (14), `NotaFlowsMensagensFiscaisTest` (3) | `17 passed (610 assertions)` · build ok · 6 rotas |
| Smoke real das premissas D14 | `NotaFlowsSmokeFiscalCommand` | `NotaFlowsSmokeFiscalCommandTest` (6) | `6 passed (47 assertions)`; execução manual contra homologação **pendente (gate humano)** |
| Guardas transversais | `NotaFlowsSegredoPermitidoTest`, `NotaFlowsContratoPinadoTest` | `test_acoes_fiscais_nao_persistem_arquivos`, `test_acoes_fiscais_usam_resolver`, `test_rotas_fiscais_exigem_chave_e_csc_nao` | `14 passed (153 assertions)`; mutação `->store(` derruba o guard |

## Dívidas e observações fora de escopo
- **Smoke manual D14(a–e) pendente (T3.9):** gate humano da Sol — `vendor/bin/sail artisan notaflows:smoke-fiscal <venue> --pfx=<arquivo>` com `NOTA_FLOWS_SMOKE_PFX_SENHA`/`NOTA_FLOWS_SMOKE_CSC` exportadas (em Sail, variáveis dentro do container). Não executado contra homologação/produção e sem arquivo `contracts/README.md` alterado; se o token delegado for recusado, parar e decidir (fase-2: reprovisionar/rotacionar), sem contornar.
- **`verificar_spec.py --testes`:** 3 falsos positivos de wildcard `Classe::*` (acima); a spec não foi editada para preservar a instrução de escopo da Sol. Revisão pode considerar os métodos expandidos por `rg -n "function test_..." tests`.
- Ações fiscais obtêm o principal exclusivamente via `NotaFlowsCredencialResolver::principalDoVenue()`; ações/controller não usam `->store(`, `->storeAs(`, `->move(`, `Storage::`, `$request->all()` nem `Log::` com segredo (guard em `NotaFlowsSegredoPermitidoTest`). O mapeamento D10 está em `NotaFlowsConfiguracaoFiscalException::deErroDoProvedor()`.
- `FakeNotaFlowsClient::multipartRecebido()` foi adicionado para o teste de multipart sem armazenar conteúdo sensível em `requisicoes()` (que continua serializável sem segredo).
- `App\Actions\Settings\UpdateVenueFiscalSettingsAction` centraliza a persistência local dos dados fiscais (chamada pelo controller; `venue_id` vem do tenant, nunca do request).
- `bootstrap/app.php` `$dontFlash` inclui `senha`, `csc_codigo`, `arquivo`; controller nunca reenvia esses campos em `withInput`.
- Migration aplicada no banco local de desenvolvimento (`operation_default_1` e `operation_default_2`) com `migrate --path=database/migrations/operational` para o aceite `migrate:status` (`[2] Ran`); não foi executado `migrate:fresh` fora do banco de teste.
- `SettingsIndexCardsTest` atualizado para incluir o card `settings.fiscal.edit` na página `Settings/Index.vue` (link exigido por T3.8).
- Rotas `settings.fiscal.*` ficam dentro do grupo `settings` (herdam `module:menu` + `role:owner,general_manager`) e reforçam `module:fiscal_note` no grupo interno, conforme D12.
