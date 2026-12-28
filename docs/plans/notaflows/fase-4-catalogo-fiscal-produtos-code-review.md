# fase-4 — Code review da implementação

> Revisão de 2026-12-28 do commit `69e78d46d6d01cb6275e625751007682a7700ba8` contra o [plano](fase-4-catalogo-fiscal-produtos.md).
> Baseline: `1e558d44be8cc390f8a7d714a89e92c90a1efdff` (`epico/notaflows`). Diff revisado: `1e558d4..69e78d4` (63 arquivos, +6585/−12).

## 1. Resumo

**Veredito: aderente** — zero achados; todos os critérios de saída com evidência executada. Aprovação.

Contagens reais executadas nesta revisão (Sail, ambiente de desenvolvimento):

| Suite | Comando | Resultado |
|---|---|---|
| T4.1 | `--filter='CatalogoFiscalMigrationTest\|CatalogoFiscalModelTest'` | **9 passed (104 assertions)** |
| T4.2 | `--filter='CatalogoFiscalRegrasTest\|CatalogoFiscalRequestsTest'` | **10 passed (44 assertions)** |
| T4.3 | `--filter=CatalogoFiscalResolverTest` | **10 passed (50 assertions)** |
| T4.4 | `--filter=TributacaoItemMontadorTest` | **9 passed (60 assertions)** |
| T4.5 | `--filter='MontarSnapshotFiscalItemActionTest\|OrderItemSnapshotFiscalTest'` | **15 passed (65 assertions)** (14 nomeados + 1 `quantidade < 1`) |
| T4.6 | `--filter=ConsultarPendenciasCatalogoFiscalActionTest` | **7 passed (27 assertions)** |
| T4.7 | `--filter='AtualizarPadroesCatalogoFiscalActionTest\|AtualizarDadosFiscaisProdutoActionTest\|AtualizarDadosFiscaisComboActionTest\|AtualizarDadosFiscaisEmLoteActionTest'` | **10 passed (74 assertions)** |
| T4.8 | `--filter='CatalogoFiscalControllerTest\|FiscalCatalogTraducoesTest'` | **16 passed (448 assertions)** |
| T4.9 | `--filter='CatalogoFiscalPontaAPontaTest\|CatalogoFiscalGuardasTest'` | **8 passed (184 assertions)** |
| Regressão | `artisan test --compact tests/Feature/NotaFlows` | **470 passed (4246 assertions)** |

- Total de testes novos da fase: **94** (9+10+10+9+15+7+10+16+8), todos verdes.
- `route:list --name=settings.fiscal.catalogo` → **5 rotas** (index, padroes, produtos.update, combos.update, lote).
- `npm run build` → **exit 0** (`✓ built in 4.96s`).
- `bin pint --test --format agent` nos 51 arquivos PHP da fase → **passed**. (O `pint --test` global ainda acusa arquivos pré-existentes fora da fase — `bootstrap/providers.php`, `AssignTicketAction`, migrations `saas/2026_07_18_*`, etc. — nenhum tocado pela fase-4.)
- Migrations `2026_12_29_100000..100300` aplicadas em `operation_default_1` e `operation_default_2` (`[3] Ran` nos dois pools).
- `docs/plans/notaflows/contracts` **inalterado** (`git diff --stat` vazio); nenhuma referência a `/v1/produtos` ou `/v1/clientes` nos arquivos de `app/` da fase.
- `verificar_spec.py --nivel grande` → `9 tarefas, 0 erros, 0 avisos`.
- `verificar_spec.py --testes` → `156 testes nomeados, 1 ausentes` = **falso positivo** da linha 689 (a célula "Teste" contém o comando de aceite `python3 .../verificar_spec.py`, não um nome de teste). Auditado: todos os 156 testes nomeados reais existem em `tests/`.

**Limitações da revisão:** não houve smoke real contra o provedor (fora de escopo da fase — D-4 da spec é pendência da fase-5, via `POST /v1/tributacao/simulacoes`). O isolamento de `products` entre venues por conexão (não por scope) segue provado apenas para `combos` (`TenantScope`) e pelos testes de tenant existentes (D-7 da spec, revisar na fase-5). A tela `FiscalCatalog.vue` foi validada por build + testes de controller, não por inspeção visual em navegador.

## 2. Achados

Nenhum. Zero `Crítica`/`Alta`/`Média`/`Baixa`.

## 3. Pontos conformes

- **D1/D2 — colunas nullable + defaults por venue:** 4 migrations idempotentes com `down()` real (dropColumn só das colunas adicionadas); defaults `cfop_padrao 5102`, `unidade_padrao UN`, `origem_padrao 0`, `csosn_padrao 102`, `perfil_tributario_padrao padrao`, `ncm_padrao` nulo. `CatalogoFiscalMigrationTest` (5 testes) verde.
- **D9 — campos fiscais fora de `$fillable`:** `Product`/`Combo`/`OrderItem` não incluem as colunas fiscais em `$fillable`; `casts()` adiciona `origem => integer`, `perfil_tributario => PerfilTributario::class`, `fiscal_snapshot => array`. Guarda de requests do cardápio por reflexão (`CatalogoFiscalGuardasTest::test_requests_do_cardapio_nao_aceitam_campos_fiscais`).
- **D3/D4/D5 — regras + matriz fechada:** `CatalogoFiscalRegras` é a fonte única (NCM 8 dígitos ≠ zeros, CFOP `^5[0-9]{3}$`, unidade 1–6, origem 0–8, CSOSN ∈ {102,103,300,400}, GTIN com dígito GS1). `TributacaoItemMontador` implementa exatamente a tabela D4 (CRT 1 com `icms{origem,csosn}` + `pis/cofins cst 49/04`; CRT 3 `{origem:"delegada"}` + `informada` quando origem≠0 ou monofásico); saída validada contra o schema `Tributacao` pinado (`test_saida_valida_no_schema_tributacao_do_contrato_pinado`).
- **D7 — fail-closed:** `CatalogoFiscalResolver` agrega **todas** as pendências em uma exceção (`catalogo_fiscal_incompleto`), `crt` ausente vira pendência, valor inválido cai para o padrão (nunca corrige silenciosamente). `MontarSnapshotFiscalItemAction::executeParaTodos` é tudo-ou-nada.
- **D6 — snapshot imutável:** `OrderItem::gravarSnapshotFiscal` lança `SnapshotFiscalJaGravadoException` sem `$substituir`; `paraItemEmissao` recusa `versao ≠ 1` e `quantidade < 1`; valores monetários com `bcadd` escala 4 (nunca `float`).
- **D8/D10 — adicionais somam no item; código/descrição:** `SnapshotFiscalItem::valorUnitarioComAdicionais` (bcadd, escala 4); `codigo` = UUID do produto/combo; descrição ` - {variação}` truncada em 120 com `mb_substr`, sem `\n`.
- **D11 — pendências:** `ConsultarPendenciasCatalogoFiscalAction` percorre apenas `active=true` (produto e combo), sem cache.
- **D13/D14 — auditoria + lote atômico:** 4 Actions de escrita com allow-list nominal e `AuditLogger::record`; lote em `DB::connection(<operacional>)->transaction(...)`.
- **D12 — UI:** `VenueFiscalCatalogController` (props nominais, sem `toArray()` do model), 5 rotas no grupo `settings.fiscal.` sob `module:fiscal_note` + `role:owner,general_manager`, `Fiscal.vue` ganha checklist "Catalog fiscal" com contagem; traduções en/es/pt com chaves idênticas.
- **RD15:** guarda `test_catalogo_nao_chama_cadastros_produtos_nem_clientes_da_notaflows` + contrato pinado intacto.

## 4. Experimentos de remoção (protocolo §12.3)

Executados de forma descartável (edição → teste → `git checkout`); **todos os 6 fizeram o teste falhar** e foram revertidos (árvore limpa ao final):

| # | Proteção removida | Teste que falhou |
|---|---|---|
| 1 | `'ncm'` em `Product::$fillable` | `CatalogoFiscalModelTest::test_produto_ignora_campos_fiscais_em_mass_assignment` |
| 2 | `forceFill` → `update($dados)` na Action do produto | `AtualizarDadosFiscaisProdutoActionTest::test_grava_os_sete_campos_e_audita` |
| 3 | lote em `DB::transaction()` (conexão `saas`) | `AtualizarDadosFiscaisEmLoteActionTest::test_lote_e_atomico_em_falha` |
| 4 | remover exceção de `gravarSnapshotFiscal` | `OrderItemSnapshotFiscalTest::test_segunda_gravacao_sem_substituir_lanca` |
| 5 | aceitar CSOSN `500` na matriz | `TributacaoItemMontadorTest::test_crt_1_com_csosn_fora_da_matriz_falha` |
| 6 | remover `module:fiscal_note` da rota do catálogo | `CatalogoFiscalControllerTest::test_rotas_do_catalogo_estao_no_grupo_protegido` |

## 5. Próximos passos

- Fase aprovada; seguir para a fase-5 (emissão NFC-e), que consome `MontarSnapshotFiscalItemAction` + `OrderItem::gravarSnapshotFiscal` e fecha D-4/D-6 (smoke do gate G2).
- D-1/D-2/D-3/D-5/D-7 permanecem como dívidas registradas na spec (§10), com dono/fase indicados.

## 6. Validação das correções

N/A — primeira revisão, sem achados a reavaliar.
