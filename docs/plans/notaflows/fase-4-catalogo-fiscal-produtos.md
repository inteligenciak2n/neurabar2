# fase-4 — Catálogo fiscal de produtos (plano detalhado)

> **Status: Implementada** (2026-12-28, revisão aprovada) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 8).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md) (fase-4). Depende de: fase-2 e fase-3 (Implementadas; [fase-2](fase-2-provisionamento-ponta-a-ponta.md), [fase-3](fase-3-configuracao-fiscal-api.md)). Base normativa: RD11, RD15, requisitos §5 itens 8 e 9 do roadmap, contrato pinado `contracts/v1.yaml` 2.0.0 (schemas `ItemEmissao`, `Tributacao`, `TributacaoIcms`, `TributacaoPisCofins`, `TributacaoInformada`), aprendizados do `AGENTS.md` (transação na conexão operacional, Contract+Fake+Real, mensagens de backend em inglês simples traduzidas no Vue, `JsonResource::withoutWrapping`).

## 1. Objetivo e fora de escopo

**Objetivo:** cada produto e combo do cardápio passa a ter dados fiscais suficientes para virar um item válido do payload `POST /v1/nfce` (`itens[]`: `codigo`, `descricao`, `ncm`, `cfop`, `unidade`, `gtin`, `tributacao`), com **defaults por venue** (herança), uma **matriz fechada de tributação por CRT**, um **snapshot fiscal imutável** no `OrderItem` (contrato definido aqui, gravado pela fase-5) e uma **tela de edição** em Settings → Fiscal. Item sem dado fiscal obrigatório **bloqueia a emissão inteira** (fail-closed) e aparece sinalizado ao admin. Tudo é catálogo **local** do Neurabar (RD15): nenhuma chamada a `/v1/produtos` nem `/v1/clientes` da NotaFlows.

**Fora de escopo (com a fase que absorve):**
| Item | Fase |
|---|---|
| Mapper pedido→`EmissaoRequest`, pagamentos tPag, troco, `presenca`, gatilho por canal, **gravação** do snapshot e chamada `POST /v1/nfce` | fase-5 |
| Sincronização/cadastro `/v1/produtos` e `/v1/clientes` da NotaFlows | RD15 (fase futura, se exigida) |
| Cálculo tributário (alíquotas, bases, valores): no CRT 3 é do motor RTC do provedor; no CRT 1 não há cálculo | provedor |
| CSOSN 101 (crédito) e 500 (ST retida): exigem valores monetários (`aliquota_credito`, `base_retida`/`valor_retido`) | dívida D-1 |
| CST de ICMS informado pelo produto no CRT 3 (ST/diferimento/isenção), IPI, II, imposto seletivo, ICMS-ST, partilha | dívida D-2 |
| CFOP por canal ou por UF do destinatário; operação interestadual (NFC-e é intraestadual por definição) | dívida D-3; NFe 55 futura |
| Origem da mercadoria diferente de 0 no CRT 3 sem validação no provedor (enviada, mas validada só no smoke da fase-5) | D-4 (smoke G2) |
| Importação em massa (CSV) do catálogo fiscal; sugestão automática de NCM | dívida D-5 |
| Adicionais (`modifier_options`) com tributação própria: o preço dos adicionais é somado ao item do produto | decisão D8 |
| Serviços (`tipo=servico`, NFS-e) | RD3 |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| `products` (conexão operacional, **sem `venue_id`**, isolamento pela conexão do tenant): `category_id, kitchen_station_id, name, description, price, image_url, active, available_for_delivery, sort_order, servings, removable_ingredients`; **sem NCM, unidade, CFOP, GTIN, origem ou tributação** | existe | `app/Models/Menu/Product.php:19-35`; `database/migrations/operational/2026_05_22_184306_create_products_table.php`; `rg -n "ncm\|cfop\|csosn" app database/migrations` → só `docs/` |
| `combos` com `venue_id` (`BelongsToVenue` → `TenantScope`), `name, description, price, active`; sem dados fiscais | existe | `app/Models/Menu/Combo.php` |
| `product_variations` só `name, price, active` (herda o produto); `modifier_options` com preço extra por item | existe | `app/Models/Menu/ProductVariation.php`; `app/Models/Orders/OrderItemModifier.php` (`extra_price_snapshot`) |
| `OrderItem`: `product_id` (nullable, `nullOnDelete`), `variation_id`, `combo_id`, `quantity` (int), `unit_price` (decimal 10,2); **sem snapshot fiscal** | existe | `app/Models/Orders/OrderItem.php:23-33`; migrations `create_order_items_table` e `add_combo_id_to_order_items_table` |
| `VenueFiscalSettings` (fase-3): `crt` (1\|3), `regime_pis_cofins`, `uf` e demais campos de endereço; `$fillable` nominal sem campos de estado; `BelongsToVenue`+`HasOperationalConnection`+`HasUuids`; uma linha por venue | existe | `app/Models/Settings/VenueFiscalSettings.php`; migration `2026_12_22_100000_create_venue_fiscal_settings_table.php` |
| Settings fiscal: `VenueFiscalController` com `CAMPOS_EMITENTE` (bloqueados após emitente), rotas `settings.fiscal.*` sob `module:fiscal_note` + `role:owner,general_manager`, página `Settings/Fiscal.vue`, traduções `resources/translations/{en,es,pt}/Fiscal.json` | existe | `app/Http/Controllers/Settings/VenueFiscalController.php`; `routes/web/operational.php:293-300` |
| Edição de produto pelo cardápio: `UpdateProductRequest` + `UpdateProductAction` usam `$request->safe()` → `Product::update($data)`; rota `products.update` acessível a gerentes de cardápio (não só fiscal) | existe | `app/Actions/Menu/UpdateProductAction.php`; `routes/web/operational.php:86-104` |
| Contrato: `ItemEmissao` exige `codigo, descricao, ncm, cfop, unidade, quantidade, valor_unitario, tributacao`; `gtin` opcional (8/12/13/14 dígitos); `desconto` string; `Tributacao.origem` ∈ {`informada`,`delegada`}; `TributacaoIcms.origem` inteiro, `csosn`/`cst` strings; `TributacaoPisCofins.cst` string; `TributacaoInformada` = exceções por grupo sobre o RTC (exige modo delegado); exemplo oficial NFC-e CRT 1: `icms{origem:0,csosn:"102"}`, `pis{cst:"49"}`, `cofins{cst:"49"}`, `ncm "21069090"`, `cfop "5102"`, `unidade "UN"` | pinado | `contracts/v1.yaml:5773-5810, 5983-6062, 6371-6395, 4500-4530` |
| Contrato de cadastro `/v1/produtos` (`ncm ^[0-9]{8}$`, `cfop ^[0-9]{4}$`, `unidade ≤ 6`, `gtin`) — fornece os **formatos** que adotamos localmente | pinado | `contracts/v1.yaml:3100-3180` |
| Convenção de testes: PHPUnit, `RefreshAllDatabases`, venue/usuário/módulo montados por helper `prepararVenue`, `FakeNotaFlowsClient` rebindado e `Http::preventStrayRequests()`; `phpunit.xml` com `QUEUE_CONNECTION=sync` | existe | `tests/Feature/NotaFlows/VenueFiscalControllerTest.php:1-70` |
| Mascaramento | (1) `Fake` aceita qualquer corpo; o provedor real valida NCM/CSOSN/CST — a validação local replica os formatos do contrato e o teste de ponta a ponta valida o item contra o schema `ItemEmissao` pinado; (2) em teste o `RefreshAllDatabases` cria um banco só; o isolamento entre venues de `products` vem da **conexão**, que o teste não prova — o isolamento é provado só para `combos` (`TenantScope`) e a spec registra isso; (3) factories ignoram `$fillable` (unguarded) — a proteção de mass assignment é provada por `fill()`/HTTP, não por `Factory::create` | análise do código |
| Dívidas herdadas | revisões das fases 2, 3 e 9 sem pendência bloqueante para esta fase; D-1..D-3 da fase-3 não tocam o catálogo | `docs/plans/notaflows/fase-3-configuracao-fiscal-api-code-review.md` |

## 3. Decisões

| ID | Decisão | Opções | Motivo | Consequência |
|---|---|---|---|---|
| D1 (RD11, RD15) | Dados fiscais por item em **colunas nullable** nas tabelas `products` e `combos` (`ncm`, `cfop`, `unidade`, `origem`, `csosn`, `perfil_tributario`, `gtin`); `NULL` = **herda o padrão do venue**. Variações herdam do produto. Nada é duplicado de `Product` (não há taxa/tributação hoje) | tabela `product_fiscal_data` 1:1; JSON único | o roadmap pede "campos fiscais em `Product`"; colunas permitem validar formato no banco de testes e consultar pendências por SQL | migrations operacionais novas; modelos **não** colocam as colunas em `$fillable` (D9) |
| D2 | **Defaults por venue** em novas colunas de `venue_fiscal_settings`: `ncm_padrao` (null), `cfop_padrao` (`5102`), `unidade_padrao` (`UN`), `origem_padrao` (`0`), `csosn_padrao` (`102`), `perfil_tributario_padrao` (`padrao`). **Sem NCM default efetivo**: `ncm_padrao` nasce nulo (NCM errado é a rejeição SEFAZ mais comum; o admin decide). Ordem de resolução por campo: valor do item → padrão do venue → ausente (bloqueia) | tabela separada de defaults; defaults fixos no código | a linha `venue_fiscal_settings` já é o lugar fiscal do venue (RD11); defaults editáveis sem deploy | `VenueFiscalSettings::$fillable` ganha os 6 campos (não são campos de estado; fora de `CAMPOS_EMITENTE`) |
| D3 | **CFOP: um só por item/venue, sem variação por canal.** Default `5102` (venda de mercadoria adquirida de terceiros, operação interna). Validação local `^5[0-9]{3}$`: NFC-e é sempre operação **dentro da UF** do emitente (consumidor final presencial/entrega no estado), então `6xxx`/`7xxx` são recusados localmente (`422 cfop_invalido_para_nfce`). Delivery com `presenca=entrega` continua CFOP `5xxx`. Produção própria (ex.: prato feito na casa) usa `5101` — o admin ajusta no produto; combos idem | CFOP por canal; aceitar 6xxx | evidência: exemplos oficiais do contrato (NFC-e `cfop "5102"`, presença `entrega`); interestadual só existe em NFe 55 (fora do MLP, RD3) | dívida D-3 (CFOP por canal/UF) só reabre com NFe 55 |
| D4 | **Matriz de tributação mínima do MLP** (fechada; qualquer combinação fora dela é recusada com `422` local e, no montador, com exceção): ver tabela D4 abaixo | liberar CST/CSOSN livres | tributação errada = rejeição SEFAZ ou imposto errado; o MLP só cobre o que o contrato permite enviar sem valores monetários | CSOSN 101/500 e CST de ICMS no CRT 3 ficam em D-1/D-2 |
| D5 | **Perfil tributário** é um enum `App\Enums\PerfilTributario` com dois valores: `padrao` e `monofasico_pis_cofins` (PIS/COFINS monofásico, CST `04`: típico de bebidas frias/cerveja/refrigerante/água) | CST PIS/COFINS livre por produto | bar/restaurante só precisa distinguir "regra geral" de "monofásico"; reduz erro de digitação | novo perfil = nova versão da matriz (decisão humana + atualização desta spec) |
| D6 | **Snapshot fiscal por item**: coluna `order_items.fiscal_snapshot` (json) + `order_items.fiscal_snapshot_gravado_em` (timestamp). Formato `versao: 1` (seção 4). Gerado por `MontarSnapshotFiscalItemAction` (função pura, **não persiste**); gravado pela fase-5 via `OrderItem::gravarSnapshotFiscal(array $snapshot, bool $substituir = false): void` (definido aqui). **Imutável**: segunda gravação sem `$substituir=true` lança `SnapshotFiscalJaGravadoException`; a fase-5 só passa `true` quando a nota anterior do pedido **não** foi autorizada | gravar no momento do pedido; recalcular sempre do catálogo | requisito §5 item 8 "snapshot na hora da emissão"; mudar o catálogo depois não pode alterar nota já emitida nem a reemissão idempotente | a fase-5 decide quando gravar; a fase-4 garante o contrato e a imutabilidade |
| D7 | **Fail-closed em lote**: `MontarSnapshotFiscalItemAction` lança `CatalogoFiscalIncompletoException` (`codigo()` = `catalogo_fiscal_incompleto`) com a lista de pendências do item; a fase-5 chama a action para **todos** os itens antes de qualquer chamada ao provedor — um item inválido aborta a nota inteira (nunca emissão parcial). `CRT` ausente em `venue_fiscal_settings` conta como pendência (`crt`) | emitir sem o item; usar valores "genéricos" (NCM 00000000) | requisito §5 item 9 e risco do roadmap ("nunca emitir com dados errados") | HTTP da fase-5 mapeia para 422/409 com o `codigo`; aqui só a exceção |
| D8 | **Adicionais somam no item do produto**: `valor_unitario` do item de emissão = `unit_price` + soma de `extra_price_snapshot` dos `modifiers` do `OrderItem` (por unidade). Adicionais não têm NCM/CFOP próprios | uma linha fiscal por adicional | adicional é parte do mesmo bem vendido; evita linhas fiscais fracionadas e catálogo extra | `SnapshotFiscalItem::valorUnitarioComAdicionais(OrderItem): string` (T4.5) |
| D9 | **Campos fiscais fora do `$fillable` e fora dos Form Requests do cardápio**; escrita só por Actions fiscais com `forceFill`, atrás de `module:fiscal_note` + `role:owner,general_manager`. Garantia por **teste** (mass assignment ignora; request do cardápio não aceita; reflexão em `rules()`) | permitir via `products.update` | o cardápio é editável por papéis sem acesso fiscal; escalar privilégio por campo fiscal é inaceitável | T4.1, T4.9 |
| D10 | **Código e descrição do item**: `codigo` = UUID do produto (ou do combo); `descricao` = `name` (+ ` - {variação}`), truncada em 120 caracteres multibyte (`mb_substr`), sem quebras de linha, `trim`. GTIN opcional; se informado, formato do contrato + dígito verificador GS1 | `codigo` com variação (> 60 chars) | `codigo` estável para conciliar com a nota; 120 é o limite de `xProd` na NFC-e | testes T4.5 |
| D11 | **Pendências** = produtos **ativos** (`active=true`) e combos ativos cuja resolução falharia (D7). Itens inativos não contam (não vendáveis), mas um `OrderItem` histórico de produto inativo ainda resolve normalmente na emissão | contar todos | evita ruído; emissão de pedido antigo continua possível | T4.6 |
| D12 | **UI** em `Settings/FiscalCatalog.vue` (rota `settings.fiscal.catalogo.index`), padrão de `Fiscal.vue`: bloco de padrões do venue, tabela de produtos e combos com edição inline, filtro "pendentes", aplicação **em lote** (até 200 itens por requisição) e link/contagem de pendências em `Fiscal.vue`. Mensagens de backend em inglês simples traduzidas por `useTranslate()` (`resources/translations/{en,es,pt}/FiscalCatalog.json`) | editar no cardápio; só lote | catálogo grande (centenas de itens) exige lote; o cardápio fica sem dados fiscais (D9) | T4.8 |
| D13 | **Auditoria** (`AuditLogger::record`): `notaflows.catalogo_fiscal.padroes_atualizados`, `.produto_atualizado`, `.combo_atualizado`, `.lote_atualizado`; `before`/`after` só com os 7 campos fiscais (não sensíveis) e id/nome do item | sem auditoria | rastreabilidade fiscal (requisito não funcional do roadmap) | T4.7 |
| D14 | Escrita multi-linha (lote) usa **`DB::connection($conexaoOperacional)->transaction()`** (aprendizado do `AGENTS.md`: `DB::transaction()` sem conexão usa `saas`); falha em qualquer item desfaz o lote | transação padrão | `HasOperationalConnection` | teste `lote_e_atomico_em_falha` |

**Tabela D4 — matriz fechada (MLP):**

| CRT | Perfil | `tributacao` enviada em `itens[]` | Campos locais usados | Recusado localmente |
|---|---|---|---|---|
| 1 (Simples) | `padrao` | `{"icms":{"origem":O,"csosn":C},"pis":{"cst":"49"},"cofins":{"cst":"49"}}` com `O`=`origem`∥`origem_padrao`, `C`=`csosn`∥`csosn_padrao` | `origem`, `csosn` | `csosn` ∉ {`102`,`103`,`300`,`400`} (inclui 101/500 → D-1); `origem` ∉ 0..8 |
| 1 (Simples) | `monofasico_pis_cofins` | idem, porém `pis.cst="04"` e `cofins.cst="04"` | idem | idem |
| 3 (Regime normal) | `padrao` | `{"origem":"delegada"}` (RTC resolve ICMS/PIS/COFINS/IBS/CBS); se `O` ≠ 0, acrescenta `"informada":{"icms":{"origem":O}}` | `origem` (só se ≠ 0) | `csosn` informado é **ignorado** (não enviado) |
| 3 (Regime normal) | `monofasico_pis_cofins` | `{"origem":"delegada","informada":{"pis":{"cst":"04"},"cofins":{"cst":"04"}}}` (+ `informada.icms.origem` se `O` ≠ 0) | `origem` | idem |
| ausente/outro | — | `CatalogoFiscalIncompletoException` com pendência `crt` | — | `crt` ∉ {1,3} |

Evidência: CSOSN `102` e PIS/COFINS CST `49` vêm do exemplo oficial `POST /v1/nfce` (CRT 1); CSOSN `103/300/400` não exigem campos monetários no schema `TributacaoIcms` (todos opcionais); `101` precisa de `aliquota_credito`/`valor_credito` e `500` de `base_retida`/`valor_retido`, por isso ficam fora. CST `04` de PIS/COFINS é monofásico (tabela SEFAZ) e o guia de emissão confirma o modo delegado como default no CRT 3. `informada.icms.origem` no CRT 3 usa o schema pinado `TributacaoInformada.icms: TributacaoIcms`; que o provedor **aceita** só `origem` nesse grupo é premissa a validar no smoke da fase-5 (D-4, via `POST /v1/tributacao/simulacoes`).

Perguntas ao usuário: **nenhuma** para fechar a spec. Itens que o usuário deve **confirmar** na revisão do plano: (1) CSOSN 101/500 fora do MLP (D4/D-1); (2) NCM sem default (D2); (3) CFOP único `5102` sem variação por canal (D3).

## 4. Modelo de dados / contratos externos

**Migrations operacionais novas** (`database/migrations/operational/`; timestamps finais livres, nomes de tabela/coluna exatos; nunca editar migrations existentes — P16):

| Migration | Alteração | `down()` |
|---|---|---|
| `2026_12_29_100000_add_fiscal_fields_to_products_table.php` | `products`: `ncm` char(8) null, `cfop` char(4) null, `unidade` string(6) null, `origem` unsignedTinyInteger null, `csosn` char(3) null, `perfil_tributario` string(30) null, `gtin` string(14) null | `dropColumn` das 7 colunas (reversível: dados fiscais são recriáveis pelo admin) |
| `2026_12_29_100100_add_fiscal_fields_to_combos_table.php` | `combos`: as mesmas 7 colunas | idem |
| `2026_12_29_100200_add_catalog_defaults_to_venue_fiscal_settings_table.php` | `venue_fiscal_settings`: `ncm_padrao` char(8) null, `cfop_padrao` char(4) default `'5102'`, `unidade_padrao` string(6) default `'UN'`, `origem_padrao` unsignedTinyInteger default 0, `csosn_padrao` char(3) default `'102'`, `perfil_tributario_padrao` string(30) default `'padrao'` | `dropColumn` das 6 colunas |
| `2026_12_29_100300_add_fiscal_snapshot_to_order_items_table.php` | `order_items`: `fiscal_snapshot` json null, `fiscal_snapshot_gravado_em` timestamp null | `dropColumn` das 2 colunas |

Todas idempotentes (`Schema::hasColumn` antes de adicionar, como `2026_12_07_140000_add_available_for_delivery_to_products_table.php`). Sem `index` novo (consultas de pendência varrem catálogos de centenas de linhas).

**Formatos e regras de validação (fonte única `App\Support\NotaFlows\CatalogoFiscalRegras`):**
| Campo | Formato | Observações |
|---|---|---|
| `ncm` | `^[0-9]{8}$`, diferente de `00000000` | sem pontos; o formulário remove `.` e espaços antes de validar |
| `cfop` | `^5[0-9]{3}$` | `6xxx`/`7xxx` → `cfop_invalido_para_nfce` |
| `unidade` | `trim` + `mb_strtoupper`, `^[A-Z0-9]{1,6}$` |  |
| `origem` | inteiro 0..8 | |
| `csosn` | `in:102,103,300,400` | só relevante no CRT 1 (D4) |
| `perfil_tributario` | `padrao` \| `monofasico_pis_cofins` | enum `PerfilTributario` |
| `gtin` | `^([0-9]{8}\|[0-9]{12}\|[0-9]{13}\|[0-9]{14})$` + dígito verificador GS1 | opcional |
| `ncm_padrao`, `cfop_padrao`, `unidade_padrao`, `origem_padrao`, `csosn_padrao`, `perfil_tributario_padrao` | mesmas regras dos campos homônimos | `cfop_padrao`, `unidade_padrao`, `origem_padrao`, `csosn_padrao`, `perfil_tributario_padrao` **obrigatórios** (nunca nulos); `ncm_padrao` opcional |

**Contrato interno novo:**
- `App\Enums\PerfilTributario` (backed string): `Padrao = 'padrao'`, `MonofasicoPisCofins = 'monofasico_pis_cofins'`.
- `App\Support\NotaFlows\CatalogoFiscalRegras` (T4.2), `App\Support\NotaFlows\DadosFiscaisItem` (T4.3), `App\Support\NotaFlows\SnapshotFiscalItem` (T4.5).
- `App\Services\NotaFlows\CatalogoFiscalResolver` (T4.3), `App\Services\NotaFlows\TributacaoItemMontador` (T4.4).
- `App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException`, `App\Exceptions\NotaFlows\SnapshotFiscalJaGravadoException` (T4.3, T4.5).
- `App\Actions\NotaFlows\MontarSnapshotFiscalItemAction` (T4.5), `ConsultarPendenciasCatalogoFiscalAction` (T4.6), `AtualizarPadroesCatalogoFiscalAction`, `AtualizarDadosFiscaisProdutoAction`, `AtualizarDadosFiscaisComboAction`, `AtualizarDadosFiscaisEmLoteAction` (T4.7).
- `App\Http\Controllers\Settings\VenueFiscalCatalogController` + Form Requests (T4.8), página `resources/js/Pages/Settings/FiscalCatalog.vue`.

**Formato do snapshot (`versao: 1`)** — array/JSON gravado em `order_items.fiscal_snapshot`; chaves exatas, sem outras:

| Chave | Tipo | Conteúdo |
|---|---|---|
| `versao` | int | `1` |
| `gerado_em` | string ISO-8601 UTC | momento da montagem |
| `origem_item` | string | `produto` \| `combo` |
| `origem_id` | string uuid | id do produto/combo |
| `crt` | int | 1 ou 3 (do `VenueFiscalSettings` no momento) |
| `codigo` | string | D10 |
| `descricao` | string | D10 (≤ 120) |
| `ncm`, `cfop`, `unidade` | string | resolvidos (D2) |
| `gtin` | string\|null | |
| `origem` | int | 0..8 resolvido |
| `perfil_tributario` | string | enum resolvido |
| `csosn` | string\|null | só no CRT 1; `null` no CRT 3 |
| `tributacao` | object | exatamente o objeto da tabela D4 (vai direto em `itens[].tributacao`) |
| `fontes` | object | por campo (`ncm`,`cfop`,`unidade`,`origem`,`csosn`,`perfil_tributario`): `item` \| `padrao_venue` |

`SnapshotFiscalItem::paraItemEmissao(array $snapshot, int $quantidade, string $valorUnitario, string $desconto = '0.00'): array` devolve o item do payload: `codigo, descricao, ncm, cfop, unidade, quantidade` (`"{n}.0000"`), `valor_unitario` (string, 4 casas), `desconto` (string, 2 casas), `tributacao`, e `gtin` somente se não nulo.

**Rotas Neurabar** (`routes/web/operational.php`, dentro do grupo `settings.fiscal.` já existente com `['module:fiscal_note','role:owner,general_manager']`):
| Verbo/caminho | Nome | Ação |
|---|---|---|
| `GET /settings/fiscal/catalogo` | `settings.fiscal.catalogo.index` | página (padrões, produtos, combos, pendências); query opcional `?pendentes=1` |
| `PUT /settings/fiscal/catalogo/padroes` | `settings.fiscal.catalogo.padroes` | salva os 6 padrões |
| `PUT /settings/fiscal/catalogo/produtos/{product}` | `settings.fiscal.catalogo.produtos.update` | salva os 7 campos do produto (`null` = herdar) |
| `PUT /settings/fiscal/catalogo/combos/{combo}` | `settings.fiscal.catalogo.combos.update` | idem para combo |
| `PUT /settings/fiscal/catalogo/lote` | `settings.fiscal.catalogo.lote` | `{alvos:[{tipo:'produto'\|'combo', id:uuid}] (1..200), campos:{...só as chaves a alterar}}` |

Erros HTTP (JSON/Inertia): validação → `422` com `errors` por campo; item inexistente → `404`; papel/módulo → `403`/redirect padrão do middleware. Respostas nunca ecoam dados de outros venues.

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP | Worker assíncrono | Job sync dentro de requisição | CLI | Teste |
|---|---|---|---|---|---|
| Conexão operacional do tenant | `SetVenueContext` define; models usam `HasOperationalConnection`; lote usa `DB::connection(<operacional>)->transaction()` e não altera a conexão padrão | **a fase-5 chamará o resolver/snapshot dentro de job**: as classes desta fase **não** leem `app('tenant')` — recebem `VenueFiscalSettings` por parâmetro e leem o modelo pela conexão do próprio model; nada é definido nem restaurado aqui | idem (sem estado compartilhado novo) | N/A: sem comando nesta fase | testes fixam a conexão operacional como nas fases anteriores |
| Snapshot imutável (`order_items.fiscal_snapshot`) | N/A: a gravação é da fase-5; `gravarSnapshotFiscal` roda dentro do fluxo dela | job de emissão grava uma vez; reexecução do job (retry) encontra snapshot e **reutiliza** (não substitui) | idem | N/A | `OrderItemSnapshotFiscalTest` |
| Cache | **nenhum**: pendências e resolução leem do banco a cada chamada (nada para invalidar) | idem | idem | N/A | `ConsultarPendenciasCatalogoFiscalActionTest::test_reflete_edicao_imediatamente` |
| Erro no meio | lote: falha em qualquer alvo → rollback total, nada auditado (auditoria só após commit); edição unitária: `update` único atômico | montagem do snapshot falha em qualquer item → nenhuma gravação (a action é pura) | idem | N/A | `AtualizarDadosFiscaisEmLoteActionTest::test_lote_e_atomico_em_falha` |

Interações:
- Formulário do cardápio (`products.update`) × colunas fiscais: o cardápio **não** envia nem aceita campos fiscais e `UpdateProductAction` usa `safe()`; ambos tocam a mesma linha mas colunas disjuntas, sem desfazer um ao outro. Teste: `CatalogoFiscalModelTest::test_rota_de_cardapio_nao_altera_campos_fiscais`.
- Padrões do venue × `PUT /settings/fiscal` da fase-3: o `UpdateVenueFiscalSettingsAction` só valida/grava os campos da fase-3; **não** pode anular os 6 padrões. Teste: `CatalogoFiscalControllerTest::test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo`.
- Snapshot × edição posterior do catálogo: mudar NCM depois de gravado o snapshot não altera o snapshot (a emissão/reemissão lê o snapshot). Teste: `OrderItemSnapshotFiscalTest::test_edicao_do_catalogo_nao_altera_snapshot_gravado`.
- Pendências × módulo `fiscal_note`: contagem só é calculada dentro das rotas já protegidas pelo módulo (a página de Fiscal.vue). Sem acesso em rotas do cardápio.

## 6. Tarefas

### T4.1 — Migrations, enum, models e proteção contra mass assignment

**Objetivo:** existirem as colunas fiscais (produto, combo, padrões do venue, snapshot no item) com reversão real, e nenhuma delas gravável por mass assignment nem pelas rotas do cardápio.

**Depende de:** D1, D2, D6, D9.

**Contrato:**
- As 4 migrations da seção 4, idempotentes, com `down()` que remove exatamente as colunas adicionadas.
- `App\Enums\PerfilTributario` (valores da seção 4).
- `App\Models\Menu\Product` e `App\Models\Menu\Combo`: **não** incluem as 7 colunas fiscais em `$fillable`; `casts()` acrescenta `origem => 'integer'`, `perfil_tributario => PerfilTributario::class`.
- `App\Models\Settings\VenueFiscalSettings`: `$fillable` ganha `ncm_padrao`, `cfop_padrao`, `unidade_padrao`, `origem_padrao`, `csosn_padrao`, `perfil_tributario_padrao`; `casts()` acrescenta `origem_padrao => 'integer'`, `perfil_tributario_padrao => PerfilTributario::class`.
- `App\Models\Orders\OrderItem`: `fiscal_snapshot` **fora** de `$fillable`; `casts()` acrescenta `fiscal_snapshot => 'array'`, `fiscal_snapshot_gravado_em => 'datetime'`.
- Factories (`ProductFactory`, `ComboFactory`, `VenueFiscalSettingsFactory`): estado `comDadosFiscais()` (NCM `21069090`, CFOP `5102`, `UN`, origem 0, perfil `padrao`) em `ProductFactory` e `ComboFactory`; `VenueFiscalSettingsFactory` ganha estado `comPadroesDoCatalogo(?string $ncm = '21069090')`. Estados são só de teste.

**Comportamento por modo:** N/A: sem estado compartilhado (apenas esquema e models).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| migration roda duas vezes | segunda execução não falha nem duplica coluna | N/A | N/A | `CatalogoFiscalMigrationTest::test_up_e_idempotente` |
| `Product::fill(['ncm' => ...])` | atributo ignorado (permanece nulo) | N/A | N/A | `CatalogoFiscalModelTest::test_produto_ignora_campos_fiscais_em_mass_assignment` |
| `PUT /products/{id}` com `ncm` no corpo | `ncm` não persiste | 302 (sucesso do cardápio) | N/A | `CatalogoFiscalModelTest::test_rota_de_cardapio_nao_altera_campos_fiscais` |

**Segurança e privilégio:** campos fiscais graváveis só por Actions fiscais (`forceFill`, T4.7). Fora: `fillable` dos modelos de cardápio, qualquer `Request` de `app/Http/Requests/Menu/`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CatalogoFiscalMigrationTest::test_up_adiciona_colunas_fiscais_em_produtos_e_combos` | 7 colunas nullable em ambas | `Schema::hasColumn`/tipos após migrate | `RefreshAllDatabases` | falha se uma coluna faltar ou for `NOT NULL` |
| `CatalogoFiscalMigrationTest::test_up_adiciona_padroes_ao_venue_fiscal_settings_com_defaults` | defaults `5102`/`UN`/`0`/`102`/`padrao`; `ncm_padrao` nulo | `VenueFiscalSettings` recém-criada sem informar os campos | idem | falha se o default mudar |
| `CatalogoFiscalMigrationTest::test_up_adiciona_snapshot_em_order_items` | `fiscal_snapshot` json null e `fiscal_snapshot_gravado_em` | `Schema` | idem | falha se faltar |
| `CatalogoFiscalMigrationTest::test_up_e_idempotente` | reexecutar `up()` não falha | `$migration->up()` duas vezes | idem | falha se faltar `hasColumn` |
| `CatalogoFiscalMigrationTest::test_down_remove_as_colunas_sem_tocar_nas_demais` | `down()` remove só as adicionadas e preserva `name`, `price`, `crt`, `unit_price` | `$migration->down()` | idem | falha se `down()` derrubar a tabela ou outra coluna |
| `CatalogoFiscalModelTest::test_produto_ignora_campos_fiscais_em_mass_assignment` | `fill()` não grava os 7 campos | `new Product()->fill(...)` | idem | falha se alguma coluna entrar em `$fillable` |
| `CatalogoFiscalModelTest::test_combo_ignora_campos_fiscais_em_mass_assignment` | idem para combo | idem | idem | idem |
| `CatalogoFiscalModelTest::test_order_item_snapshot_fora_do_fillable_e_cast_array` | `fill(['fiscal_snapshot'=>[...]])` ignora; atribuição direta devolve array | `OrderItem` | idem | falha se entrar em `$fillable` ou perder o cast |
| `CatalogoFiscalModelTest::test_rota_de_cardapio_nao_altera_campos_fiscais` | `PUT products.update` com `ncm`/`cfop` extras mantém nulos | HTTP real como gerente de cardápio | usuário com papel de cardápio, venue com módulo menu | falha se `UpdateProductRequest`/action passar a aceitar os campos |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalMigrationTest|CatalogoFiscalModelTest'` → 9 testes verdes.
- `vendor/bin/sail artisan migrate:status` (ou `migrate --pretend` no operacional) → as 4 migrations novas listadas.

**Não fazer:**
- Não editar as migrations existentes de `products`/`venue_fiscal_settings`/`order_items` — viola P16; criar novas.
- Não pôr colunas fiscais em `$fillable` "para a factory funcionar" — factories são unguarded; o `$fillable` aberto é o vetor de escalada (D9).
- Não renomear colunas para inglês: a convenção fiscal do projeto é português (`venue_fiscal_settings`).

**Armadilhas:** P16 (migration aplicada), P17 (`down()` real), P11 (regra de fillable só vale com teste — presente).

### T4.2 — Regras de validação e Form Requests do catálogo fiscal

**Objetivo:** existir uma fonte única de formatos/regras (NCM, CFOP, unidade, origem, CSOSN, perfil, GTIN) reutilizada por todas as entradas.

**Depende de:** T4.1, D3, D4, D5.

**Contrato:**
- `App\Support\NotaFlows\CatalogoFiscalRegras::regrasItem(): array<string, list<mixed>>` — regras Laravel dos 7 campos de item (todos `nullable`).
- `CatalogoFiscalRegras::regrasPadroes(): array<string, list<mixed>>` — regras dos 6 padrões (5 obrigatórios, `ncm_padrao` opcional).
- `CatalogoFiscalRegras::normalizar(array $dados): array` — remove `.`, `-` e espaços de `ncm`/`ncm_padrao`/`gtin`, `trim`+`mb_strtoupper` em `unidade`/`unidade_padrao`, converte string vazia em `null` (itens) e preserva ausência de chave.
- `CatalogoFiscalRegras::gtinValido(string $gtin): bool` — comprimento 8/12/13/14 + dígito verificador GS1.
- `App\Http\Requests\Settings\AtualizarPadroesCatalogoFiscalRequest`, `...\AtualizarDadosFiscaisItemRequest`, `...\AtualizarDadosFiscaisEmLoteRequest`: `authorize()` devolve `true` (autorização é do middleware da rota, D12 da fase-3) e `prepareForValidation()` chama `normalizar`. O request de lote exige `alvos` (array 1..200, cada `tipo` ∈ {`produto`,`combo`}, `id` UUID) e `campos` (objeto com ≥ 1 chave dentre as 7; chaves desconhecidas → erro).
- Mensagens de erro: chaves estáveis em inglês simples (`The NCM must have 8 digits.` e `NFC-e only accepts CFOP codes starting with 5.`), traduzidas no Vue.

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| NCM com 7 dígitos ou `00000000` | erro no campo `ncm` | 422 | `validation` (por campo) | `CatalogoFiscalRegrasTest::test_ncm_exige_8_digitos_e_recusa_zeros` |
| CFOP `6102` | erro no campo `cfop` (mensagem `cfop_invalido_para_nfce`) | 422 | `validation` | `CatalogoFiscalRegrasTest::test_cfop_aceita_apenas_5xxx` |
| CSOSN `101` ou `500` | erro no campo `csosn` | 422 | `validation` | `CatalogoFiscalRegrasTest::test_csosn_aceita_somente_a_matriz_do_mlp` |
| lote com 201 alvos | erro em `alvos` | 422 | `validation` | `CatalogoFiscalRequestsTest::test_lote_limita_200_alvos` |
| lote com chave desconhecida em `campos` | erro em `campos` | 422 | `validation` | `CatalogoFiscalRequestsTest::test_lote_recusa_chave_desconhecida` |
| `cfop_padrao` nulo | erro no campo | 422 | `validation` | `CatalogoFiscalRequestsTest::test_padroes_exigem_cfop_unidade_origem_csosn_perfil` |

**Segurança e privilégio:** N/A: sem decisão de privilégio (o middleware da rota decide). Valores do cliente com formato validado antes de qualquer SQL/log (P14); chaves de `campos` por allow-list nominal (as 7), nunca `$request->all()`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CatalogoFiscalRegrasTest::test_ncm_exige_8_digitos_e_recusa_zeros` | formatos NCM válidos/ inválidos (inclui `2106.90.90` normalizado para válido) | `Validator::make` com `regrasItem()` | PHPUnit | falha se o padrão for afrouxado |
| `CatalogoFiscalRegrasTest::test_cfop_aceita_apenas_5xxx` | `5102` ok; `6102`/`7101`/`510` recusados | idem | idem | idem |
| `CatalogoFiscalRegrasTest::test_unidade_normaliza_para_maiusculas_e_limita_6` | `un`→`UN`; 7 caracteres recusado | `normalizar` + validator | idem | idem |
| `CatalogoFiscalRegrasTest::test_origem_aceita_0_a_8` | 0 e 8 ok; 9 e `-1` recusados | idem | idem | idem |
| `CatalogoFiscalRegrasTest::test_csosn_aceita_somente_a_matriz_do_mlp` | 102/103/300/400 ok; 101/500/`999` recusados | idem | idem | idem |
| `CatalogoFiscalRegrasTest::test_gtin_exige_formato_e_digito_verificador` | `7891234567895` válido; mesmo número com último dígito trocado recusado; 9 dígitos recusado | `gtinValido` + validator | idem | falha se o dígito não for conferido |
| `CatalogoFiscalRequestsTest::test_itens_aceitam_nulos_para_herdar` | os 7 campos `null` passam | request via HTTP em T4.8 + `FormRequest` direto | idem | falha se campos nulos virarem obrigatórios |
| `CatalogoFiscalRequestsTest::test_padroes_exigem_cfop_unidade_origem_csosn_perfil` | cinco obrigatórios; `ncm_padrao` opcional | `AtualizarPadroesCatalogoFiscalRequest` | idem | falha se um obrigatório virar opcional |
| `CatalogoFiscalRequestsTest::test_lote_limita_200_alvos` | 200 ok, 201 recusado | `AtualizarDadosFiscaisEmLoteRequest` | idem | falha se o limite sumir |
| `CatalogoFiscalRequestsTest::test_lote_recusa_chave_desconhecida` | `campos.price` rejeitado | idem | idem | falha se usar `all()` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalRegrasTest|CatalogoFiscalRequestsTest'` → 10 testes verdes.

**Não fazer:**
- Não validar GTIN só por regex — dígito verificador errado é rejeitado pela SEFAZ.
- Não aceitar CFOP `6xxx` "para o futuro" — NFC-e interestadual não existe (D3).
- Não duplicar a regra de formato em cada request — usar só `CatalogoFiscalRegras` (P10: nomes divergentes).

**Armadilhas:** P14 (formato do cliente), P23 (formato com teste de formato), P10.

### T4.3 — Resolver de dados fiscais (herança item → padrão do venue)

**Objetivo:** dado um produto/combo e os padrões do venue, obter os dados fiscais efetivos ou a lista completa do que falta.

**Depende de:** T4.1, T4.2, D2, D7.

**Contrato:**
- `App\Support\NotaFlows\DadosFiscaisItem` — `final readonly class`: `ncm`, `cfop`, `unidade`, `origem` (int), `csosn` (?string), `perfilTributario` (`PerfilTributario`), `gtin` (?string), `fontes` (`array<string, 'item'|'padrao_venue'>`).
- `App\Services\NotaFlows\CatalogoFiscalResolver::resolver(Product|Combo $fonte, ?VenueFiscalSettings $padroes): DadosFiscaisItem` — para cada campo: valor do item não nulo e válido pelas regras → fonte `item`; senão padrão do venue → fonte `padrao_venue`; senão pendência. `csosn` só é exigido quando `$padroes->crt === 1`. Lança `CatalogoFiscalIncompletoException` com **todas** as pendências juntas (não só a primeira).
- `CatalogoFiscalResolver::resolverParaOrderItem(OrderItem $item, ?VenueFiscalSettings $padroes): DadosFiscaisItem` — `combo_id` → combo; senão `product_id` → produto; variação herda do produto; nenhum dos dois → pendência `item_sem_origem`.
- `App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException extends \RuntimeException`: `codigo(): string` (`catalogo_fiscal_incompleto`), `pendencias(): list<array{origem: 'produto'|'combo'|'venue'|'item', id: ?string, nome: ?string, campos: list<string>}>`; `campos` ∈ {`ncm`,`cfop`,`unidade`,`origem`,`csosn`,`perfil_tributario`,`crt`,`item_sem_origem`}.
- Valor presente mas **inválido** pelas regras (caso: dado antigo corrompido) conta como ausente no item (cai para o padrão); se o padrão também for inválido → pendência. Nunca corrige silenciosamente.

**Comportamento por modo:** N/A: sem estado compartilhado (classes puras; não leem `app('tenant')`, ver matriz da seção 5).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `$padroes` nulo e item sem NCM | exceção com `ncm`,`cfop`,`unidade`,`origem`,`perfil_tributario`,`crt` | N/A (a fase-5 mapeia) | `catalogo_fiscal_incompleto` | `CatalogoFiscalResolverTest::test_sem_padroes_e_sem_dados_lista_todas_as_pendencias` |
| `crt` nulo em `venue_fiscal_settings` | pendência `crt` | N/A | `catalogo_fiscal_incompleto` | `CatalogoFiscalResolverTest::test_crt_ausente_vira_pendencia` |
| `OrderItem` sem produto nem combo | pendência `item_sem_origem` | N/A | `catalogo_fiscal_incompleto` | `CatalogoFiscalResolverTest::test_order_item_sem_produto_nem_combo_lanca` |
| NCM presente porém inválido no item e padrão ausente | pendência `ncm` | N/A | idem | `CatalogoFiscalResolverTest::test_valor_invalido_no_item_cai_para_padrao_ou_pendencia` |

**Segurança e privilégio:** N/A: sem decisão de privilégio; classes puras. Mensagens da exceção não carregam dados do cliente final (só ids/nome de catálogo).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CatalogoFiscalResolverTest::test_item_completo_usa_fonte_item` | todos os campos do item; `fontes` = `item` | `resolver()` com produto `comDadosFiscais()` | `RefreshAllDatabases` | falha se o padrão sobrepuser o item |
| `CatalogoFiscalResolverTest::test_item_vazio_herda_padroes_do_venue` | `fontes` = `padrao_venue` | produto sem dados + settings com padrões | idem | falha se não herdar |
| `CatalogoFiscalResolverTest::test_item_sobrepoe_padrao` | NCM do item prevalece sobre `ncm_padrao` | idem | idem | falha se a ordem inverter |
| `CatalogoFiscalResolverTest::test_variacao_herda_do_produto` | `OrderItem` com `variation_id` resolve pelo produto | `resolverParaOrderItem` | idem | falha se olhar a variação |
| `CatalogoFiscalResolverTest::test_combo_usa_dados_do_combo` | `OrderItem` com `combo_id` usa o combo, não o produto | idem | idem | falha se ignorar `combo_id` |
| `CatalogoFiscalResolverTest::test_sem_padroes_e_sem_dados_lista_todas_as_pendencias` | exceção com todos os campos faltantes juntos | `resolver(..., null)` | idem | falha se parar na primeira |
| `CatalogoFiscalResolverTest::test_crt_ausente_vira_pendencia` | `crt` null → `crt` em `campos` | settings sem `crt` | idem | falha se `crt` for ignorado |
| `CatalogoFiscalResolverTest::test_csosn_so_e_exigido_no_crt_1` | CRT 3 sem CSOSN resolve; CRT 1 sem CSOSN (item e padrão nulos) → pendência | settings `crt=3` e `crt=1` | idem | falha se exigir `csosn` no CRT 3 |
| `CatalogoFiscalResolverTest::test_order_item_sem_produto_nem_combo_lanca` | `item_sem_origem` | `OrderItem` com ambos nulos | idem | falha se devolver dados vazios |
| `CatalogoFiscalResolverTest::test_valor_invalido_no_item_cai_para_padrao_ou_pendencia` | dado corrompido no item não é enviado | item com NCM `123` + padrão válido → usa padrão; padrão nulo → pendência | idem | falha se enviar `123` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=CatalogoFiscalResolverTest` → 10 testes verdes.

**Não fazer:**
- Não usar valores "genéricos" (`NCM 00000000`, `UN` fixo quando o padrão está ausente) para destravar emissão — viola o fail-closed (D7).
- Não ler `app('tenant')`/`VenueFiscalSettings::query()` dentro do resolver — o caller passa os padrões (jobs da fase-5 rodam sem tenant HTTP).
- Não lançar na primeira pendência — o admin precisa ver a lista completa.

**Armadilhas:** P12 (entrada ausente em silêncio), P1 (estado no job: classes sem estado).

### T4.4 — Montador de tributação (matriz D4)

**Objetivo:** transformar `DadosFiscaisItem` + CRT no objeto `tributacao` exato do item de emissão.

**Depende de:** T4.3, D4, D5.

**Contrato:**
- `App\Services\NotaFlows\TributacaoItemMontador::montar(DadosFiscaisItem $dados, int $crt, ?string $regimePisCofins = null): array` — devolve o objeto da tabela D4. CRT 1: `icms.origem` (int), `icms.csosn`, `pis.cst`, `cofins.cst`. CRT 3: `origem='delegada'`, mais `informada` conforme D4. `$regimePisCofins` é aceito para compatibilidade futura e **não** altera o resultado no MLP.
- Lança `CatalogoFiscalIncompletoException` com campo `crt` se `$crt` ∉ {1,3}; com campo `csosn` se CRT 1 e `csosn` ∉ {`102`,`103`,`300`,`400`}.
- Ordem das chaves do array estável (testes comparam JSON canônico).

**Comportamento por modo:** N/A: sem estado compartilhado (função pura).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `crt = 2` ou `0` | exceção, pendência `crt` | N/A | `catalogo_fiscal_incompleto` | `TributacaoItemMontadorTest::test_crt_fora_de_1_e_3_falha` |
| CRT 1 com `csosn = 500` (dado legado) | exceção, pendência `csosn` | N/A | idem | `TributacaoItemMontadorTest::test_crt_1_com_csosn_fora_da_matriz_falha` |

**Segurança e privilégio:** N/A: sem dado sensível.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `TributacaoItemMontadorTest::test_crt_1_padrao_usa_csosn_e_cst_49` | `{icms:{origem:0,csosn:"102"},pis:{cst:"49"},cofins:{cst:"49"}}` | `montar` | PHPUnit | falha se o CST mudar |
| `TributacaoItemMontadorTest::test_crt_1_monofasico_usa_cst_04` | PIS/COFINS `04`, ICMS inalterado | idem | idem | falha se continuar `49` |
| `TributacaoItemMontadorTest::test_crt_1_usa_csosn_do_item` | `400` do item aparece no ICMS | idem | idem | falha se usar sempre o padrão |
| `TributacaoItemMontadorTest::test_crt_3_padrao_e_somente_delegada` | `{origem:"delegada"}` e nenhum outro grupo | idem | idem | falha se enviar `csosn`/`pis`/`cofins` |
| `TributacaoItemMontadorTest::test_crt_3_monofasico_informa_pis_cofins_04` | `informada.pis.cst`/`informada.cofins.cst` = `04` | idem | idem | falha se mandar fora de `informada` |
| `TributacaoItemMontadorTest::test_crt_3_origem_diferente_de_zero_vai_em_informada_icms` | `informada.icms.origem=2`; com origem 0 não há `informada` | idem | idem | falha se enviar origem 0 |
| `TributacaoItemMontadorTest::test_crt_fora_de_1_e_3_falha` | exceção `crt` | idem | idem | falha se devolver array |
| `TributacaoItemMontadorTest::test_crt_1_com_csosn_fora_da_matriz_falha` | `500`/`101` recusados | idem | idem | falha se aceitar |
| `TributacaoItemMontadorTest::test_saida_valida_no_schema_tributacao_do_contrato_pinado` | cada saída da matriz valida contra o schema `Tributacao` lido de `contracts/v1.yaml` (tipos e chaves permitidas) | mesmo leitor YAML de `NotaFlowsContratoPinadoTest` | idem | falha se uma chave fora do schema for emitida |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=TributacaoItemMontadorTest` → 9 testes verdes.

**Não fazer:**
- Não calcular alíquotas/valores de ICMS/PIS/COFINS — o RTC do provedor resolve no CRT 3 e o CRT 1 não calcula (fora de escopo).
- Não enviar `csosn` no CRT 3 — o provedor trata como tributação legada informada e conflita com o modo delegado.
- Não aceitar CSOSN 101/500 "porque o provedor aceita" — exigem valores monetários que o MLP não calcula (D-1).

**Armadilhas:** P10 (nomes das chaves do contrato), P5 (o teste do schema valida o payload real, não um objeto montado à mão).

### T4.5 — Snapshot fiscal do item (contrato para a fase-5)

**Objetivo:** existir a montagem determinística e a persistência imutável do snapshot fiscal por `OrderItem`, pronta para a fase-5 consumir.

**Depende de:** T4.3, T4.4, D6, D7, D8, D10.

**Contrato:**
- `App\Actions\NotaFlows\MontarSnapshotFiscalItemAction::execute(OrderItem $item, ?VenueFiscalSettings $padroes): array` — função pura (**não persiste**, não lê `app('tenant')`): resolve (T4.3), monta tributação (T4.4) e devolve o snapshot `versao: 1` (seção 4). Lança `CatalogoFiscalIncompletoException`.
- `MontarSnapshotFiscalItemAction::executeParaTodos(Collection<int, OrderItem> $itens, ?VenueFiscalSettings $padroes): array<string, array>` — chave = id do `OrderItem`; processa **todos** os itens e, se algum falhar, lança **uma** exceção agregando as pendências de todos (nada parcial).
- `App\Support\NotaFlows\SnapshotFiscalItem::valorUnitarioComAdicionais(OrderItem $item): string` — `unit_price` + soma de `modifiers.extra_price_snapshot` (por unidade), string com 4 casas (`bcadd`, nunca `float`).
- `SnapshotFiscalItem::paraItemEmissao(array $snapshot, int $quantidade, string $valorUnitario, string $desconto = '0.00'): array` — formato da seção 4. Lança `InvalidArgumentException` se `versao` ≠ 1 ou `quantidade < 1`.
- `OrderItem::gravarSnapshotFiscal(array $snapshot, bool $substituir = false): void` — `forceFill` das duas colunas + `save()`; lança `App\Exceptions\NotaFlows\SnapshotFiscalJaGravadoException` se já existe e `$substituir === false`.
- `OrderItem::possuiSnapshotFiscal(): bool`.

**Comportamento por modo:**
- HTTP/Job em worker/Job `sync`: sem estado compartilhado; a action não persiste; `gravarSnapshotFiscal` é uma escrita única por item. Reexecução do job (retry) encontra o snapshot e a fase-5 o **reutiliza** (não chama `gravarSnapshotFiscal` com `true`).
- Erro no meio: `executeParaTodos` falha antes de devolver qualquer snapshot; a fase-5 não grava nada.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| item sem NCM efetivo | exceção sem snapshot parcial | N/A | `catalogo_fiscal_incompleto` | `MontarSnapshotFiscalItemActionTest::test_item_incompleto_lanca_e_nao_gera_snapshot` |
| 3 itens, 1 incompleto | exceção única; nenhum snapshot devolvido | N/A | idem | `MontarSnapshotFiscalItemActionTest::test_execute_para_todos_e_tudo_ou_nada` |
| segunda gravação sem `substituir` | `SnapshotFiscalJaGravadoException` | N/A | `snapshot_fiscal_ja_gravado` | `OrderItemSnapshotFiscalTest::test_segunda_gravacao_sem_substituir_lanca` |
| `versao` desconhecida em `paraItemEmissao` | `InvalidArgumentException` | N/A | N/A | `MontarSnapshotFiscalItemActionTest::test_para_item_emissao_recusa_versao_desconhecida` |

**Segurança e privilégio:** snapshot contém só dados fiscais de catálogo (sem dados de cliente/pagamento); coluna fora de `$fillable`; `gravarSnapshotFiscal` é o único escritor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `MontarSnapshotFiscalItemActionTest::test_snapshot_v1_tem_as_chaves_exatas` | conjunto exato de chaves da seção 4, `versao=1`, `tributacao` da matriz | `execute()` | `RefreshAllDatabases` | falha se uma chave faltar/sobrar |
| `MontarSnapshotFiscalItemActionTest::test_descricao_inclui_variacao_e_trunca_em_120_multibyte` | `Nome - Variação`, 120 chars com acentos, sem `\n` | produto 200 chars com acentos | idem | falha se usar `substr` |
| `MontarSnapshotFiscalItemActionTest::test_codigo_e_o_uuid_do_produto_ou_do_combo` | `codigo` = id | produto e combo | idem | falha se usar variação |
| `MontarSnapshotFiscalItemActionTest::test_fontes_registram_item_e_padrao_venue` | `fontes` coerente | item parcial + padrões | idem | falha se não registrar |
| `MontarSnapshotFiscalItemActionTest::test_execute_nao_persiste_nada` | colunas do `OrderItem` seguem nulas | `execute()` + `fresh()` | idem | falha se gravar |
| `MontarSnapshotFiscalItemActionTest::test_item_incompleto_lanca_e_nao_gera_snapshot` | exceção | idem | idem | falha se devolver parcial |
| `MontarSnapshotFiscalItemActionTest::test_execute_para_todos_e_tudo_ou_nada` | 1 de 3 incompleto → exceção agregada | `executeParaTodos` | idem | falha se devolver 2 |
| `MontarSnapshotFiscalItemActionTest::test_valor_unitario_soma_adicionais_em_string_de_4_casas` | `10.00` + `2.50` + `0.30` → `"12.8000"` | `OrderItem` com 2 modifiers | idem | falha se usar `float` (caso `0.1+0.2`) |
| `MontarSnapshotFiscalItemActionTest::test_para_item_emissao_formata_quantidade_valor_desconto_e_gtin` | `quantidade "3.0000"`, `desconto "0.00"`, `gtin` só se presente | `paraItemEmissao` | idem | falha se enviar `gtin: null` |
| `MontarSnapshotFiscalItemActionTest::test_para_item_emissao_recusa_versao_desconhecida` | exceção | idem | idem | falha se aceitar |
| `OrderItemSnapshotFiscalTest::test_grava_snapshot_e_timestamp` | colunas gravadas e cast array | `gravarSnapshotFiscal` | idem | falha se não persistir |
| `OrderItemSnapshotFiscalTest::test_segunda_gravacao_sem_substituir_lanca` | exceção e snapshot original intacto | idem | idem | falha se sobrescrever |
| `OrderItemSnapshotFiscalTest::test_substituir_true_troca_o_snapshot` | substituição explícita funciona | idem | idem | falha se `true` for ignorado |
| `OrderItemSnapshotFiscalTest::test_edicao_do_catalogo_nao_altera_snapshot_gravado` | trocar NCM do produto depois não muda o snapshot | edição via Action T4.7 | idem | falha se o snapshot for lido do catálogo |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='MontarSnapshotFiscalItemActionTest|OrderItemSnapshotFiscalTest'` → 14 testes verdes.

**Não fazer:**
- Não gravar o snapshot dentro de `execute()` — a decisão de quando gravar é da fase-5 (por tentativa/idempotência).
- Não usar `float` para valores monetários — somar com `bcadd` e escala 4.
- Não recalcular o snapshot em reemissão idempotente — usar o gravado; só a fase-5 pode pedir `substituir`.
- Não incluir dados do cliente/pedido (nome, CPF, pagamentos) no snapshot.

**Armadilhas:** P10 (nomes do contrato entre fases), P5/P24 (a imutabilidade é provada pelo caminho real `gravarSnapshotFiscal`), P11 (regra "não sobrescrever" tem mecanismo: exceção).

### T4.6 — Pendências do catálogo fiscal

**Objetivo:** listar produtos e combos ativos que bloqueariam a emissão, para a tela e para a sinalização em Fiscal.

**Depende de:** T4.3.

**Contrato:**
- `App\Actions\NotaFlows\ConsultarPendenciasCatalogoFiscalAction::execute(?VenueFiscalSettings $padroes): array` — devolve `array{total: int, itens: list<array{tipo: 'produto'|'combo', id: string, nome: string, campos: list<string>}>, venue: list<string>}`; `venue` lista pendências globais (`crt`; defaults ausentes). Percorre `Product` com `active=true` e `Combo` com `active=true` em lotes (`chunkById(200)`), usando o resolver. Não lança: converte `CatalogoFiscalIncompletoException` em item de pendência.
- `total` = quantidade de itens pendentes (não de campos).

**Comportamento por modo:** N/A: sem estado compartilhado (leitura do banco, sem cache).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `$padroes` nulo | todos os itens pendentes + `venue` com `crt` | N/A | N/A | `ConsultarPendenciasCatalogoFiscalActionTest::test_sem_settings_marca_tudo_pendente` |

**Segurança e privilégio:** só leitura; uso restrito às rotas fiscais (D12 fase-3); resposta contém id e nome de catálogo do próprio venue.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `ConsultarPendenciasCatalogoFiscalActionTest::test_lista_ativos_incompletos_com_campos_faltantes` | produto sem NCM aparece com `['ncm']` | `execute()` | `RefreshAllDatabases` | falha se ignorar o produto |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_ignora_produtos_e_combos_inativos` | inativo incompleto não conta | idem | idem | falha se contar inativos |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_considera_padroes_do_venue` | `ncm_padrao` preenchido zera a pendência de `ncm` | settings com padrão | idem | falha se ignorar padrões |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_inclui_combos` | combo incompleto aparece com `tipo=combo` | idem | idem | falha se só olhar produtos |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_catalogo_completo_retorna_total_zero` | caso positivo: total 0 com itens existentes (não vazio por acidente) | catálogo com 3 itens completos | idem | falha se devolver vazio por não achar itens |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_sem_settings_marca_tudo_pendente` | `venue` contém `crt` | `$padroes=null` | idem | falha se devolver 0 |
| `ConsultarPendenciasCatalogoFiscalActionTest::test_reflete_edicao_imediatamente` | após editar via Action T4.7 o total cai (sem cache) | T4.7 + `execute()` | idem | falha se houver cache |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=ConsultarPendenciasCatalogoFiscalActionTest` → 7 testes verdes.

**Não fazer:**
- Não cachear o resultado — a invalidação seria uma dívida sem dono; a varredura é barata (catálogo de centenas de linhas).
- Não contar itens inativos (D11).

**Armadilhas:** P4 (sem estático/cache entre requisições), P24 (cobertura positiva e negativa).

### T4.7 — Actions de edição do catálogo fiscal (padrões, item, combo, lote)

**Objetivo:** as únicas escritas dos campos fiscais, com auditoria e atomicidade.

**Depende de:** T4.1, T4.2, D9, D13, D14.

**Contrato:**
- `App\Actions\NotaFlows\AtualizarPadroesCatalogoFiscalAction::execute(Venue $venue, array $dados): VenueFiscalSettings` — `VenueFiscalSettings::query()->firstOrNew(['venue_id' => $venue->id])`; aplica só os 6 padrões com `fill`; **não toca** `emitente_*`, `certificado_*`, `csc_*` nem os campos da fase-3; salva; audita `notaflows.catalogo_fiscal.padroes_atualizados` (`before`/`after` com os 6 padrões).
- `AtualizarDadosFiscaisProdutoAction::execute(Product $product, array $dados): Product` e `AtualizarDadosFiscaisComboAction::execute(Combo $combo, array $dados): Combo` — `forceFill` **somente** das 7 chaves da allow-list presentes em `$dados` (chave ausente = não altera; `null` = volta a herdar), `save()`, audita (`.produto_atualizado`/`.combo_atualizado`).
- `AtualizarDadosFiscaisEmLoteAction::execute(array $alvos, array $campos): int` — devolve a quantidade alterada; transação em `DB::connection(<conexão operacional>)->transaction(...)` (D14); auditoria `.lote_atualizado` **depois** do commit com `after` = `campos` e a contagem (ids em lista truncada a 50).
- Allow-list `CatalogoFiscalRegras::CAMPOS_ITEM = ['ncm','cfop','unidade','origem','csosn','perfil_tributario','gtin']` e `CAMPOS_PADROES`.

**Comportamento por modo:**
- HTTP: Action chamada pelo controller (T4.8); lote em transação na conexão operacional.
- Erro no meio: exceção em qualquer alvo → rollback total, sem auditoria, sem alteração parcial.
- Job/CLI: N/A (sem consumidores nesta fase).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| chave fora da allow-list em `$dados` (ex.: `price`) | ignorada; nada fora dos 7 campos muda | N/A | N/A | `AtualizarDadosFiscaisProdutoActionTest::test_ignora_chaves_fora_da_allow_list` |
| lote com alvo inexistente | rollback total, exceção `ModelNotFoundException` | 404 no controller | N/A | `AtualizarDadosFiscaisEmLoteActionTest::test_lote_e_atomico_em_falha` |
| padrões em venue sem linha de settings | cria a linha (`firstOrNew`) sem exigir emitente | N/A | N/A | `AtualizarPadroesCatalogoFiscalActionTest::test_cria_linha_quando_ausente` |

**Segurança e privilégio:** autorização do middleware das rotas (`module:fiscal_note` + `role:owner,general_manager`); `forceFill` só com allow-list nominal; fora: `venue_id`, estado fiscal da fase-3, qualquer campo de cardápio. Sem dado sensível em `AuditLog`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `AtualizarPadroesCatalogoFiscalActionTest::test_cria_linha_quando_ausente` | settings criada com os padrões | `execute()` | `RefreshAllDatabases` | falha se exigir linha prévia |
| `AtualizarPadroesCatalogoFiscalActionTest::test_atualiza_sem_tocar_estado_do_emitente` | `emitente_referencia`, `csc_id`, `crt` preservados | settings com emitente cadastrado | idem | falha se zerar estado |
| `AtualizarPadroesCatalogoFiscalActionTest::test_audita_antes_e_depois` | `AuditLog` com `before`/`after` dos 6 campos | `AuditLog::query()` | idem | falha se não auditar |
| `AtualizarDadosFiscaisProdutoActionTest::test_grava_os_sete_campos_e_audita` | persistência + auditoria | `execute()` | idem | falha se um campo não gravar |
| `AtualizarDadosFiscaisProdutoActionTest::test_null_volta_a_herdar` | `ncm=null` grava nulo no campo (volta a herdar o padrão) | idem | idem | falha se manter o valor |
| `AtualizarDadosFiscaisProdutoActionTest::test_chave_ausente_nao_altera_o_campo` | só as chaves enviadas mudam | idem | idem | falha se zerar ausentes |
| `AtualizarDadosFiscaisProdutoActionTest::test_ignora_chaves_fora_da_allow_list` | `price`/`name` intactos | `execute(['price'=>1])` | idem | falha se usar `fill($dados)` |
| `AtualizarDadosFiscaisComboActionTest::test_grava_e_audita_combo` | idem para combo | `execute()` | idem | falha se não gravar |
| `AtualizarDadosFiscaisEmLoteActionTest::test_aplica_somente_os_campos_enviados_a_todos_os_alvos` | produtos e combos recebem só `cfop`; outros campos preservados | `execute()` | idem | falha se zerar os demais |
| `AtualizarDadosFiscaisEmLoteActionTest::test_lote_e_atomico_em_falha` | um alvo inexistente desfaz os demais e nenhum `AuditLog` | `execute()` com ids válidos + inválido | idem | falha se usar `DB::transaction()` da conexão `saas` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='AtualizarPadroesCatalogoFiscalActionTest|AtualizarDadosFiscaisProdutoActionTest|AtualizarDadosFiscaisComboActionTest|AtualizarDadosFiscaisEmLoteActionTest'` → 10 testes verdes.

**Não fazer:**
- Não usar `DB::transaction()` sem conexão (usa `saas`; o rollback não alcançaria `products`) — aprendizado do `AGENTS.md`.
- Não usar `$product->update($dados)` com o array do request — passa por `$fillable` (D9) e mascara bugs; usar `forceFill` com allow-list.
- Não reescrever a linha inteira de `venue_fiscal_settings` (`updateOrCreate` com todos os campos) — apaga estado do emitente.

**Armadilhas:** P11 (allow-list imposta por teste), P1/P20 (conexão correta), P8 (rollback com controle negativo).

### T4.8 — Controller, rotas e tela `FiscalCatalog.vue`

**Objetivo:** o admin do venue edita padrões, produtos e combos, vê pendências e aplica em lote, com Fiscal.vue sinalizando as pendências.

**Depende de:** T4.5, T4.6, T4.7, D12.

**Contrato:**
- `App\Http\Controllers\Settings\VenueFiscalCatalogController` com `index`, `padroes`, `atualizarProduto`, `atualizarCombo`, `lote` (rotas da seção 4; mesma proteção do grupo `settings.fiscal.`).
- Props Inertia de `Settings/FiscalCatalog`: `padroes` (os 6), `crt` (int|null), `produtos` (lista paginada 50/página: `id`, `nome`, `categoria`, `ativo`, 7 campos fiscais, `campos_pendentes`), `combos` (idem), `pendencias` (`total`, `venue`), `filtro_pendentes` (bool). Filtro `?pendentes=1` aplica-se no servidor.
- `VenueFiscalController::edit` ganha a prop `catalogo_pendencias` (`{total:int, venue:list<string>}`) — **só leitura**, sem alterar outras props; `Fiscal.vue` mostra uma linha do checklist "Catálogo fiscal: N itens pendentes" com link para `settings.fiscal.catalogo.index`.
- `FiscalCatalog.vue`: formulário de padrões; tabela com edição inline; seleção múltipla + "aplicar em lote" (máx. 200); badge de pendência por item; estados vazios; textos via `useTranslate()` (`resources/translations/{en,es,pt}/FiscalCatalog.json`, chave = frase em inglês); aviso explícito quando `crt` é nulo ("Set the tax regime (CRT) in Fiscal settings first").
- Sem `JsonResource` novo; props são arrays montados no controller (campos nominais, sem `toArray()` do model).

**Comportamento por modo:**
- HTTP: venue vem de `app('tenant')`, nunca de parâmetro; produto via route model binding na conexão do tenant; combo via `TenantScope`.
- Erro no meio: falha de Action → resposta de erro padrão do Laravel (422 por campo) sem gravar parcialmente (T4.7).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| usuário `waiter`/papel sem permissão | bloqueado | 403 | N/A | `CatalogoFiscalControllerTest::test_papel_sem_permissao_recebe_403` |
| módulo `fiscal_note` inativo | bloqueado pelo middleware | 403/redirect padrão | N/A | `CatalogoFiscalControllerTest::test_modulo_inativo_bloqueia` |
| CFOP `6102` em produto | erro de campo | 422 | `validation` | `CatalogoFiscalControllerTest::test_produto_com_cfop_interestadual_e_recusado` |
| combo de outro venue | não encontrado | 404 | N/A | `CatalogoFiscalControllerTest::test_combo_de_outro_venue_retorna_404` |
| lote com alvo inexistente | rollback, erro | 404 | N/A | `CatalogoFiscalControllerTest::test_lote_com_alvo_inexistente_nao_altera_nada` |
| `PUT /settings/fiscal` da fase-3 | padrões do catálogo preservados | 302 | N/A | `CatalogoFiscalControllerTest::test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo` |

**Segurança e privilégio:** allow-list nominal de papéis: `owner`, `general_manager` (mesmo grupo de rotas da fase-3), módulo `fiscal_note` ativo; fora: `waiter`, `kitchen`, demais papéis e usuários de outro venue. O controller nunca devolve segredos (não há nenhum no catálogo) nem campos de cardápio além de nome/categoria/ativo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CatalogoFiscalControllerTest::test_index_renderiza_inertia_com_padroes_itens_e_pendencias` | props nominais; `pendencias.total` coerente | `GET settings.fiscal.catalogo.index` | `prepararVenue` owner + módulo | falha se faltar prop |
| `CatalogoFiscalControllerTest::test_index_filtra_pendentes` | `?pendentes=1` só devolve incompletos, com completos presentes no banco | idem | idem | falha se o filtro for ignorado |
| `CatalogoFiscalControllerTest::test_papel_sem_permissao_recebe_403` | `waiter` bloqueado | HTTP | papel `waiter` | falha se o middleware sair do grupo |
| `CatalogoFiscalControllerTest::test_modulo_inativo_bloqueia` | módulo inativo bloqueado | HTTP | módulo inativo | idem |
| `CatalogoFiscalControllerTest::test_salva_padroes_do_venue` | `PUT padroes` persiste e redireciona | HTTP | owner | falha se não persistir |
| `CatalogoFiscalControllerTest::test_padroes_invalidos_retornam_422_por_campo` | `cfop_padrao=6102` → erro no campo | HTTP | owner | falha se aceitar |
| `CatalogoFiscalControllerTest::test_salva_dados_fiscais_do_produto` | `PUT produtos.update` persiste 7 campos | HTTP | owner | falha se não persistir |
| `CatalogoFiscalControllerTest::test_produto_com_cfop_interestadual_e_recusado` | 422 em `cfop` e nada gravado | HTTP | owner | falha se gravar |
| `CatalogoFiscalControllerTest::test_salva_dados_fiscais_do_combo` | persistência | HTTP | owner | idem |
| `CatalogoFiscalControllerTest::test_combo_de_outro_venue_retorna_404` | combo de outro venue (`TenantScope`) | HTTP com combo de venue B | duas venues | falha se o scope sair |
| `CatalogoFiscalControllerTest::test_lote_aplica_campos_aos_alvos` | 3 alvos recebem `cfop` | HTTP | owner | falha se aplicar só ao primeiro |
| `CatalogoFiscalControllerTest::test_lote_com_alvo_inexistente_nao_altera_nada` | rollback total | HTTP | owner | falha se parcial |
| `CatalogoFiscalControllerTest::test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo` | `PUT settings.fiscal.update` não zera os 6 padrões | HTTP | owner com padrões salvos | falha se a fase-3 passar a sobrescrever |
| `CatalogoFiscalControllerTest::test_fiscal_edit_expoe_catalogo_pendencias` | prop `catalogo_pendencias.total` em `settings.fiscal.edit` | HTTP | owner | falha se faltar a prop |
| `CatalogoFiscalControllerTest::test_rotas_do_catalogo_estao_no_grupo_protegido` | cada rota nomeada tem `module:fiscal_note` e `role:owner,general_manager` | `Route::getRoutes()` | PHPUnit | falha se uma rota ficar fora do grupo |
| `FiscalCatalogTraducoesTest::test_chaves_identicas_em_en_es_pt` | os 3 JSONs têm as mesmas chaves e nenhum valor vazio | leitura dos arquivos | PHPUnit | falha se faltar tradução |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalControllerTest|FiscalCatalogTraducoesTest'` → 16 testes verdes.
- `vendor/bin/sail artisan route:list --name=settings.fiscal.catalogo` → 5 rotas listadas.
- `vendor/bin/sail npm run build` → código de saída 0.
- `vendor/bin/sail bin pint --dirty --format agent` → sem alterações pendentes.

**Não fazer:**
- Não expor a edição fiscal nas rotas/páginas de cardápio (`Products.vue`, `products.update`) — papéis sem acesso fiscal editariam (D9).
- Não receber `venue_id` do request nem aceitar alvo sem passar por route binding/`TenantScope`.
- Não retornar o model inteiro ao Inertia (`$product->toArray()`); montar o array nominal.
- Não colocar texto em português no backend; mensagens em inglês simples traduzidas no Vue (AGENTS.md).

**Armadilhas:** P12 (CRT ausente vira aviso explícito, não valor silencioso), P14 (UUIDs do lote), P15 (mapeamento 404/422 completo).

### T4.9 — Guardas transversais e teste de ponta a ponta (catálogo → item de emissão, fake)

**Objetivo:** provar o critério do roadmap — catálogo com dados fiscais alimenta o item do payload de emissão (fake) — e impedir regressões de escopo/segurança.

**Depende de:** T4.1–T4.8.

**Contrato:**
- Nenhum código de produção novo além de ajustes mínimos de rastreabilidade. Testes de integração em `tests/Feature/NotaFlows/`.
- O teste de ponta a ponta monta itens reais (`OrderItem` com produto/variação/combo/adicionais), gera snapshots por `MontarSnapshotFiscalItemAction::executeParaTodos`, grava com `gravarSnapshotFiscal`, constrói `itens[]` por `SnapshotFiscalItem::paraItemEmissao` e envia ao `FakeNotaFlowsClient` (`POST /v1/nfce`, principal delegado) — **a fase-5 monta o resto do payload**; aqui o corpo do teste leva só `itens`.

**Comportamento por modo:** N/A: sem estado compartilhado novo (os testes exercem as classes já definidas).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| item sem NCM no pedido | **nenhuma** chamada ao provedor (fake com 0 requisições) | N/A | `catalogo_fiscal_incompleto` | `CatalogoFiscalPontaAPontaTest::test_item_sem_ncm_bloqueia_antes_de_chamar_o_provedor` |

**Segurança e privilégio:** N/A: sem nova superfície; os guardas verificam as proteções das tarefas anteriores.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CatalogoFiscalPontaAPontaTest::test_catalogo_completo_gera_itens_validos_contra_o_schema_item_emissao` | cada item enviado ao fake valida contra `ItemEmissao` de `contracts/v1.yaml` (obrigatórios e tipos) | catálogo→snapshot→`paraItemEmissao`→`FakeNotaFlowsClient` | `Http::preventStrayRequests()`; fake rebindado | falha se faltar um obrigatório do schema |
| `CatalogoFiscalPontaAPontaTest::test_item_sem_ncm_bloqueia_antes_de_chamar_o_provedor` | exceção e zero requisições no fake | idem | idem | falha se emitir parcial |
| `CatalogoFiscalPontaAPontaTest::test_crt_1_e_crt_3_geram_a_mesma_cesta_com_tributacao_diferente` | mesmos 3 itens; CRT 1 = `csosn`+CST 49; CRT 3 = `delegada` | dois `VenueFiscalSettings` | idem | falha se o CRT for ignorado |
| `CatalogoFiscalPontaAPontaTest::test_mudar_catalogo_apos_snapshot_nao_altera_o_payload_reenviado` | reconstruir `itens[]` depois de editar NCM usa o snapshot e mantém o NCM antigo | edição via Action T4.7 | idem | falha se reler do catálogo |
| `CatalogoFiscalPontaAPontaTest::test_item_com_adicionais_e_variacao_compoe_valor_e_descricao` | `valor_unitario` com adicionais; descrição com variação | pedido com variação e 2 adicionais | idem | falha se ignorar adicionais |
| `CatalogoFiscalGuardasTest::test_catalogo_nao_chama_cadastros_produtos_nem_clientes_da_notaflows` | nenhum arquivo de `app/` introduzido nesta fase referencia `/v1/produtos` ou `/v1/clientes` (varredura dos arquivos listados na seção 4) | `RecursiveDirectoryIterator` | PHPUnit | falha se alguém sincronizar `/produtos` (RD15) |
| `CatalogoFiscalGuardasTest::test_requests_do_cardapio_nao_aceitam_campos_fiscais` | `rules()` de `Store/UpdateProductRequest`, `Store/UpdateComboRequest` e `ProductVariation*Request` não contêm as 7 chaves | reflexão em `rules()` | PHPUnit | falha se um campo fiscal entrar nas regras do cardápio (D9) |
| `CatalogoFiscalGuardasTest::test_contrato_pinado_permanece_o_mesmo` | `NotaFlowsContratoPinadoTest` continua verde (SHA-256 do `v1.yaml` inalterado) | `Artisan`/classe existente | PHPUnit | falha se a spec for editada à mão |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalPontaAPontaTest|CatalogoFiscalGuardasTest'` → 8 testes verdes.
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` → suíte NotaFlows inteira verde (sem regressão das fases 1–3 e 9).

**Não fazer:**
- Não montar o payload completo da NFC-e (pagamentos, `presenca`, destinatário) aqui — é a fase-5; o teste leva só `itens`.
- Não mockar o resolver/montador no teste de ponta a ponta — o objetivo é o caminho real.

**Armadilhas:** P5 (caminho real), P7 (guarda fraco: varredura sobre a lista exata de arquivos, com caso positivo provado em outro teste), P9 (item da lista sem linha na matriz).

## 7. Ordem de execução e dependências

```
T4.1 ──▶ T4.2 ──▶ T4.3 ──▶ T4.4 ──▶ T4.5 ──┐
                    │                       ├──▶ T4.9
                    └──▶ T4.6 ──▶ T4.8 ◀── T4.7 ┘
```

- Sequencial obrigatório: T4.1 → T4.2 → T4.3.
- Paralelizável após T4.3: T4.4/T4.5 (cadeia do snapshot), T4.6 e T4.7 (T4.7 depende só de T4.1/T4.2).
- T4.8 depende de T4.5, T4.6 e T4.7; T4.9 fecha a fase.
- A fase-5 só pode começar quando T4.5 (contrato do snapshot) estiver `Implementada`; a fase-5 também depende da fase-3 (já implementada).

## 8. Critérios de saída

- [x] Colunas fiscais em `products`, `combos`, padrões em `venue_fiscal_settings` e snapshot em `order_items`, com `down()` real — verificação: `vendor/bin/sail artisan test --compact --filter='CatalogoFiscalMigrationTest|CatalogoFiscalModelTest'` → 9 testes verdes.
- [x] Nenhum campo fiscal gravável pelo cardápio (mass assignment e requests) — verificação: `...--filter='CatalogoFiscalModelTest|CatalogoFiscalGuardasTest'` → verdes; controle negativo: o teste falha ao pôr `ncm` em `Product::$fillable`.
- [x] Regras de formato (NCM, CFOP 5xxx, unidade, origem, CSOSN, GTIN com dígito) — verificação: `...--filter='CatalogoFiscalRegrasTest|CatalogoFiscalRequestsTest'` → 10 testes verdes.
- [x] Resolução item → padrão do venue com pendências completas e fail-closed — verificação: `...--filter=CatalogoFiscalResolverTest` → 10 testes verdes.
- [x] Matriz D4 implementada e válida contra o schema pinado — verificação: `...--filter=TributacaoItemMontadorTest` → 9 testes verdes.
- [x] Snapshot `versao: 1` imutável e item de emissão formatado — verificação: `...--filter='MontarSnapshotFiscalItemActionTest|OrderItemSnapshotFiscalTest'` → 14 testes verdes.
- [x] Pendências do catálogo (ativos, combos, padrões, sem cache) — verificação: `...--filter=ConsultarPendenciasCatalogoFiscalActionTest` → 7 testes verdes.
- [x] Edições com allow-list, auditoria e lote atômico na conexão operacional — verificação: `...--filter='AtualizarPadroesCatalogoFiscalActionTest|AtualizarDadosFiscaisProdutoActionTest|AtualizarDadosFiscaisComboActionTest|AtualizarDadosFiscaisEmLoteActionTest'` → 10 testes verdes.
- [x] Tela, rotas protegidas e sinalização em Fiscal.vue — verificação: `...--filter='CatalogoFiscalControllerTest|FiscalCatalogTraducoesTest'` → 16 testes verdes; `vendor/bin/sail artisan route:list --name=settings.fiscal.catalogo` → 5 rotas; `vendor/bin/sail npm run build` → saída 0.
- [x] Catálogo completo alimenta `itens[]` válido no fake e item incompleto bloqueia antes do provedor — verificação: `...--filter='CatalogoFiscalPontaAPontaTest|CatalogoFiscalGuardasTest'` → 8 testes verdes.
- [x] Sem regressão das fases anteriores — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows tests/Feature/Menu` → 0 falhas.
- [x] Suíte completa e estilo verdes — verificação: `vendor/bin/sail artisan test --compact` → 0 falhas (no mínimo os 93 testes novos); `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.
- [x] Spec e índice coerentes — verificação: `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-4-catalogo-fiscal-produtos.md --nivel grande` → sem erros.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| NCM errado/genérico gera rejeição SEFAZ ou imposto errado | sem NCM default; formato validado; pendência bloqueia emissão (D2, D7) | `CatalogoFiscalPontaAPontaTest::test_item_sem_ncm_bloqueia_antes_de_chamar_o_provedor` |
| Provedor rejeita CSOSN/CST fora do que o contrato permite | matriz fechada recusa localmente (D4) | `TributacaoItemMontadorTest::test_crt_1_com_csosn_fora_da_matriz_falha` |
| `informada.icms.origem` no CRT 3 pode ser recusado pelo provedor | só enviado se origem ≠ 0; validar em `POST /v1/tributacao/simulacoes` no smoke da fase-5 (D-4) | `TributacaoItemMontadorTest::test_crt_3_origem_diferente_de_zero_vai_em_informada_icms` (formato); smoke externo |
| Papel sem acesso fiscal escala privilégio via cardápio | campos fora de `$fillable` e dos requests do cardápio (D9) | `CatalogoFiscalModelTest::test_rota_de_cardapio_nao_altera_campos_fiscais`, `CatalogoFiscalGuardasTest::test_requests_do_cardapio_nao_aceitam_campos_fiscais` |
| Lote parcial em falha | transação na conexão operacional (D14) | `AtualizarDadosFiscaisEmLoteActionTest::test_lote_e_atomico_em_falha` |
| Edição do catálogo altera nota/reemissão já em curso | snapshot imutável (D6) | `OrderItemSnapshotFiscalTest::test_edicao_do_catalogo_nao_altera_snapshot_gravado` |
| `PUT /settings/fiscal` (fase-3) apaga padrões | action da fase-3 não grava os 6 campos | `CatalogoFiscalControllerTest::test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo` |
| Isolamento de `products` entre venues depende da conexão, não de scope | teste prova só o `TenantScope` de combos; o isolamento por conexão é coberto pelos testes de tenant existentes | `TenantScopeTest` existente + `CatalogoFiscalControllerTest::test_combo_de_outro_venue_retorna_404` |
| Cardápio grande: edição item a item inviável | lote até 200 + filtro de pendentes (D12) | `CatalogoFiscalControllerTest::test_lote_aplica_campos_aos_alvos` |

Armadilhas do catálogo que se aplicam: P1, P4, P5, P7, P8, P9, P10, P11, P12, P14, P15, P16, P17, P20, P23, P24.

## 10. Dívidas e pendências

| ID | Dívida | Dono/fase |
|---|---|---|
| D-1 | CSOSN 101 (crédito) e 500 (ST retida): exigem valores monetários no item | fase futura "tributação avançada", decisão com a NotaFlows |
| D-2 | CST de ICMS informado por produto no CRT 3 (ST, diferimento, isenção), IPI/II/imposto seletivo/ICMS-ST/partilha | fase futura; hoje tudo delegado ao RTC |
| D-3 | CFOP por canal/UF e operação interestadual | NFe 55 (fase futura) |
| D-4 | Confirmar no provedor que `informada.icms.origem` e `pis/cofins cst 04` em `informada` são aceitos (smoke via `POST /v1/tributacao/simulacoes`) | **fase-5** (smoke do gate G2) |
| D-5 | Importação CSV do catálogo fiscal; sugestão de NCM | backlog do produto |
| D-6 | Regra "uma só gravação do snapshot sem `substituir`" é imposta por exceção; **quando** a fase-5 passa `substituir=true` não é imposto aqui | **fase-5** (deve provar com teste) |
| D-7 | Isolamento de `products` por conexão não tem teste específico desta fase | coberto por testes de tenant existentes; revisar na fase-5 |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato (arquivo/classe) | Teste | Evidência |
|---|---|---|---|---|
| Criar colunas fiscais em produto/combo | T4.1 | migrations `add_fiscal_fields_to_products_table`, `..._combos_table` | `CatalogoFiscalMigrationTest::test_up_adiciona_colunas_fiscais_em_produtos_e_combos` | T4.1 → 9 passed (104 assertions) |
| Criar padrões por venue (`cfop 5102`, `UN`, origem 0, `102`) | T4.1 | migration `add_catalog_defaults_to_venue_fiscal_settings_table` | `CatalogoFiscalMigrationTest::test_up_adiciona_padroes_ao_venue_fiscal_settings_com_defaults` | T4.1 → 9 passed (104 assertions) |
| Criar colunas do snapshot no item | T4.1 | migration `add_fiscal_snapshot_to_order_items_table` | `CatalogoFiscalMigrationTest::test_up_adiciona_snapshot_em_order_items` | T4.1 → 9 passed (104 assertions) |
| Migrations idempotentes e reversíveis | T4.1 | 4 migrations | `CatalogoFiscalMigrationTest::test_up_e_idempotente`, `CatalogoFiscalMigrationTest::test_down_remove_as_colunas_sem_tocar_nas_demais` | T4.1 → 9 passed (104 assertions) |
| Campos fiscais não graváveis por mass assignment | T4.1 | `Product`, `Combo`, `OrderItem` | `CatalogoFiscalModelTest::test_produto_ignora_campos_fiscais_em_mass_assignment`, `CatalogoFiscalModelTest::test_combo_ignora_campos_fiscais_em_mass_assignment`, `CatalogoFiscalModelTest::test_order_item_snapshot_fora_do_fillable_e_cast_array` | T4.1 → 9 passed (104 assertions) |
| Cardápio não altera dados fiscais | T4.1, T4.9 | `UpdateProductAction`, requests do cardápio | `CatalogoFiscalModelTest::test_rota_de_cardapio_nao_altera_campos_fiscais`, `CatalogoFiscalGuardasTest::test_requests_do_cardapio_nao_aceitam_campos_fiscais` | T4.1/T4.9 → 9 passed (104) + guarda verde |
| Validar NCM/CFOP/unidade/origem/CSOSN/GTIN | T4.2 | `CatalogoFiscalRegras` | `CatalogoFiscalRegrasTest::test_ncm_exige_8_digitos_e_recusa_zeros`, `test_cfop_aceita_apenas_5xxx`, `test_unidade_normaliza_para_maiusculas_e_limita_6`, `test_origem_aceita_0_a_8`, `test_csosn_aceita_somente_a_matriz_do_mlp`, `test_gtin_exige_formato_e_digito_verificador` (`CatalogoFiscalRegrasTest`) | T4.2 → 10 passed (44 assertions) |
| Validar requests de padrões e lote | T4.2 | `AtualizarPadroesCatalogoFiscalRequest`, `AtualizarDadosFiscaisItemRequest`, `AtualizarDadosFiscaisEmLoteRequest` | `CatalogoFiscalRequestsTest::test_itens_aceitam_nulos_para_herdar`, `test_padroes_exigem_cfop_unidade_origem_csosn_perfil`, `test_lote_limita_200_alvos`, `test_lote_recusa_chave_desconhecida` | T4.2 → 10 passed (44 assertions) |
| Resolver herança item → padrão do venue | T4.3 | `CatalogoFiscalResolver`, `DadosFiscaisItem` | `CatalogoFiscalResolverTest::test_item_completo_usa_fonte_item`, `test_item_vazio_herda_padroes_do_venue`, `test_item_sobrepoe_padrao`, `test_variacao_herda_do_produto`, `test_combo_usa_dados_do_combo` | T4.3 → 10 passed (50 assertions) |
| Falhar fechado com todas as pendências | T4.3 | `CatalogoFiscalIncompletoException` | `CatalogoFiscalResolverTest::test_sem_padroes_e_sem_dados_lista_todas_as_pendencias`, `test_crt_ausente_vira_pendencia`, `test_csosn_so_e_exigido_no_crt_1`, `test_order_item_sem_produto_nem_combo_lanca`, `test_valor_invalido_no_item_cai_para_padrao_ou_pendencia` | T4.3 → 10 passed (50 assertions) |
| Montar tributação pela matriz D4 | T4.4 | `TributacaoItemMontador` | `TributacaoItemMontadorTest::test_crt_1_padrao_usa_csosn_e_cst_49`, `test_crt_1_monofasico_usa_cst_04`, `test_crt_1_usa_csosn_do_item`, `test_crt_3_padrao_e_somente_delegada`, `test_crt_3_monofasico_informa_pis_cofins_04`, `test_crt_3_origem_diferente_de_zero_vai_em_informada_icms` | T4.4 → 9 passed (60 assertions) |
| Recusar CRT/CSOSN fora da matriz | T4.4 | `TributacaoItemMontador` | `TributacaoItemMontadorTest::test_crt_fora_de_1_e_3_falha`, `test_crt_1_com_csosn_fora_da_matriz_falha` | T4.4 → 9 passed (60 assertions) |
| Saída válida contra o schema pinado | T4.4 | `contracts/v1.yaml` | `TributacaoItemMontadorTest::test_saida_valida_no_schema_tributacao_do_contrato_pinado` | T4.4 → 9 passed (60 assertions) |
| Montar snapshot `versao: 1` | T4.5 | `MontarSnapshotFiscalItemAction` | `MontarSnapshotFiscalItemActionTest::test_snapshot_v1_tem_as_chaves_exatas`, `test_descricao_inclui_variacao_e_trunca_em_120_multibyte`, `test_codigo_e_o_uuid_do_produto_ou_do_combo`, `test_fontes_registram_item_e_padrao_venue`, `test_execute_nao_persiste_nada` | T4.5 → 15 passed (65 assertions) |
| Snapshot tudo-ou-nada | T4.5 | `executeParaTodos` | `MontarSnapshotFiscalItemActionTest::test_item_incompleto_lanca_e_nao_gera_snapshot`, `test_execute_para_todos_e_tudo_ou_nada` | T4.5 → 15 passed (65 assertions) |
| Valor unitário com adicionais e item de emissão formatado | T4.5 | `SnapshotFiscalItem` | `MontarSnapshotFiscalItemActionTest::test_valor_unitario_soma_adicionais_em_string_de_4_casas`, `test_para_item_emissao_formata_quantidade_valor_desconto_e_gtin`, `test_para_item_emissao_recusa_versao_desconhecida` | T4.5 → 15 passed (65 assertions) |
| Gravar snapshot uma vez, substituição explícita | T4.5 | `OrderItem::gravarSnapshotFiscal`, `SnapshotFiscalJaGravadoException` | `OrderItemSnapshotFiscalTest::test_grava_snapshot_e_timestamp`, `test_segunda_gravacao_sem_substituir_lanca`, `test_substituir_true_troca_o_snapshot`, `test_edicao_do_catalogo_nao_altera_snapshot_gravado` | T4.5 → 15 passed (65 assertions) |
| Listar pendências (ativos, combos, padrões, sem cache) | T4.6 | `ConsultarPendenciasCatalogoFiscalAction` | `ConsultarPendenciasCatalogoFiscalActionTest::test_lista_ativos_incompletos_com_campos_faltantes`, `test_ignora_produtos_e_combos_inativos`, `test_considera_padroes_do_venue`, `test_inclui_combos`, `test_catalogo_completo_retorna_total_zero`, `test_sem_settings_marca_tudo_pendente`, `test_reflete_edicao_imediatamente` | T4.6 → 7 passed (27 assertions) |
| Atualizar padrões sem tocar estado do emitente e auditar | T4.7 | `AtualizarPadroesCatalogoFiscalAction` | `AtualizarPadroesCatalogoFiscalActionTest::test_cria_linha_quando_ausente`, `test_atualiza_sem_tocar_estado_do_emitente`, `test_audita_antes_e_depois` | T4.7 → 10 passed (74 assertions) |
| Atualizar produto/combo com allow-list e auditar | T4.7 | `AtualizarDadosFiscaisProdutoAction`, `AtualizarDadosFiscaisComboAction` | `AtualizarDadosFiscaisProdutoActionTest::test_grava_os_sete_campos_e_audita`, `test_null_volta_a_herdar`, `test_chave_ausente_nao_altera_o_campo`, `test_ignora_chaves_fora_da_allow_list`; `AtualizarDadosFiscaisComboActionTest::test_grava_e_audita_combo` | T4.7 → 10 passed (74 assertions) |
| Aplicar em lote de forma atômica | T4.7 | `AtualizarDadosFiscaisEmLoteAction` | `AtualizarDadosFiscaisEmLoteActionTest::test_aplica_somente_os_campos_enviados_a_todos_os_alvos`, `test_lote_e_atomico_em_falha` | T4.7 → 10 passed (74 assertions) |
| Tela, rotas e gates da UI | T4.8 | `VenueFiscalCatalogController`, rotas `settings.fiscal.catalogo.*`, `FiscalCatalog.vue` | `CatalogoFiscalControllerTest::test_index_renderiza_inertia_com_padroes_itens_e_pendencias`, `test_index_filtra_pendentes`, `test_papel_sem_permissao_recebe_403`, `test_modulo_inativo_bloqueia`, `test_rotas_do_catalogo_estao_no_grupo_protegido` | T4.8 → 16 passed (448 assertions); build exit 0; 5 rotas |
| Salvar padrões, produto, combo e lote pela UI | T4.8 | controller + Actions | `CatalogoFiscalControllerTest::test_salva_padroes_do_venue`, `test_padroes_invalidos_retornam_422_por_campo`, `test_salva_dados_fiscais_do_produto`, `test_produto_com_cfop_interestadual_e_recusado`, `test_salva_dados_fiscais_do_combo`, `test_combo_de_outro_venue_retorna_404`, `test_lote_aplica_campos_aos_alvos`, `test_lote_com_alvo_inexistente_nao_altera_nada` | T4.8 → 16 passed (448 assertions) |
| Sinalizar pendências em Fiscal.vue sem quebrar a fase-3 | T4.8 | `VenueFiscalController::edit`, `Fiscal.vue` | `CatalogoFiscalControllerTest::test_fiscal_edit_expoe_catalogo_pendencias`, `test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo` | T4.8 → 16 passed (448 assertions) |
| Traduções en/es/pt | T4.8 | `resources/translations/{en,es,pt}/FiscalCatalog.json` | `FiscalCatalogTraducoesTest::test_chaves_identicas_em_en_es_pt` | T4.8 → 16 passed (448 assertions) |
| Catálogo alimenta `itens[]` válido e item incompleto bloqueia | T4.9 | testes de integração | `CatalogoFiscalPontaAPontaTest::test_catalogo_completo_gera_itens_validos_contra_o_schema_item_emissao`, `test_item_sem_ncm_bloqueia_antes_de_chamar_o_provedor`, `test_crt_1_e_crt_3_geram_a_mesma_cesta_com_tributacao_diferente`, `test_mudar_catalogo_apos_snapshot_nao_altera_o_payload_reenviado`, `test_item_com_adicionais_e_variacao_compoe_valor_e_descricao` | T4.9 → 8 passed (184 assertions) |
| Não sincronizar `/produtos` nem `/clientes` (RD15) e contrato pinado intacto | T4.9 | varredura de `app/` | `CatalogoFiscalGuardasTest::test_catalogo_nao_chama_cadastros_produtos_nem_clientes_da_notaflows`, `test_contrato_pinado_permanece_o_mesmo` | T4.9 → 8 passed (184 assertions); contratos inalterados |
| Índice do roadmap atualizado | — | `notaflows-roadmap.md` §11 | `python3 .../verificar_spec.py` (comando de aceite) | índice fase-4 → Implementada |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` verde e `vendor/bin/sail bin pint --dirty --format agent` sem pendências.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido com `verificar_spec.py --testes`).
3. Experimentos de remoção (a suíte precisa falhar): pôr `ncm` em `Product::$fillable`; trocar `forceFill` por `update($dados)` na Action do produto; substituir a transação do lote por `DB::transaction()` da conexão padrão; remover a exceção de `gravarSnapshotFiscal`; aceitar CSOSN `500` na matriz; remover `module:fiscal_note` de uma rota do catálogo.
4. Cada célula da matriz de modos de execução tem teste pelo caminho real (HTTP para o controller; classes puras nas ações; lote com falha induzida).
5. Os critérios de saída são marcados somente com evidência; o status do plano muda só aqui, pela `venus-revisa-plano`.
6. Conferir manualmente que `docs/plans/notaflows/contracts/` não foi alterado (`git diff --stat docs/plans/notaflows/contracts`) e que nenhuma rota/serviço novo chama `/v1/produtos` ou `/v1/clientes`.
