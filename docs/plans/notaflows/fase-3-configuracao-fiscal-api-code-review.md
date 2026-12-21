# fase-3 — Code review da implementação

> Revisão de 2026-12-21 do commit `9b58717c44c7ba5f0b72d15575d97d64a792242f` contra o [plano](fase-3-configuracao-fiscal-api.md) (baseline do épico `1ebb6a04402526078948b583cdc9edcde65437d4`).

## 1. Resumo

Veredito: **aderente** — a implementação atende ao plano em contrato, fail-closed, segurança e cobertura; **zero achados** de severidade Crítica/Alta/Média/Baixa no código e nos testes.

- Suíte completa: `4 skipped, 1362 passed (10008 assertions)`, exit 0 (baseline fase-2: `4 skipped, 1255 passed`; delta `+107 passed`).
- `tests/Feature/NotaFlows` (guarda + contrato + fase): `279 passed (2521 assertions)`.
- Critérios de saída 1–7, 10 e 11 com evidência executada (contagens na seção 3).
- `pint` sem pendências; `npm run build` sem erro; 6 rotas `settings.fiscal.*`.

**Limitações da revisão (não reproduzido):**
- O smoke manual D14(a–e) (`notaflows:smoke-fiscal`) **não foi executado contra homologação** — é o gate humano da Sol (primeiro uso real do token delegado e formato das respostas). Os critérios de saída 8, 9 e 12 dependem dessa execução real e ficam **aguardando o gate humano**; registrado como pendência de gate, **não** como reprovação.
- Experimentos de remoção em arquivos-fonte não foram re-executados nesta revisão (instrução da Sol de não alterar código); a evidência de mutação do guard `->store(` já está registrada no [progress](fase-3-configuracao-fiscal-api-progress.md) (mutação → `1 failed`; restaurado → `1 passed`). Os guardas possuem controles negativos internos (ex.: `test_guard_de_arquivos_fiscais_reprova_store_e_log_sensivel`, `test_guard_de_resolver_reprova_principal_manual`) que provam a sensibilidade do detector sem mutar o fonte.

## 2. Achados

Nenhum. Os 3 "ausentes" do `verificar_spec.py --testes` são falsos positivos de padrão `Classe::*` (linhas 659, 670 e 673 da spec): os métodos existem e passam — `UpdateVenueFiscalSettingsRequestTest` (8), `VenueFiscalControllerTest` (14), `NotaFlowsSmokeFiscalCommandTest` (6); `NotaFlowsMensagensFiscaisTest` (3) idem.

| # | Severidade | Tarefa | Arquivo:linha | Achado | Evidência | Ação sugerida |
|---|---|---|---|---|---|---|
| — | — | — | — | — | — | — |

Observação não bloqueante (não é achado): em `EnviarCertificadoNotaFlowsAction::confirmarCertificadoAtivo`, se `Venue.tax_id` fosse vazio o laço aceitaria o primeiro certificado ativo sem conferir CNPJ; o caminho é inalcançável porque o cadastro de emitente (pré-requisito de `emitente_referencia`) já exige CNPJ válido (`venue_sem_cnpj_valido`). Sem risco observável.

## 3. Pontos conformes

- **Critério 1 — Serviço + Actions:** `--filter="NotaFlowsConfiguracaoFiscalApiTest|CadastrarEmitenteNotaFlowsActionTest|EnviarCertificadoNotaFlowsActionTest|DefinirCscNotaFlowsActionTest|ConsultarSituacaoFiscalNotaFlowsActionTest"` → `59 passed (620 assertions)` (mín. 49).
- **Critério 2 — Persistência fiscal:** `--filter=VenueFiscalSettings` → `16 passed (145 assertions)` (mín. 5); migration com `down()` real, sem coluna secreta, `venue_id` unique.
- **Critério 3 — UI/HTTP:** `--filter="VenueFiscalControllerTest|NotaFlowsMensagensFiscaisTest|VenueFiscalSettingsRequest|VenueFiscalCertificateRequest|VenueFiscalCscRequest"` → `29 passed (694 assertions)` (mín. 26).
- **Critério 4 — Controle negativo de segredo:** `--filter="test_pfx_e_senha_nao_aparecem|test_codigo_csc_nao_aparece|test_segredos_nao_vazam|test_acoes_fiscais_nao_persistem_arquivos"` → `4 passed (541 assertions)`.
- **Critério 5 — Contrato e guardas:** `--compact tests/Feature/NotaFlows` → `279 passed (2521 assertions)`.
- **Critério 6 — Frontend:** `npm run build` → `✓ built`, exit 0.
- **Critério 7 — Rotas:** `route:list --name=settings.fiscal` → 6 rotas (`edit`, `update`, `emitente`, `certificado`, `csc`, `situacao`).
- **Critério 10 — Formatação:** `pint --dirty --format agent` → `{"tool":"pint","result":"passed"}`.
- **Critério 11 — Suíte completa:** `4 skipped, 1362 passed (10008 assertions)`, exit 0.
- **T3.9 (código/testes):** `--filter=NotaFlowsSmokeFiscalCommandTest` → `6 passed (47 assertions)`; comando recusa produção, usa driver real + Actions, senha/CSC só por variável de ambiente, sem vazar segredo.
- **Conformidade estrutural:** `rg -- "->store\(|->storeAs\(|->move\(|Storage::"` em `EnviarCertificadoNotaFlowsAction.php` e `VenueFiscalController.php` → sem saída; `rg "localStorage|sessionStorage|console\."` em `Fiscal.vue` → sem saída; `rg "smoke-fiscal" docs/plans/notaflows` → 10 ocorrências.
- **Segurança:** actions obtêm principal só por `NotaFlowsCredencialResolver::principalDoVenue()` (guard `test_acoes_fiscais_usam_resolver`); recusa principal revendedor (`principal_invalido`); PFX/senha/CSC nunca em log/audit/banco/storage/sessão (`$dontFlash` com `senha`/`csc_codigo`/`arquivo`); 409 natural confirmado por leitura (D5); lock por venue com liberação só se adquirido; `PUT .../csc` sem Idempotency-Key (contrato pinado conferido).

## 4. Próximos passos

1. **Gate humano (Sol):** executar `vendor/bin/sail artisan notaflows:smoke-fiscal <venue-homologacao> --pfx=<arquivo>` com `NOTA_FLOWS_SMOKE_PFX_SENHA`/`NOTA_FLOWS_SMOKE_CSC` exportadas; esperar exit 0 e `pronto: sim`, sem divergências D14(a–e). Divergência ⇒ reabrir a spec (D14).
2. Ao fechar o smoke, marcar os critérios de saída 8, 9 e 12 e registrar o resultado na spec e em `contracts/README.md`.

## 5. Validação das correções

Não aplicável — nenhum achado a corrigir nesta rodada.
