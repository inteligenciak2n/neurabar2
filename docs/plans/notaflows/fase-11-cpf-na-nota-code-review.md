# fase-11 — Code review da implementação

> Revisão de 2026-12-30 do commit `580f9cc3a3ecbca2e1f8a7dff1a4707ac3733732` contra o [plano](fase-11-cpf-na-nota.md). Baseline: `main` @ `e275c01ee937180d4e4b4534b11e656dbe4d80e4`. Modo: fechamento de todos os achados.

## 1. Resumo

**Veredito: aderente (aprovado)** — todos os critérios de saída têm evidência executada; nenhum achado `Crítica`/`Alta`/`Média`/`Baixa` aberto. Os 4 experimentos de remoção do protocolo §12.3 (controle negativo) foram executados nesta revisão e a suíte falhou em cada um, comprovando que os testes de fato protegem as decisões D1–D7.

**Contagens (executadas nesta revisão, ambiente Sail):**

| Comando | Resultado |
|---|---|
| `test --compact --filter='DocumentoConsumidorRequestsTest\|AttendanceCustomerDocument'` | 7 passed (44 assertions) |
| `test --compact --filter='CapturaDocumentoConsumidorTest\|FechamentoComCpfDisparaEmissaoComDestinatarioTest'` | 6 passed (25 assertions) |
| `test --compact --filter='MontarEmissaoNfceActionTest\|EmitirNfceActionTest\|FiscalNotesTraducoesTest\|NotaFlowsMensagensEmissaoTest'` | 57 passed (1779 assertions) |
| `test --compact --filter='ReemissaoComDocumentoCorrigidoTest\|AtualizarDocumentoConsumidorActionTest\|FiscalNoteResourceTest'` | 13 passed (242 assertions) |
| `test --compact --filter='DocumentoConsumidorNaoVazaTest\|DocumentoConsumidorPontaAPontaTest'` | 2 passed (54 assertions) |
| `test --compact` (suíte completa) | 4 skipped, 2021 passed (17001 assertions) |
| `bin pint --dirty --format agent` | `{"tool":"pint","result":"passed"}` |
| `npx eslint` (3 `.vue` alterados) | exit 0 |
| `npm run build` | `✓ built in 4.75s` |
| `verificar_spec.py <plano> --testes` | 29 testes nomeados, 0 ausentes |
| `verificar_spec.py <plano> --nivel grande` | 5 tarefas, 0 erros, 0 avisos |

**Limitações:** smoke real em homologação (D-2/D-8) é pendência humana e não foi executado (fora dos critérios obrigatórios, conforme gate da Sol). D-1 (criptografia em repouso) é dívida registrada na spec §10 — fora de escopo. A revisão não reproduziu emissão contra a SEFAZ real (apenas `Http::fake`/`FakeNotaFlowsClient`).

## 2. Achados

Nenhum. (Sem achados `Crítica`, `Alta`, `Média` ou `Baixa`.)

## 3. Pontos conformes

- **D1/D2 — coluna, mutator e ocultamento:** migration idempotente/reversível `2027_01_02_100000_add_customer_document_to_attendances_table.php` (`string(14) nullable`, `hasTable`/`hasColumn`, `down()` remove); `Attendance::$hidden = ['customer_document']`, `customerDocument()` set remove não-dígitos e vazio→`null`; `customer_identifier` preservado como nome (RD22). Provado por `AttendanceCustomerDocumentModelTest`/`MigrationTest` (7 passed).
- **Validação compartilhada:** `ValidTaxId` + `max:18` + `prepareForValidation` (vazio→null) em `StoreDeliveryOrderRequest`, `StorePaymentRequest` e `AtualizarDocumentoConsumidorRequest`; `test_documento_invalido_e_barrado` também confirma que o valor não ecoa no 422.
- **D3 — captura antes do fechamento:** `PlaceDeliveryOrderAction::createAttendance(..., ?string $customerDocument)` grava na criação; `RegisterPaymentAction::aplicarDocumentoConsumidor()` roda via model/mutator dentro de `DB::connection(OperationalConnection::current())->transaction(...)` **antes** de `CloseAttendanceAction` (linhas 243 e 392), vazio não apaga. Provado por `CapturaDocumentoConsumidorTest` (5) + `FechamentoComCpfDisparaEmissaoComDestinatarioTest`.
- **D4 — `destinatario`:** `MontarEmissaoNfceAction::destinatario()` valida com `Validator::make`+`ValidTaxId` (fail-closed `documento_consumidor_invalido` sem o valor no contexto), `indicador_ie=9`, `nome` só no canal `Delivery` (2–60, `mb_substr`), nunca `endereco`/`inscricao_estadual`/`id_estrangeiro`; ausente → sem chave.
- **D5 — corpo congelado:** `EmitirNfceAction` inalterada; `test_payload_gravado_contem_destinatario_e_replay_usa_o_mesmo_corpo` prova que alterar `customer_document` não muda `payload`/`payload_hash` no retry.
- **D6 — correção/reemissão:** `AtualizarDocumentoConsumidorAction` (transação operacional + `lockForUpdate` de `Attendance` e notas; exige `Rejeitada`, maior `tentativa`, sem outra nota `viva()`; senão 409 `documento_nao_editavel`); rota `PATCH fiscal-note/notas/{fiscalNote}/documento-consumidor` no grupo `role:owner,general_manager` + `throttle:10,1`; reemissão existente com nova chave/corpo (`ReemissaoComDocumentoCorrigidoTest`).
- **D7 — LGPD:** auditoria só com `{tem_documento, tipo}` (`AtualizarDocumentoConsumidorActionTest::test_auditoria_nao_contem_documento`); máscara no painel via `FiscalNoteResource::documentoConsumidorMascarado` (sem `payload` nem dígitos crus — `FiscalNoteResourceTest`); sem vazamento em log/exceção/motivo/resposta (`DocumentoConsumidorNaoVazaTest`).
- **Traduções:** 2 códigos novos em `NotaFlowsMensagensEmissao::CODIGOS`/`MENSAGENS` com tradução en/es/pt (`FiscalNotesTraducoesTest`, `NotaFlowsMensagensEmissaoTest`).

## 4. Experimentos de remoção (protocolo §12.3 — executados nesta revisão)

| # | Mutação aplicada (descartada em seguida) | Teste que deveria falhar | Resultado |
|---|---|---|---|
| E1 | Remover `new ValidTaxId` de `StorePaymentRequest` | `DocumentoConsumidorRequestsTest::test_cpf_invalido_e_barrado_nos_dois_fluxos` | **FALHOU** (302 vs 422) ✓ |
| E2 | Remover a gravação (`aplicarDocumentoConsumidor`) em `RegisterPaymentAction` | `FechamentoComCpfDisparaEmissaoComDestinatarioTest` | **FALHOU** (`Undefined array key "destinatario"`) ✓ |
| E3 | `Log::info('debug-documento-consumidor', ['documento' => $documento])` | `DocumentoConsumidorNaoVazaTest::test_documento_nao_aparece_em_log_auditoria_ou_resposta` | **FALHOU** (`Not to contain: 529.982.247-25`) ✓ |
| E4 | Incluir `nome` também no canal `Salao` no mapper | `MontarEmissaoNfceActionTest::test_delivery_inclui_nome_apenas_quando_valido` | **FALHOU** (`does not have the key 'nome'`) ✓ |

Todas as mutações foram revertidas (`git checkout`); working tree limpa no final (`git status --short` vazio).

**Observação (não é achado):** a garantia "gravar antes de fechar" opera, na prática, como "gravar dentro da transação do pagamento", porque `EmitirNfceJob` usa `afterCommit()` e roda no commit da transação mais externa (`RegisterPaymentAction::execute`). O experimento E2 confirma que a ausência/deslocamento da gravação para fora da transação é detectada pelo teste.

## 5. Próximos passos

- Smoke real opcional com CPF de teste em homologação (D-2/D-8) — pendência humana, fora dos critérios.
- D-1 (criptografia em repouso do `payload`/`customer_document`) e D-3 (vínculo com `Customer`/CRM) seguem como dívidas da spec §10.

## 6. Validação das correções

N/A — primeira revisão, sem achados a corrigir.
