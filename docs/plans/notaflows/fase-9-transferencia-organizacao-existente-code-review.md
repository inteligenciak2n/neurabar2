# fase-9 — Code review da implementação

> Revisão de 2026-12-28 do commit `1d4ab83939001ce851a09cfea05943b02bfbcb2b` contra o [plano](fase-9-transferencia-organizacao-existente.md). Baseline do épico: `1fb1ae365dc7beb340d5c0a9aea99d52e37ee49d` (confirmado com `git rev-parse epico/notaflows`).

## 1. Resumo

- **Qualidade automática (executada nesta revisão):** suíte completa `Tests: 4 skipped, 1464 passed (10727 assertions)`, exit 0, 110.40 s. Subconjunto NotaFlows `Tests: 409 passed (3591 assertions)`, 36.25 s. `bin pint --dirty` → `passed`.
- **Veredito:** **aderente** — todos os critérios automatizáveis com evidência executada; nenhum achado de código. **Pendência única (decisão humana):** D-4 — smoke real com par de dois representantes (evidência humana externa, premissa do roadmap §10). A fase **não** é marcada `Implementada` sem essa decisão.
- **Limitações da revisão:** (1) smoke real (D-4) não reproduzível contra o ambiente atual (precisa de dois representantes de homologação); (2) experimentos de remoção do protocolo (§12.3 a–g) **não executados** por restrição da orquestração ("não altere código") — os controles negativos declarados estão codificados como testes verdes (ver seção 3); (3) `npm run lint` continua com 11 erros **pré-existentes** em arquivos fora da fase (`Show.vue` do NotaFlows: 0 erros) — não é regressão.

## 2. Achados

Nenhum achado de código. Especificamente verificado por leitura + teste verde:

| Verificação | Resultado |
|---|---|
| `solicitar()` envia somente `documento` + `escopos` (sem `webhook_url`) | conforme (§4.3/D6); teste `test_solicitar_envia_somente_documento_e_escopos_com_chave` e `test_corpo_do_post_nao_tem_webhook_url` verdes |
| `segredo_assinatura` descartado | conforme; só em docblock, nunca no retorno/log |
| Ordem de locks vinculo→transferencia; `Acompanhar` solta o lock antes de `Retomar`/`Iniciar` | conforme (`Iniciar` block(5)/`finally release`; `Acompanhar` `release()` antes de `retomarForaDoLock`); sem `forceRelease` em `app/` |
| Sem ciclo de dependência `Provisionar`↔`Retomar` | conforme: `Retomar::__construct(NotaFlowsOrganizacoesApi)` e resolve `Provisionar` lazy via `app()` |
| Migration exata da seção 4.1 (sem coluna de segredo/`webhook_url`; `unique(venue_aberta_id)`, `unique(transferencia_uuid)`, `unique(venue_id,documento,tentativa)`, `index(estado,proxima_consulta_em)`) | conforme; migration **nova**, antiga não editada |
| `contract_version` permanece `2.0.0`; teste de versão por arquivo (`v1.yaml` 2.0.0 / `v1-revendedor.yaml` 2.1.0) | conforme decisão humana (opção A); `README.md` documenta as duas versões |
| Config `dominios_email_representante` e `transferencia.*` exatas (§4.3) | conforme |
| Enum com `final()` excluindo `Concluida` e `deProvedor` fail-closed | conforme |

## 3. Pontos conformes (com evidência executada)

- **Rastreabilidade:** `verificar_spec.py --nivel grande --testes` → `60 testes nomeados, 0 ausentes`.
- **Critério 1 (YAML/hashes):** `cd contracts && sha256sum -c SHA256SUMS` → `v1.yaml: OK`, `v1-revendedor.yaml: OK`; `grep -c "/v1/transferencias" v1-revendedor.yaml` → `6` (≥3).
- **Critério 2 (chave + sem webhook_url):** testes `test_transferencias_exige_chave`, `test_corpo_do_post_nao_tem_webhook_url`, `test_solicitar_envia_somente_documento_e_escopos_com_chave` verdes (dentro de 409 passed).
- **Critério 3 (migrations/unicidade):** `NotaFlowsTransferenciaMigrationTest` + `ModelTest` + `EstadoTest` verdes; `migrate:status --database=saas --path=database/migrations/saas` → 2 migrations `2026_12_28_*` `Ran`.
- **Critério 4 (409 dispara e informa):** `GatilhoTransferenciaProvisionamentoTest` + `IniciarTransferenciaNotaFlowsActionTest` verdes (≥20).
- **Critério 5 (polling/backoff/lote/lock/agendamento):** `AcompanharTransferenciaNotaFlowsActionTest` + `NotaFlowsTransferenciasAcompanharCommandTest` verdes (≥20); `schedule:list` → 1 linha `*/5 * * * * php artisan notaflows:transferencias:acompanhar`; comando sem pedidos → exit 0.
- **Critério 6 (retomada/credencial própria):** `RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest` + `FluxoTransferenciaPontaAPontaTest` verdes (≥13).
- **Critério 7 (varejo/cota/ja_vinculada/ja_solicitada):** filtros correspondentes verdes (4 casos).
- **Critério 8 (vinculo_sem_escopo + e-mail RD20):** `EmailTitularVenueNotaFlowsTest` + `ProvisionarOrganizacaoNotaFlowsActionTest` verdes (≥8 novos); chave legada preservada.
- **Critério 9 (backoffice sem dado sensível + SuperAdmin):** `VenueNotaFlowsTransferenciaControllerTest` + `VenueNotaFlowsControllerTest` verdes; `route:list --name=notaflows.transferencia.verificar` → 1 rota POST.
- **Critério 9b (controle negativo):** os controles declarados estão codificados como testes verdes (`test_provisionar_com_pedido_aberto_nao_chama_o_provedor`, `test_venue_aberta_id_e_unico`, `test_ambiguidade_nao_vincula`, `test_corpo_do_post_nao_tem_webhook_url`, `test_retomada_ocorre_fora_do_lock_de_transferencia`, `test_chave_da_organizacao_inalterada_para_vinculos_existentes`, `test_agendamento_registrado`). Os experimentos de **remoção** (§12.3) não foram executados (não alterar código) — ver limitações.
- **Critério 10 (documentação):** `grep -n "fase-9" contracts/README.md` → 1 linha; `.env.example` contém `NOTA_FLOWS_DOMINIOS_EMAIL_REPRESENTANTE=`.
- **Critério 11 (suíte completa + QA):** suíte completa verde (1464 passed, +102 sobre a fase-3); `pint --dirty` → `passed`.
- **Critério 12 (smoke real):** `grep -n "evidência humana" progress` → presente (linhas 16/46/56/96); **evidência humana ausente** — pendência D-4 declarada, **não marcada por inferência** (decisão humana pendente).

## 4. Próximos passos

1. **Decisão humana sobre D-4** (ver seção 5 do contrato de retorno): aprovar com pendência registrada / aguardar o par de teste / pausar.
2. Na aprovação (opção 1), `venus` marca os checkboxes da seção 8, preenche a coluna `Evidência` da seção 11, ajusta `Status: Implementada` no cabeçalho da spec e a linha da fase-9 no índice do roadmap (hoje `Em revisão`; o cabeçalho da spec ainda diz `Planejada` porque o Marte foi instruído a não editá-lo — correção é papel desta revisão).

## 5. Validação das correções

Não aplicável (não houve re-revisão; nenhum achado de código a corrigir).

## 6. Comandos executados (nesta revisão)

| Comando | Resultado |
|---|---|
| `git rev-parse epico/notaflows` / `fase-9-...` / `HEAD` | `1fb1ae3` / `1d4ab83` / `1d4ab83` (worktree limpo) |
| `verificar_spec.py ... --nivel grande --testes` | 60 testes, 0 ausentes — **pass** |
| `sha256sum -c SHA256SUMS` (em `contracts/`) | 2× OK — **pass** |
| `grep -c "/v1/transferencias" v1-revendedor.yaml` | 6 — **pass** |
| `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` | 409 passed (3591 assertions) — **pass** |
| `vendor/bin/sail artisan test --compact` | 4 skipped, 1464 passed (10727 assertions) — **pass** |
| `vendor/bin/sail bin pint --dirty --format agent` | passed — **pass** |
| `vendor/bin/sail artisan schedule:list \| grep notaflows:transferencias:acompanhar` | 1 linha `*/5 * * * *` — **pass** |
| `vendor/bin/sail artisan notaflows:transferencias:acompanhar` | exit 0 — **pass** |
| `vendor/bin/sail artisan route:list --name=notaflows.transferencia.verificar` | 1 rota POST — **pass** |
| `vendor/bin/sail artisan migrate:status --database=saas --path=database/migrations/saas` | 2 migrations `2026_12_28_*` `Ran` — **pass** |
| `grep -n "evidência humana" ...-progress.md` | presente — **pass** (evidência humana em si: **pendente**) |

## 7. Decisão humana e veredito final (2026-12-28)

- **Pergunta devolvida à Sol:** como tratar a pendência D-4 (smoke real com par de dois representantes) — (1) aprovar com pendência registrada; (2) aguardar o par de teste; (3) pausar.
- **Decisão registrada:** **opção 1 — "Aprovar com pendência D-4 registrada".**
- **Veredito final:** **Aprovada** (`Implementada`) com a pendência **D-4** declarada e com dono (Operação Neurabar + NotaFlows). Nenhum achado de código; todos os critérios automatizáveis evidenciados (60 testes nomeados presentes, suíte completa 4 skipped/1464 passed). O critério "Smoke real (premissa externa)" permanece **desmarcado** e nunca é dado como cumprido por inferência; o roteiro de execução continua no progress file.
- **Estado aplicado:** spec → `Status: Implementada` + checkboxes da seção 8 marcados (exceto smoke) + coluna `Evidência` da seção 11 preenchida; índice do roadmap §11 → `fase-9 … Implementada`; seção 10 → D-4 atualizada como pendência aprovada com dono.
