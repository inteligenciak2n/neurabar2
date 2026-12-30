# fase-3 — Configuração fiscal via API (emitente, certificado A1, série/CSC) (plano detalhado)

> **Status: Implementada** (2026-12-21; smoke fechado 2026-12-28) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Todos os critérios de saída (1–12) com evidência — ver [code review](fase-3-configuracao-fiscal-api-code-review.md).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md) (fase-3). Depende de: fase-1 e fase-2 (Implementadas; [fase-1](fase-1-conectividade-notaflows.md), [fase-2](fase-2-provisionamento-ponta-a-ponta.md)). Base normativa: RD2, RD5, RD10, RD11, RD13, RD16, contrato pinado `contracts/v1.yaml` 2.0.0, aprendizados do `AGENTS.md` (transação na conexão correta, Contract+Fake+Real, erros de backend em inglês simples traduzidos no Vue, `Venue` na conexão `saas`).

## 1. Objetivo e fora de escopo

**Objetivo:** o administrador do venue (papéis `owner`/`general_manager`) deixa o venue fiscalmente habilitado em **homologação** sem sair do Neurabar: preenche os dados fiscais, cadastra o **emitente** (com a série NFC-e), envia o **certificado A1** (PFX + senha, sem persistência) e define o **CSC** — tudo pela **credencial delegada** do venue (`NotaFlowsCredencialResolver::principalDoVenue`). Os dados fiscais ficam na conexão operacional (RD11); a tela mostra um checklist "pronto para emitir" calculado a partir da API. Os 409 naturais (`emitente_ja_cadastrado`, `certificado_ja_ativo`, `serie_ja_existe`) viram "já configurado" depois de **confirmação por leitura** (nunca por suposição).

**Fora de escopo (com a fase que absorve):**
| Item | Fase |
|---|---|
| Produção fiscal (emitentes nascem `homologacao`; o Neurabar nunca envia `ambiente`) | gate externo RD8 |
| Edição do emitente após cadastrado (`PATCH /v1/emitentes/{ref}`, corpo `PayloadGenerico` sem campos pinados) | dívida D-1 |
| Substituição/revogação/teste de certificado (`/substituir`, `/revogar`, `/testar`), renovação | dívida D-2; vencimento via webhook `certificado.vencendo` na fase-6 |
| Séries NF-e (55) e NFS-e; logotipo; `nfse` | fora do MLP (RD3) |
| Catálogo fiscal (NCM/CFOP) e gatilhos de emissão | fases 4–5 |
| Webhook (`webhooks:gerir`) | fase-6 |
| Backfill de código IBGE a partir de CEP/cidade (consulta externa) | dívida D-3 |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Cliente HTTP real/fake com `enviar(principal, método, caminho, corpo, chave, consulta, multipart)`; multipart e corpo mutuamente exclusivos; retry só com chave ou GET | existe | `app/Contracts/NotaFlows/NotaFlowsContract.php`; `app/Services/NotaFlows/NotaFlowsValidadorRequisicao.php:20-45` |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` já cobre `/v1/certificados`, `/v1/emitentes`, `/v1/emitentes/{ref}/series`; **`PUT .../csc` não exige chave** no contrato | existe | `app/Services/NotaFlows/NotaFlowsRotas.php`; `contracts/v1.yaml:1344-1360` |
| Principal delegado via resolver (único ponto de leitura do segredo), exige vínculo `ativo`; `scope` do token = 5 escopos da credencial (D7 da fase-2) | existe; **o token delegado nunca foi usado contra a API real** (premissa D-5 da fase-2) | `app/Services/NotaFlows/NotaFlowsCredencialResolver.php`; `config/notaflows.php` |
| Exceções por tipo (`NotaFlowsConflitoException`, `...ValidacaoException`, `...AcessoNegadoException`, `...NaoEncontradoException`, `...ConexaoException` e as demais) com `codigo()`, `status()`, `erros()` | existe | `ls app/Exceptions/NotaFlows` |
| Contrato: `EmitenteCadastro` obrigatórios `cnpj, razao_social, inscricao_estadual, crt(1\|3), uf, codigo_municipio(7), municipio, logradouro, numero, bairro, cep(8)`; opcionais incl. `serie_nfce`, `ultimo_numero_nfce`; resposta `{dados: Emitente}` com `referencia, ambiente, ativo, csc_configurado, series[]` | pinado | `contracts/v1.yaml:1122-1240`, schemas `EmitenteCadastro`/`Emitente` |
| Contrato: `POST /v1/certificados` multipart `arquivo`/`senha` → `{dados: Certificado}` (`referencia, titular, titular_cnpj, numero_serie, valido_ate, estado`); `GET /v1/certificados` lista; `PUT .../csc` `{id ≤6, codigo ≤64}` → 204; `POST .../series` `{modelo 55\|65, serie 0..889, ultimo_numero}` | pinado | `contracts/v1.yaml:135-252,1344-1408,2538-2690` |
| `Venue` (saas) tem `name, tax_id, street, number, complement, neighborhood, city, state, zip_code, phone` livres; **sem IE, CRT, IBGE, razão social** | existe | `app/Models/Tenant/Venue.php`; `rg -n "inscricao\|crt\|ibge" app database` → vazio |
| Padrão de model operacional: `BelongsToVenue` + `HasOperationalConnection` + `HasUuids`; migrations em `database/migrations/operational/` (ex.: `venue_settings`) | existe | `app/Models/Settings/VenueSettings.php`; `ls database/migrations/operational` |
| Settings do venue: rotas `settings.*` com `module:menu` + `role:owner,general_manager` | existe | `routes/web/operational.php:243` |
| Auditoria: `AuditLogger::record(action, auditable, before, after)` | existe | `app/Services/Audit/AuditLogger.php:25` |
| Testes NotaFlows usam `FakeNotaFlowsClient` rebindado e `Http::preventStrayRequests()`; `phpunit.xml` com `CACHE_STORE=array`, `QUEUE_CONNECTION=sync` | existe | `tests/Feature/NotaFlows/RotacionarCredencialNotaFlowsActionTest.php:42-141` |
| Mascaramento | (1) `Fake` aceita qualquer corpo; o real valida no provedor → corpos de teste vêm de fixtures espelhando o contrato; (2) `Request::file` em teste usa `UploadedFile::fake()` (tmp em disco) vs produção (tmp do PHP-FPM): a regra "PFX nunca persistido" é provada inspecionando storage e banco, não só o código; (3) cache `array` não prova lock entre processos | `phpunit.xml` |
| Dívidas herdadas | revisão da fase-2 (`fase-2-...-code-review.md`) sem pendência bloqueante para esta fase; D-5 (escopos do token delegado) é premissa validada aqui | `docs/plans/notaflows/fase-2-provisionamento-ponta-a-ponta-code-review.md` |

## 3. Decisões

| ID | Decisão | Opções | Motivo | Consequência |
|---|---|---|---|---|
| D1 (RD11) | Dados fiscais na tabela **`venue_fiscal_settings`** na conexão **operacional** (uma linha por venue, `venue_id` único), model `App\Models\Settings\VenueFiscalSettings` | colunas em `venues` (saas); `venue_settings` | RD11 pede campos fiscais na conexão operacional; tabela própria evita inflar `venue_settings` e a serialização de `Venue` | CNPJ vem de `Venue.tax_id` (somente dígitos, validado como CNPJ) — **não é duplicado**; sem CNPJ válido o cadastro falha local `venue_sem_cnpj_valido` |
| D2 | Ações separadas, cada uma com um efeito externo: `CadastrarEmitenteNotaFlowsAction` (emitente + série NFC-e embutida), `EnviarCertificadoNotaFlowsAction`, `DefinirCscNotaFlowsAction`, `ConsultarSituacaoFiscalNotaFlowsAction` (somente leitura) | uma action monolítica | PFX/CSC não são persistidos, logo o fluxo **não pode ser retomado sozinho**; o usuário repete só a etapa que falhou | checklist da tela reflete as 4 etapas |
| D3 (RD13) | Chaves de idempotência (`^[A-Za-z0-9._:-]{8,128}$`), **determinísticas e sem persistência**: emitente `neurabar:emit:{venue_id}:{hash12}` onde `hash12` = 12 primeiros hex de `sha256(json canônico do corpo)`; série `neurabar:serie:{venue_id}:{modelo}:{serie}`; certificado `neurabar:cert:{venue_id}:{hmac32}` onde `hmac32` = 32 primeiros hex de `hash_hmac('sha256', sha256(pfx).'\|'.senha, config('app.key'))` | chave aleatória; persistir chave | o provedor exige **mesmo corpo para a mesma chave** (409 `chave_idempotencia_reutilizada`): derivar do corpo faz retry idêntico virar replay (200) e corpo novo virar chave nova; HMAC com `app.key` impede inferir senha pela chave | `venue_id` UUID (36) cabe nos 128 chars; corpo alterado após cadastro cai em `emitente_ja_cadastrado` (D5) |
| D4 (RD5) | **PFX e senha nunca persistidos nem logados**: lidos do `UploadedFile` para memória, enviados em multipart (`arquivo` com `filename` fixo `certificado.pfx`, `senha`), variáveis zeradas (`unset`) após a chamada; sem `store()`/`move()`; arquivo temporário do PHP removido pelo runtime; validação local: extensão `pfx\|p12`, tamanho ≤ 100 KB (`max:100`), senha `string` 1..128, **bloqueio de log** (nenhum `Log`/`AuditLog`/exceção carrega arquivo, senha ou conteúdo do corpo) | salvar temporário criptografado para retry | RD5; retry exige novo upload (UX aceitável: falha é rara) | `AuditLog.after` só com `certificado_referencia`, `titular_cnpj`, `valido_ate`, `estado` |
| D5 | **409 natural = "já configurado" só após confirmação por leitura:** `emitente_ja_cadastrado` → `GET /v1/emitentes` (lista) e localizar emitente com mesmo CNPJ; achou → grava `emitente_referencia` e segue (`ja_configurado=true`); **não achou** → falha `emitente_inconsistente` (sem gravar). `certificado_ja_ativo` → `GET /v1/certificados` e exigir item `estado=ativo` cujo `titular_cnpj` == CNPJ do venue; achou → `ja_configurado=true`; `titular_cnpj` diferente → `certificado_cnpj_divergente`; sem ativo → `certificado_inconsistente`. `serie_ja_existe` → idem por `GET .../series` | tratar 409 como sucesso cego | intenção original incerta (roadmap); sucesso cego esconderia divergência | `ja_configurado` é exposto na resposta/UI |
| D6 | **Série NFC-e viaja no `POST /v1/emitentes`** (`serie_nfce`, `ultimo_numero_nfce`; default 1 e 0). `POST .../series` é usado só no reparo: emitente existente cujo `GET` não traz série `modelo=65` ativa | sempre POST série | doc do provedor: o POST de emitente "não cria emitente nem séries duplicados" no replay; uma chamada a menos | reparo coberto por T3.4 |
| D7 | **CSC não é persistido** (é segredo fiscal do estabelecimento): `csc_id` (≤6) e `codigo` (≤64) vão em `PUT .../csc` (204); localmente só `csc_configurado_em` e `csc_id` (não secreto, identificador). `PUT` não tem `Idempotency-Key` e o cliente nunca o repete (sem chave) → a falha é reapresentada ao usuário; PUT é naturalmente idempotente, repetir é seguro | persistir CSC criptografado | RD5 por analogia + mínimo privilégio; evita segredo extra a rotacionar | confirmação por `csc_configurado` no `GET /v1/emitentes` (T3.7) |
| D8 | Situação fiscal = **leitura ao vivo** (não cache): `GET /v1/emitentes` + `GET /v1/certificados`; "pronto para emitir" ⇔ emitente `ativo` **e** `ambiente=homologacao` (esperado no MLP) **e** série modelo 65 `ativa` **e** `csc_configurado` **e** certificado `estado=ativo` com `valido_ate` ≥ hoje. Leitura falha (rede/5xx) → resposta `indisponivel` (nunca "pronto"); a tela mostra o último estado local e o aviso | confiar só no estado local | estado local pode divergir (certificado vence, revogado no painel NotaFlows) | a fase-5 consultará `FiscalNotaPronta` por este contrato (T3.7) |
| D9 | Código IBGE (`codigo_municipio`, 7 dígitos) é **campo obrigatório informado pelo admin** (validação: 7 dígitos, prefixo = código IBGE da UF conferido por tabela local `UF → código`, SP=35); sem consulta externa (D-3). UF: 2 letras da lista das 27 UFs | consultar IBGE/ViaCEP | sem dependência externa nova | UX de erro orienta o preenchimento; 422 do provedor mapeado (D10) |
| D10 | Mapeamento de erros para a UI (`codigo` estável → mensagem em inglês simples; tradução no Vue): 422 do provedor com `erros{campo:[...]}` → erros por campo na tela (campos do formulário; campo desconhecido → erro geral `fiscal.error`); 403 `escopo_insuficiente`/`requer_usuario` → `credencial_sem_permissao`; 403 `emissao_bloqueada...`/`revendedor_suspenso`/`revendedor_encerrado` → `provedor_indisponivel_para_o_venue`; 401 persistente → `credencial_invalida` (sinaliza reprovisionamento: `ultimo_erro_codigo` do vínculo, sem tocar no segredo); 429/5xx/conexão → `provedor_indisponivel`, orientando repetir; 409 `operacao_em_andamento` → `operacao_em_andamento` (Retry-After exposto) | 500 genérico | fail-closed e acionável | tabelas dos testes por tarefa |
| D11 | Concorrência por venue: `Cache::lock('notaflows:fiscal:{venue_id}', 120)->block(5)` em **todas** as ações de escrita (emitente, certificado, CSC); falha de lock → `fiscal_em_andamento` (409 HTTP) | sem lock | duplo clique/duplo submit | mesmo padrão da fase-2 (D6) |
| D12 | Gate de acesso: rotas sob `settings.fiscal.*` com middleware `['module:fiscal_note', 'role:owner,general_manager']` (módulo `FiscalNote` já existe) + tenant ativo; permissão `venue` vem de `app('tenant')`, **nunca** de parâmetro do request | só `role` | módulo fiscal é o ativador comercial; admin só do próprio venue | usuário de outro venue ou módulo inativo → 403/redirect padrão (teste) |
| D13 | Vínculo ausente/inoperável: ações lançam `NotaFlowsProvisionamentoException` (`vinculo_inexistente`/`vinculo_em_estado_invalido`) → HTTP 409 com mensagem `fiscal_vinculo_nao_operacional` e orientação para contatar o suporte (provisionamento é da plataforma, fase-2) | provisionar sozinho | provisionamento é ação `super_admin` | tela mostra estado bloqueado |
| D14 | Smoke real (comando `notaflows:smoke-fiscal {venue}`) valida **as premissas** na primeira chamada delegada: (a) aceite do token delegado e dos 5 escopos; (b) campos exatos da resposta (raiz vs `dados`) de emitente/certificado/série/CSC; (c) replay `200` + `Idempotent-Replay: true`; (d) `GET /v1/emitentes` lista o emitente criado; (e) CSC → 204. Divergência = pare e atualize esta spec (não "adapte" o código) | só testes com fake | premissas de resposta não confirmadas na doc (`RespostaEmitente` está pinado; os demais usam o mesmo envelope) | smoke é manual, fora da suíte; resultado vai para o progress/revisão |
| D15 | Auditoria (`AuditLogger`): `notaflows.fiscal.emitente_cadastrado`, `.certificado_enviado`, `.csc_definido`; `after` só com identificadores não secretos (D4/D7). Logs `Log::info/warning` com `venue_id`, `etapa`, `codigo`, `ja_configurado`; **proibido** logar corpo, senha, PFX, CSC, `razao_social`, e-mail | log completo | RD10/§5 | teste de ausência de segredo em log e AuditLog |

Perguntas ao usuário: **nenhuma**. RD5 confirmada com as restrições D4/D5/D7. Premissas externas a validar no smoke (D14) podem exigir ajuste: se o token delegado for recusado, **parar** e devolver a decisão (reprovisionar/rotacionar via fase-2) em vez de contornar.

## 4. Modelo de dados / contratos externos

**Tabela operacional `venue_fiscal_settings`** (migration `database/migrations/operational/2026_12_22_100000_create_venue_fiscal_settings_table.php`; nome de arquivo final pode variar o timestamp, a tabela e colunas não):

| Coluna | Tipo | Notas |
|---|---|---|
| `id` | uuid PK | |
| `venue_id` | uuid unique | sem FK (conexão operacional separada do `saas`) |
| `razao_social` | string(255) null | obrigatória no cadastro |
| `nome_fantasia` | string(255) null | |
| `inscricao_estadual` | string(20) null | só dígitos ou `ISENTO` |
| `crt` | unsignedTinyInteger null | 1 ou 3 (enum do contrato) |
| `regime_pis_cofins` | string(20) null | `cumulativo`\|`nao_cumulativo`; obrigatório só com `crt=3` |
| `uf` | char(2) null | |
| `codigo_municipio` | char(7) null | |
| `municipio`, `logradouro`, `bairro` | string(120/255/120) null | |
| `numero` | string(20) null | |
| `complemento` | string(120) null | |
| `cep` | char(8) null | |
| `telefone` | string(20) null | só dígitos |
| `serie_nfce` | unsignedSmallInteger default 1 | 0..889 |
| `ultimo_numero_nfce` | unsignedInteger default 0 | 0..999999999 |
| `emitente_referencia` | uuid null | gravada só após confirmação (D5) |
| `emitente_cadastrado_em` | timestamp null | |
| `certificado_referencia` | uuid null | |
| `certificado_titular_cnpj` | string(14) null | |
| `certificado_valido_ate` | date null | |
| `certificado_enviado_em` | timestamp null | |
| `csc_id` | string(6) null | identificador, **não** o código |
| `csc_configurado_em` | timestamp null | |
| `timestamps` | | |

`down()`: `Schema::dropIfExists('venue_fiscal_settings')` (reverte de fato; dados fiscais são recriáveis pelo admin). Não editar migrations existentes (P16).

**Contrato interno novo (todas em `App\...`):**
- `App\Models\Settings\VenueFiscalSettings` (`BelongsToVenue`, `HasOperationalConnection`, `HasUuids`; `$fillable` nominal excluindo `venue_id`, `emitente_referencia`, `certificado_*`, `csc_*` — campos de estado só via `forceFill` nas Actions; `casts()` com `certificado_valido_ate => 'date'`).
- `App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi` (T3.3).
- `App\Actions\NotaFlows\{CadastrarEmitente,EnviarCertificado,DefinirCsc,ConsultarSituacaoFiscal}NotaFlowsAction` (T3.4–T3.7).
- `App\Http\Controllers\Settings\VenueFiscalController` + FormRequests + página `Settings/Fiscal.vue` (T3.8).
- `App\Console\Commands\NotaFlowsSmokeFiscalCommand` (`notaflows:smoke-fiscal`) (T3.9).

**Rotas externas (principal delegado):** `POST /v1/emitentes` (201/200 replay; 409 `emitente_ja_cadastrado`; 422), `GET /v1/emitentes`, `POST /v1/emitentes/{referencia}/series` (201/200; 409 `serie_ja_existe`; 404), `GET /v1/emitentes/{referencia}/series`, `PUT /v1/emitentes/{referencia}/csc` (204; 422), `POST /v1/certificados` (multipart; 201/200; 409 `certificado_ja_ativo`; 422), `GET /v1/certificados`. Valores de caminho (`referencia`) validados como UUID (P14).

**Rotas Neurabar (`routes/web/operational.php`, prefixo `settings`, nome `settings.fiscal.*`, middleware D12):**
| Verbo/caminho | Nome | Ação |
|---|---|---|
| `GET /settings/fiscal` | `settings.fiscal.edit` | tela (dados locais + situação ao vivo) |
| `PUT /settings/fiscal` | `settings.fiscal.update` | salva dados fiscais locais (sem chamar API) |
| `POST /settings/fiscal/emitente` | `settings.fiscal.emitente` | cadastra emitente (+série) |
| `POST /settings/fiscal/certificado` | `settings.fiscal.certificado` | upload PFX (multipart) |
| `PUT /settings/fiscal/csc` | `settings.fiscal.csc` | define CSC |
| `GET /settings/fiscal/situacao` | `settings.fiscal.situacao` | JSON da situação (D8), allow-list de campos |

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP | Worker assíncrono | Job sync dentro de requisição | CLI | Teste |
|---|---|---|---|---|---|
| Lock `notaflows:fiscal:{venue_id}` | Action adquire (`block(5)`); libera no `finally` só se adquiriu | N/A: sem job nesta fase | N/A | smoke adquire pela mesma Action; aninhamento do mesmo venue = falha `fiscal_em_andamento` (sem reentrância) | cache `array`; teste usa lock real do store |
| Token delegado (cache por `client_id`) | `TokenManager` cacheia; 401 renova 1× (fase-1) | N/A | N/A | idem | `Fake` não usa token; `NotaFlowsClientTest` já cobre; smoke prova real |
| Conexão operacional (tenant) | `SetVenueContext` define; model usa `OperationalConnection::current()`; escrita local = `update` único (sem transação multi-etapa) | N/A | N/A | `notaflows:smoke-fiscal` resolve o venue, chama `OperationalConnection` pelo resolver do tenant (usar `TenantConnectionResolver`) e **restaura** a conexão anterior no `finally` | testes fixam `operational_connection` |
| PFX/senha em memória | lidos do request; `unset` no `finally`; nunca em propriedade de objeto de vida longa | N/A | N/A | N/A (smoke usa PFX de homologação por caminho informado, lido em memória) | teste de log/DB/storage |
| Erro no meio | falha da API **antes** da gravação local = nada gravado; falha **após** resposta 2xx e antes da gravação local = reexecução é replay (D3) ou 409→confirmação (D5) | N/A | N/A | idem | testes com `Fake` programado |

Interações:
- Lock × idempotência do provedor: o lock evita concorrência local; o provedor devolve `409 operacao_em_andamento` entre processos — ambos mapeados, nenhum desfaz o outro. Teste: `fiscal_em_andamento_com_lock_ocupado`.
- Gravação local × resposta de replay: replay (200) é tratado igual a 201 (mesma gravação idempotente por `updateOrCreate` em `venue_id`); não há duplicação porque `venue_id` é único.
- Resolver × estado do vínculo: vínculo que muda para `suspenso`/`encerrado` entre as etapas torna a etapa seguinte fail-closed (`vinculo_em_estado_invalido`); nunca usa credencial em cache de vínculo anterior (resolver lê a linha a cada chamada).
- `PUT` fiscal local × emitente já cadastrado: após `emitente_referencia` definida, `PUT /settings/fiscal` rejeita mudança dos campos enviados ao emitente (D-1); coopera com T3.4.

## 6. Tarefas

### T3.1 — Camada de API fiscal (serviço sobre o contrato)

**Objetivo:** existir um único serviço que fala as 7 rotas da fase com o principal delegado, validando UUIDs e normalizando as respostas.

**Depende de:** D3, D5, D14.

**Contrato:**
- `App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi::__construct(NotaFlowsContract $cliente)`; estado zero em memória; todos os métodos recebem `NotaFlowsPrincipal $principal` (delegado) como 1º argumento.
- `criarEmitente(NotaFlowsPrincipal $p, string $chave, array $corpo): array{referencia: string, ambiente: ?string, ativo: ?bool, csc_configurado: ?bool, series: list<array{modelo:int,serie:int,ativa:bool}>, replay: bool}` — `POST /v1/emitentes`; lê recurso na raiz **ou** em `dados` (premissa D14).
- `listarEmitentes(NotaFlowsPrincipal $p): list<array<string,mixed>>` — `GET /v1/emitentes`, exige `dados` array.
- `listarSeries(NotaFlowsPrincipal $p, string $emitenteReferencia): list<array<string,mixed>>`.
- `criarSerie(NotaFlowsPrincipal $p, string $emitenteReferencia, string $chave, int $modelo, int $serie, int $ultimoNumero): array{replay: bool}` — modelo só `65` nesta fase (outro valor → `NotaFlowsRequisicaoInvalidaException` `modelo_nao_suportado`).
- `enviarCertificado(NotaFlowsPrincipal $p, string $chave, string $conteudoPfx, string $senha): array{referencia: string, titular_cnpj: ?string, valido_ate: ?string, estado: ?string, replay: bool}` — multipart `[{name:'arquivo', contents:$pfx, filename:'certificado.pfx'},{name:'senha', contents:$senha}]`.
- `listarCertificados(NotaFlowsPrincipal $p): list<array<string,mixed>>`.
- `definirCsc(NotaFlowsPrincipal $p, string $emitenteReferencia, string $id, string $codigo): void` — `PUT .../csc`; sucesso só com status 204; qualquer outro 2xx → `NotaFlowsProtocoloException` `resposta_invalida`.
- Resposta sem `referencia` UUID → `NotaFlowsProtocoloException` (`resposta_invalida`), sem vazar corpo na mensagem. Valores de caminho não-UUID → `NotaFlowsRequisicaoInvalidaException`.

**Comportamento por modo:**
- HTTP/CLI: síncrono; sem estado compartilhado.
- Erro no meio: exceções do cliente propagam inalteradas (tipadas, com `codigo()`).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `emitenteReferencia` não UUID | exceção local, sem I/O | — | `requisicao_invalida` | `NotaFlowsConfiguracaoFiscalApiTest::test_referencia_nao_uuid_falha_sem_io` |
| `criarEmitente` sem chave de formato válido | exceção local | — | `chave_idempotencia_invalida` | `...::test_chave_invalida_falha_local` |
| Resposta 201 sem `referencia` | protocolo | — | `resposta_invalida` | `...::test_resposta_sem_referencia_e_invalida` |
| `PUT csc` devolve 200 em vez de 204 | protocolo | — | `resposta_invalida` | `...::test_csc_exige_204` |
| `modelo` ≠ 65 | exceção local | — | `modelo_nao_suportado` | `...::test_modelo_diferente_de_65_falha` |

**Segurança e privilégio:** usa só principal delegado (D8 fase-2); **recusa** `NotaFlowsPrincipalTipo::Revendedor` (`LogicException`→ `NotaFlowsRequisicaoInvalidaException` `principal_invalido`) porque a credencial do revendedor não configura (`403 requer_usuario`). PFX/senha/CSC nunca em mensagem de exceção nem em log do serviço.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsConfiguracaoFiscalApiTest::test_criar_emitente_aceita_raiz_e_dados` | normaliza as duas formas | `Fake` programado (201 raiz; 200 replay em `dados`) | testing, Fake | falha se só um formato for lido |
| `...::test_replay_marca_flag` | `Idempotent-Replay: true` → `replay=true` | `Fake` repete a chave | idem | falha se flag fixa |
| `...::test_certificado_envia_multipart_arquivo_e_senha` | partes `arquivo`/`senha`, sem corpo JSON | `Http::fake` + `preventStrayRequests` com `NotaFlowsClient` real | idem | falha se usar corpo em vez de multipart |
| `...::test_revendedor_e_recusado` | principal revendedor falha | chamada direta | idem | falha se aceitar |
| `...::test_listagens_exigem_dados_array` | sem `dados` → `resposta_invalida` | `Fake` | idem | falha se devolver `[]` silencioso |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsConfiguracaoFiscalApiTest` → todos verdes (≥ 10 testes), saída 0.

**Não fazer:**
- Não aceitar principal revendedor "para facilitar o smoke" — a API responde 403 e o teste mascararia.
- Não incluir corpo/senha na mensagem da exceção — P12/segredo em log.

**Armadilhas:** P10 (nomes exatos acima), P14 (UUID no caminho), P15 (mapeamento completo no serviço), P12.

### T3.2 — Migration, model e factory dos dados fiscais

**Objetivo:** existir persistência operacional dos dados fiscais por venue, sem campos secretos.

**Depende de:** D1, D7.

**Contrato:**
- Migration operacional descrita na seção 4 (`up()` cria; `down()` `dropIfExists`).
- `App\Models\Settings\VenueFiscalSettings` (nominal na seção 4); `Venue::fiscalSettings(): HasOne` em `app/Models/Tenant/Venue.php` (padrão de `settings()`; resolve o model operacional pela conexão corrente).
- `Database\Factories\Settings\VenueFiscalSettingsFactory` (nome conforme sibling) com estado `completo()` (dados válidos de homologação) e `semEmitente()`.
- Não existe coluna para PFX, senha ou código CSC (teste de esquema).

**Comportamento por modo:**
- HTTP/CLI/Teste: conexão pela `OperationalConnection::current()`; N/A estado compartilhado novo.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| segunda linha para o mesmo `venue_id` | violação de unique | — | N/A (QueryException) | `VenueFiscalSettingsMigrationTest::test_venue_id_e_unico` |
| `fill` de `emitente_referencia` em massa | ignorado (não fillable) | — | N/A | `VenueFiscalSettingsModelTest::test_campos_de_estado_nao_sao_fillable` |

**Segurança e privilégio:** `BelongsToVenue` (TenantScope) isola por tenant; leitura/escrita só via Actions/Controller do venue.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `VenueFiscalSettingsMigrationTest::test_colunas_existem_sem_colunas_secretas` | colunas da seção 4 presentes; nenhuma coluna `pfx/senha/password/csc_codigo/csc_code` | `Schema::connection(op)->getColumnListing` | operacional de teste | falha se alguém adicionar coluna secreta |
| `...::test_venue_id_e_unico` | unique | insert duplicado | idem | falha sem o índice |
| `VenueFiscalSettingsModelTest::test_isolamento_por_tenant` | venue A não lê linha do B (ruído) | `TenantScope` com dois venues | idem | falha se `BelongsToVenue` removido |
| `...::test_campos_de_estado_nao_sao_fillable` | massa não grava estado | `create([...])` | idem | falha se fillable inclui estado |
| `...::test_rollback_remove_tabela` | `down()` reverte | `migrate:rollback --path` na operacional | idem | falha se `down()` vazio |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=VenueFiscalSettings` → verdes (≥ 5), saída 0.
- `vendor/bin/sail artisan migrate:status --database=operation_default_1 | rg venue_fiscal_settings` → `Ran`.

**Não fazer:**
- Não duplicar o CNPJ em coluna (fonte única `Venue.tax_id`) — divergência futura.
- Não editar migrations existentes.

**Armadilhas:** P16, P17 (`down()` real), P18 (nada de segredo no esquema).

### T3.3 — Validação dos dados fiscais (FormRequests e regras)

**Objetivo:** dados fiscais locais só são salvos/enviados se o formato casar com o contrato do emitente, falhando localmente antes do 422 do provedor.

**Depende de:** D1, D9, T3.2.

**Contrato:**
- `App\Http\Requests\Settings\UpdateVenueFiscalSettingsRequest` — regras: `razao_social` required string max 255; `nome_fantasia` nullable max 255; `inscricao_estadual` required `regex:/^(\d{2,14}|ISENTO)$/`; `crt` required `in:1,3`; `regime_pis_cofins` `required_if:crt,3` e `in:cumulativo,nao_cumulativo`; `uf` required `in:` 27 UFs; `codigo_municipio` required `digits:7` + regra `App\Rules\CodigoMunicipioDaUf` (2 primeiros dígitos = código IBGE da UF informada); `municipio`, `logradouro`, `bairro`, `numero` required; `cep` required `digits:8` (máscara removida em `prepareForValidation`); `telefone` nullable `digits_between:8,13`; `serie_nfce` integer 0..889; `ultimo_numero_nfce` integer 0..999999999.
- `App\Rules\CodigoMunicipioDaUf` (tabela UF→código IBGE de 27 entradas em constante da classe).
- `App\Http\Requests\Settings\SendVenueFiscalCertificateRequest` — `arquivo` required file `extensions:pfx,p12` `max:100`; `senha` required string 1..128.
- `App\Http\Requests\Settings\SetVenueFiscalCscRequest` — `csc_id` required string max 6 `regex:/^[A-Za-z0-9]+$/`; `csc_codigo` required string max 64.
- Mensagens de erro de `FormRequest` em inglês simples (convenção do projeto).

**Comportamento por modo:**
- HTTP: validação antes do controller; `senha` e `csc_codigo` **não** voltam no `old input` (`$dontFlash` inclui `senha`, `csc_codigo`, `arquivo` — verificar em `bootstrap/app.php`/Handler e adicionar se ausente).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `codigo_municipio` de SP com UF=RJ | erro de campo | 422 | N/A (erro de validação) | `UpdateVenueFiscalSettingsRequestTest::test_municipio_incompativel_com_uf` |
| `crt=3` sem `regime_pis_cofins` | erro de campo | 422 | N/A | `...::test_regime_pis_cofins_exigido_no_crt_3` |
| arquivo `.txt` ou > 100 KB | erro de campo | 422 | N/A | `SendVenueFiscalCertificateRequestTest::test_extensao_e_tamanho` |
| `csc_codigo` > 64 | erro de campo | 422 | N/A | `SetVenueFiscalCscRequestTest::test_limites` |
| `senha`/`csc_codigo` na sessão após erro | não presentes | 422 | N/A | `...::test_senha_nao_volta_no_flash` |

**Segurança e privilégio:** `authorize()` = `true` (autorização no middleware da rota, D12); **`venue_id` e `emitente_referencia` não aceitos do request** (teste de mass-assignment).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `UpdateVenueFiscalSettingsRequestTest::test_payload_valido_passa` | caso positivo | `PUT settings.fiscal.update` | owner, módulo ativo | falha se regra exagerada |
| `...::test_ie_aceita_isento_e_digitos` | IE | idem | idem | falha se só dígitos |
| `...::test_cep_com_mascara_e_normalizado` | `12.345-678` → `12345678` | idem | idem | falha sem `prepareForValidation` |
| `...::test_uf_invalida` | `XX` rejeitada | idem | idem | falha sem `in:` |
| `...::test_venue_id_do_request_e_ignorado` | mass-assignment | idem com `venue_id` de outro venue | dois venues | falha se aceitar |
| demais da tabela acima | cada erro | HTTP real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter="VenueFiscalSettingsRequest|VenueFiscalCertificateRequest|VenueFiscalCscRequest"` → verdes (≥ 12), saída 0.

**Não fazer:**
- Não validar CNPJ do request (vem do `Venue.tax_id`; validado em T3.4).
- Não aceitar `senha` por query string (apenas corpo POST).

**Armadilhas:** P14, P23 (formato com teste de formato), P12.

### T3.4 — Action de cadastro de emitente (+ série NFC-e)

**Objetivo:** cadastrar o emitente do venue na NotaFlows (com série NFC-e) de forma idempotente e confirmável, gravando `emitente_referencia` somente após confirmação.

**Depende de:** T3.1, T3.2, T3.3, D3, D5, D6, D10, D11, D13.

**Contrato:**
- `App\Actions\NotaFlows\CadastrarEmitenteNotaFlowsAction::execute(Venue $venue): array{referencia: string, ja_configurado: bool, serie_reparada: bool}`.
- Ordem: (1) adquire lock D11; (2) `principalDoVenue($venue)`; (3) carrega `VenueFiscalSettings` (ausente/incompleto → `NotaFlowsConfiguracaoFiscalException` — nova exceção em `App\Exceptions\NotaFlows\` estendendo `NotaFlowsException`, `codigo()` `fiscal_incompleto`); (4) `tax_id` do venue só dígitos + validação CNPJ (14 dígitos + verificadores) → `venue_sem_cnpj_valido`; (5) monta corpo `EmitenteCadastro` (chaves exatamente as do contrato; `serie_nfce`/`ultimo_numero_nfce` incluídos; **sem** `ambiente`); (6) chave D3; (7) `criarEmitente`; 201/200 → grava; 409 `emitente_ja_cadastrado` → confirmação por `listarEmitentes` (D5); (8) confere `series` do emitente: sem série 65 ativa → `criarSerie` (chave de série D3), 409 `serie_ja_existe` → confirma por `listarSeries`; (9) **única gravação local**: `forceFill(['emitente_referencia','emitente_cadastrado_em'])->save()`; (10) `AuditLogger` (D15) e log; (11) libera lock no `finally`.
- Emitente com `emitente_referencia` já gravada **e** confirmado no provedor → `ja_configurado=true` sem POST (consulta `listarEmitentes` primeiro).
- Exceções: as tipadas do cliente propagam; `NotaFlowsProvisionamentoException` do resolver propaga; lock ocupado → `NotaFlowsProvisionamentoException` `fiscal_em_andamento`.

**Comportamento por modo:**
- HTTP: lock + Action síncrona; resposta ao usuário por flash/JSON.
- CLI (smoke): mesma Action.
- Erro no meio: falha antes da gravação local não grava; a reexecução com o mesmo corpo gera a mesma chave (replay 200) ou cai em 409 natural → confirmação; corpo editado entre tentativas muda `hash12` → 409 natural → confirmação por CNPJ (divergência de dados não é atualizada, D-1).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem `VenueFiscalSettings` ou campo obrigatório vazio | falha local, sem I/O | 422 | `fiscal_incompleto` | `CadastrarEmitenteNotaFlowsActionTest::test_dados_incompletos_nao_chamam_api` |
| `tax_id` ausente/inválido | falha local | 422 | `venue_sem_cnpj_valido` | `...::test_cnpj_invalido_falha_local` |
| vínculo inexistente/inoperável | propaga | 409 | `vinculo_inexistente`/`vinculo_em_estado_invalido` | `...::test_vinculo_nao_operacional` |
| 422 do provedor com `erros` | propaga com campos; nada gravado | 422 | `validacao_falhou` (código do provedor) | `...::test_422_mapeia_erros_por_campo` |
| 409 `emitente_ja_cadastrado` + emitente mesmo CNPJ listado | grava referência, `ja_configurado=true` | 200 | N/A | `...::test_409_confirmado_vira_ja_configurado` |
| 409 `emitente_ja_cadastrado` e lista **sem** o CNPJ | falha, nada gravado | 409 | `emitente_inconsistente` | `...::test_409_sem_confirmacao_falha` |
| 403 `escopo_insuficiente`/`requer_usuario` | falha | 403 | `credencial_sem_permissao` | `...::test_403_escopo` |
| 401 após renovar token | falha, `ultimo_erro_codigo` não alterado aqui | 401 | `credencial_invalida` | `...::test_401_persistente` |
| 5xx/conexão após retries do cliente | falha, nada gravado | 503 | `provedor_indisponivel` | `...::test_5xx_nao_grava` |
| lock ocupado | sem I/O | 409 | `fiscal_em_andamento` | `...::test_lock_ocupado` |
| série ausente no emitente existente | `criarSerie` executa | 200 | N/A | `...::test_reparo_de_serie` |
| replay (200 + `Idempotent-Replay`) | grava igual ao 201, sem duplicar linha | 200 | N/A | `...::test_replay_nao_duplica_estado` |

**Segurança e privilégio:** apenas credencial delegada (resolver); proibido logar corpo/`razao_social`; `AuditLog.after` = `{emitente_referencia, ja_configurado}`; não altera `NotaFlowsOrganizacao`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CadastrarEmitenteNotaFlowsActionTest::test_cadastra_e_grava_referencia` | caminho feliz: corpo enviado = contrato, sem `ambiente`, chave `neurabar:emit:*` com formato válido | `Fake` rebindado; `afirmarEnviado` | testing, venue + vínculo `ativo` | falha se corpo trouxer `ambiente` ou chave fora do formato |
| `...::test_mesma_entrada_gera_mesma_chave_e_replay_nao_duplica` | duas execuções = 1 linha, mesma chave | duas chamadas | idem | falha se chave aleatória |
| `...::test_corpo_alterado_gera_nova_chave` | `hash12` muda | edição entre execuções | idem | falha se chave fixa |
| `...::test_nao_loga_nem_audita_dados_fiscais` | log e `AuditLog` sem `razao_social`/IE | `Log::spy` + leitura do `AuditLog` | idem | falha se logar corpo |
| `...::test_nao_usa_principal_revendedor` | `principal` registrado é `delegado:*` | `requisicoes()` do Fake | idem | falha se usar revendedor |
| `...::test_estado_local_so_apos_confirmacao` | erro ⇒ `emitente_referencia` nulo (ruído: outro venue com referência) | HTTP 5xx programado | dois venues | falha se gravar antes da API |
| demais da tabela acima | cada linha | Action real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=CadastrarEmitenteNotaFlowsActionTest` → todos verdes (≥ 14), saída 0.

**Não fazer:**
- Não usar `DB::transaction()` em volta de HTTP; escrita local é um único `save()` (D6 da fase-2).
- Não tratar `emitente_ja_cadastrado` como sucesso sem o `GET` — pode ser de outro CNPJ/organização.
- Não enviar `ambiente: producao`; homologação é o default do provedor (RD8).

**Armadilhas:** P1/P2 (lock sem reentrância), P12 (ausência explícita), P15 (todos os 4xx/5xx), P11 (regra do log imposta por teste).

### T3.5 — Action de envio do certificado A1 (sem persistência)

**Objetivo:** enviar o PFX+senha à NotaFlows e registrar apenas metadados não secretos, sem jamais persistir ou logar o material criptográfico.

**Depende de:** T3.1, T3.2, T3.3, T3.4 (emitente existente), D3, D4, D5, D11.

**Contrato:**
- `App\Actions\NotaFlows\EnviarCertificadoNotaFlowsAction::execute(Venue $venue, string $conteudoPfx, string $senha): array{referencia: string, titular_cnpj: ?string, valido_ate: ?string, ja_configurado: bool}`.
- O controller lê o arquivo (`$request->file('arquivo')->get()`) e passa **string**; a Action **não** recebe `UploadedFile` nem path (impede `store`).
- Pré-condição: `emitente_referencia` presente (senão `fiscal_emitente_ausente`, 409). Sem checar CNPJ do PFX localmente (não parseia o PFX).
- Chave D3 (`hmac32`); `enviarCertificado`; 201/200 → grava `certificado_referencia`, `certificado_titular_cnpj`, `certificado_valido_ate`, `certificado_enviado_em`; 409 `certificado_ja_ativo` → D5 (confirma por `listarCertificados`, exige ativo e CNPJ == `Venue.tax_id` dígitos); no `finally`: `unset($conteudoPfx, $senha)` e liberar lock.
- Resposta com `estado` ≠ `ativo` (como `vencido`) → falha `certificado_nao_ativo`, não grava.

**Comportamento por modo:**
- HTTP: conteúdo em memória durante a chamada; sem retry automático do cliente além do replay por chave (D3).
- Erro no meio: nada persistido além do estado local pós-confirmação; usuário reenvia arquivo+senha.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem emitente local | sem I/O | 409 | `fiscal_emitente_ausente` | `EnviarCertificadoNotaFlowsActionTest::test_exige_emitente` |
| 422 do provedor (senha errada/PFX inválido/CNPJ diferente) | propaga; nada gravado; mensagem sem eco da senha | 422 | código do provedor | `...::test_422_nao_vaza_senha_nem_pfx` |
| 409 `certificado_ja_ativo` + ativo do mesmo CNPJ | `ja_configurado=true`, grava metadados | 200 | N/A | `...::test_409_confirmado` |
| 409 com ativo de **outro** CNPJ | falha | 409 | `certificado_cnpj_divergente` | `...::test_409_cnpj_divergente` |
| 409 sem certificado ativo na listagem | falha | 409 | `certificado_inconsistente` | `...::test_409_sem_ativo` |
| 409 `chave_idempotencia_reutilizada` (mesmo PFX, outra senha, hmac igual impossível) | N/A: chave muda com a senha | — | — | `...::test_senha_diferente_muda_chave` |
| estado ≠ `ativo` na resposta | falha | 422 | `certificado_nao_ativo` | `...::test_certificado_vencido_nao_grava` |
| vínculo inoperável / lock / 5xx | como T3.4 | 409/503 | idem | `...::test_falhas_comuns` |

**Segurança e privilégio:** PFX/senha **nunca** em: banco (verificado por varredura das tabelas de teste), `storage/` (`Storage::fake` + `glob` em `storage_path()` antes/depois), log, `AuditLog`, exceção, resposta JSON/Inertia, flash/sessão, `failed_jobs` (sem jobs). Proibido `dispatch` de job com os dados.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `EnviarCertificadoNotaFlowsActionTest::test_envia_multipart_e_grava_metadados` | partes `arquivo`/`senha` recebidas pelo Fake; só metadados gravados | Action com `Fake` | testing | falha se gravar `senha` |
| `...::test_pfx_e_senha_nao_aparecem_em_log_banco_audit_nem_storage` | varredura de log (`Log::spy`/handler de teste), tabelas `saas`+operacional (`SELECT *` serializado) e `storage_path()`/`sys_get_temp_dir()` novos | PFX sentinela `PFXSENTINELA` e senha `SenhaSentinela!` | idem | falha se qualquer fonte contiver as sentinelas (ruído: outra execução com sentinela diferente) |
| `...::test_mesma_entrada_mesma_chave` / `test_senha_diferente_muda_chave` | D3 | duas execuções | idem | falha se chave só do PFX |
| demais da tabela | cada linha | Action real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=EnviarCertificadoNotaFlowsActionTest` → todos verdes (≥ 10), saída 0.
- `rg -n "->store\(|->storeAs\(|->move\(|Storage::" app/Actions/NotaFlows/EnviarCertificadoNotaFlowsAction.php app/Http/Controllers/Settings/VenueFiscalController.php` → sem saída (proibição imposta por comando e por `NotaFlowsSegredoPermitidoTest` estendido em T3.10).

**Não fazer:**
- Não salvar o PFX "temporariamente" para retry — retry exige novo upload (D4).
- Não logar `$request->all()` nem anexar `$request` à exceção.
- Não tratar `certificado_ja_ativo` como sucesso sem confirmar CNPJ/estado.

**Armadilhas:** P11 (regra imposta por teste e `rg`), P12, P8 (controle negativo por varredura), P5 (HTTP real em T3.8 repete a prova).

### T3.6 — Action de definição do CSC

**Objetivo:** enviar o CSC ao emitente e registrar apenas que está configurado.

**Depende de:** T3.1, T3.2, T3.3, T3.4, D7, D11.

**Contrato:**
- `App\Actions\NotaFlows\DefinirCscNotaFlowsAction::execute(Venue $venue, string $cscId, string $cscCodigo): array{csc_configurado: bool}`.
- Pré-condição `emitente_referencia` (senão `fiscal_emitente_ausente`, 409); lock D11; `definirCsc` (204); em sucesso `forceFill(['csc_id' => $cscId, 'csc_configurado_em' => now()])->save()`; `unset($cscCodigo)` no `finally`.
- 422 do provedor → propaga (campos `id`/`codigo`); 404 `emitente` → `emitente_inconsistente` (não apaga nada localmente; sinaliza).

**Comportamento por modo:**
- HTTP: sem retry automático (PUT sem chave); falha é reapresentada; PUT é idempotente por natureza, repetir manualmente é seguro.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem emitente local | sem I/O | 409 | `fiscal_emitente_ausente` | `DefinirCscNotaFlowsActionTest::test_exige_emitente` |
| 422 provedor | propaga; nada gravado | 422 | código do provedor | `...::test_422_nao_grava` |
| 404 emitente | falha | 409 | `emitente_inconsistente` | `...::test_404_emitente` |
| 5xx/conexão | falha, sem retry do cliente (assert 1 requisição) | 503 | `provedor_indisponivel` | `...::test_5xx_sem_retry_em_put` |
| resposta ≠ 204 | protocolo | 502 | `resposta_invalida` | `...::test_resposta_diferente_de_204` |

**Segurança e privilégio:** `csc_codigo` nunca em log/AuditLog/banco/resposta/flash (`$dontFlash`).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `DefinirCscNotaFlowsActionTest::test_define_e_grava_so_id_e_data` | corpo `{id,codigo}` enviado; banco sem `codigo` | `Fake` | testing | falha se gravar o código |
| `...::test_codigo_csc_nao_aparece_em_log_nem_audit` | sentinela `CSCSENTINELA` ausente | `Log::spy` + AuditLog + varredura de tabelas | idem | falha se logar |
| `...::test_put_nao_e_repetido_em_5xx` | 1 requisição | `Http::fake` 503 + cliente real | idem | falha se retry com PUT |
| demais da tabela | cada linha | Action real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=DefinirCscNotaFlowsActionTest` → verdes (≥ 7), saída 0.

**Não fazer:**
- Não persistir o `codigo` do CSC "para reexibir" na tela (D7).
- Não inventar `Idempotency-Key` no PUT (o contrato não define; header desconhecido pode falhar).

**Armadilhas:** P11, P12, P15.

### T3.7 — Situação fiscal ao vivo ("pronto para emitir")

**Objetivo:** existir uma consulta única, somente leitura, que diz o que falta para o venue emitir NFC-e, reutilizável pelas fases 5–6.

**Depende de:** T3.1, T3.2, D8.

**Contrato:**
- `App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction::execute(Venue $venue): array{pronto: bool, indisponivel: bool, emitente: array{configurado: bool, ativo: ?bool, ambiente: ?string}, serie_nfce: array{configurada: bool, ultima: ?int}, csc: array{configurado: bool}, certificado: array{ativo: bool, titular_cnpj: ?string, valido_ate: ?string, vencido: bool}, pendencias: list<string>}`.
- `pendencias` com códigos estáveis: `emitente`, `serie_nfce`, `csc`, `certificado`, `certificado_vencido`, `ambiente_inesperado`, `vinculo`.
- Lê `listarEmitentes` + `listarCertificados`; localiza emitente por `emitente_referencia` local **ou**, se ausente, por CNPJ do venue; sem lock (somente leitura); `indisponivel=true` com `pronto=false` e `pendencias=['indisponivel']` em 5xx/conexão/429/401; **não** lança nessas falhas (a tela precisa renderizar). Exceções de vínculo → `pendencias=['vinculo']`, `pronto=false`.
- `pronto` conforme D8 (`ambiente_inesperado` quando ≠ `homologacao` no MLP: bloqueia `pronto`, porque produção é gate externo RD8).

**Comportamento por modo:** HTTP/CLI síncrono; sem estado; não grava nada (nem `certificado_valido_ate`).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| provedor indisponível | `indisponivel=true`, `pronto=false` | 200 | N/A | `ConsultarSituacaoFiscalNotaFlowsActionTest::test_indisponivel_nunca_pronto` |
| vínculo inoperável | `pendencias=['vinculo']` | 200 | N/A | `...::test_vinculo_inoperavel` |
| certificado `valido_ate` no passado | `vencido=true`, `pronto=false` | 200 | N/A | `...::test_certificado_vencido` |
| emitente em `producao` | `ambiente_inesperado` | 200 | N/A | `...::test_ambiente_producao_bloqueia` |
| tudo configurado | `pronto=true` | 200 | N/A | `...::test_tudo_configurado_e_pronto` |
| só uma peça faltando (para cada uma das 4) | `pronto=false` + pendência correta | 200 | N/A | `...::test_cada_pendencia_individual` |

**Segurança e privilégio:** resposta contém só os campos da assinatura (allow-list; sem `razao_social`/IE/`numero_serie` do certificado).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `...::test_tudo_configurado_e_pronto` | positivo (não vazio) com listas reais + emitente de **outro** CNPJ como ruído | `Fake` | testing | falha se escolher emitente errado |
| `...::test_cada_pendencia_individual` | 4 cenários | `Fake` | idem | falha se `pronto` ignorar uma peça |
| `...::test_nao_grava_estado_local` | tabela inalterada | snapshot antes/depois | idem | falha se gravar |
| demais da tabela | cada linha | Action real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=ConsultarSituacaoFiscalNotaFlowsActionTest` → verdes (≥ 8), saída 0.

**Não fazer:**
- Não cachear a situação por padrão (D8: certificado pode vencer/ser revogado fora do Neurabar).
- Não devolver `pronto=true` em erro de leitura.

**Armadilhas:** P12 (ausência/erro explícitos), P4 (sem estático), P15.

### T3.8 — Controller, rotas e tela de Settings fiscal

**Objetivo:** o admin do venue executa os passos pela UI e vê o checklist, com erros por campo e sem expor segredos.

**Depende de:** T3.3–T3.7, D10, D12, D13.

**Contrato:**
- `App\Http\Controllers\Settings\VenueFiscalController` com `edit`, `update`, `emitente`, `certificado`, `csc`, `situacao` (rotas da seção 4; middleware D12). Cada ação de escrita: resolve `app('tenant')`, chama a Action, captura `NotaFlowsException`/`NotaFlowsProvisionamentoException` e devolve `back()->withErrors(['fiscal' => <mensagem em inglês>])` (+ erros por campo do 422 do provedor mapeados para os nomes do formulário) — nunca a mensagem crua do provedor com dado sensível; sucesso → `back()->with('success', 'Fiscal ... configured.')`.
- Mapeamento de `codigo` → mensagem (D10) em classe `App\Support\NotaFlowsMensagensFiscais::paraCodigo(string $codigo): string` (inglês simples, estável, testada).
- `edit` entrega props allow-list: campos fiscais locais, `cnpj` (de `Venue.tax_id`, máscara só de exibição), estado local (`emitente_cadastrado`, `certificado_valido_ate`, `csc_configurado`), `situacao` (T3.7), `vinculo_operavel` (bool); **nunca** `senha`, `csc_codigo`, `credencial_*`.
- `update` bloqueia alteração dos campos do emitente quando `emitente_referencia` existe: devolve erro `fiscal_emitente_ja_cadastrado` (D-1) — permite só `serie_nfce`/`ultimo_numero_nfce`? **Não**: também bloqueado (série vai no cadastro); `PUT` com dados idênticos é aceito (idempotente).
- Página `resources/js/Pages/Settings/Fiscal.vue` (Inertia + Vue 3, `useTranslate()`; chaves em inglês; arquivos em `resources/translations/{pt-BR,en,...}/Fiscal.json` conforme os siblings) com: formulário de dados fiscais, botão "Register issuer", upload PFX (`<input type="file" accept=".pfx,.p12">`, `autocomplete="off"` na senha, zera (define vazio; não há valor anterior a restaurar) os campos `arquivo`/`senha`/`csc_codigo` do form **sempre** após a resposta, sucesso ou erro), formulário CSC, checklist com os 4 itens + estado `indisponivel` (skeleton se deferido), link na página `Settings/Index.vue`.
- Rotas registradas em `routes/web/operational.php` dentro do grupo `settings` (D12).

**Comportamento por modo:**
- HTTP: erro de validação/exceção → redirect `back()` com erros; upload multipart; o servidor não guarda o arquivo.
- Falha no meio: nada local gravado quando API falha (T3.4–T3.6).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| usuário `waiter`/papel sem permissão | negado | 403 | N/A (middleware) | `VenueFiscalControllerTest::test_papel_sem_permissao_e_negado` |
| módulo `fiscal_note` inativo | negado | 403/redirect padrão do `module` | N/A | `...::test_modulo_inativo_e_negado` |
| `venue_id` de outro tenant no payload | ignorado; opera no tenant atual | 200 | N/A | `...::test_payload_nao_escolhe_o_venue` |
| vínculo não operacional | mensagem `fiscal_vinculo_nao_operacional` | 409→redirect com erro | `vinculo_*` | `...::test_vinculo_nao_operacional_orienta_suporte` |
| 422 do provedor | erro por campo | 422 | validação | `...::test_422_do_provedor_vira_erro_de_campo` |
| 5xx | erro `provedor_indisponivel`, form preservado exceto segredos | 503→redirect | `provedor_indisponivel` | `...::test_5xx_preserva_form_sem_segredos` |
| `senha` ausente | erro de campo | 422 | N/A | `...::test_certificado_exige_senha` |

**Segurança e privilégio:** allow-list nominal: `owner`, `general_manager` do venue ativo; exclusões: `section_manager`, `waiter`, plataforma (backoffice não opera fiscal do venue). Segredos: `senha`, `csc_codigo`, `arquivo` ausentes de props Inertia, flash, sessão, logs (teste varre resposta HTML/JSON e sessão após cada fluxo).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `VenueFiscalControllerTest::test_fluxo_completo_emitente_certificado_csc_pronto` | HTTP ponta a ponta com `Fake` → `situacao.pronto=true` | requisições reais `post/put` com `UploadedFile::fake()->createWithContent('a.pfx', 'PFXSENTINELA')` | owner, módulo ativo | falha se qualquer passo não gravar |
| `...::test_segredos_nao_vazam_em_resposta_sessao_log_banco_storage` | sentinelas `PFXSENTINELA`, `SenhaSentinela!`, `CSCSENTINELA` ausentes de respostas (incl. Inertia props), `session()->all()`, log, DB, `storage_path()` | HTTP real, três fluxos + um com erro 422 | idem | falha se `$dontFlash` removido ou props expuserem |
| `...::test_edit_expoe_apenas_allow_list` | props do `edit` sem `credencial_*`, sem `venue_id` alheio | `assertInertia` | idem | falha se expuser `vinculo` completo |
| `...::test_update_bloqueado_apos_emitente` | D-1 imposto no servidor | `PUT` após cadastro | idem | falha se permitir |
| `...::test_isolamento_entre_venues` | venue A não altera/ vê B (ruído) | dois tenants | idem | falha sem `TenantScope` |
| `NotaFlowsMensagensFiscaisTest::test_todo_codigo_mapeado_tem_mensagem_em_ingles` | cobertura da tabela D10 | unit | testing | falha com código novo sem mapeamento |
| demais da tabela | cada linha | HTTP real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter="VenueFiscalControllerTest|NotaFlowsMensagensFiscaisTest"` → verdes (≥ 14), saída 0.
- `vendor/bin/sail npm run build` → sem erro; `vendor/bin/sail artisan route:list --name=settings.fiscal` → 6 rotas.
- `rg -n "csc_codigo|senha" resources/js/Pages/Settings/Fiscal.vue` → só campos de formulário/limpeza, nenhum armazenamento em `localStorage`/`sessionStorage`/`console`: `rg -n "localStorage|sessionStorage|console\." resources/js/Pages/Settings/Fiscal.vue` → sem saída.

**Não fazer:**
- Não colocar rotas sob `Platform` (admin do venue opera, não a plataforma).
- Não reaproveitar `back()->withInput()` com os campos secretos (flash).
- Não mostrar o `uuid` da organização nem o `client_id` ao admin do venue.

**Armadilhas:** P5 (HTTP real), P6 (papel restrito no teste: `owner`/`waiter` reais), P12, P14, P23.

### T3.9 — Smoke real das premissas (D14) e atualização do contrato pinado

**Objetivo:** validar contra a API real, em homologação, as premissas externas da fase e registrar o resultado, sem rodar na suíte.

**Depende de:** T3.4–T3.7.

**Contrato:**
- `App\Console\Commands\NotaFlowsSmokeFiscalCommand` assinatura `notaflows:smoke-fiscal {venue : UUID do venue} {--pfx= : caminho do PFX de homologação} {--senha-env=NOTA_FLOWS_SMOKE_PFX_SENHA : nome da variável de ambiente com a senha} {--csc-id=} {--csc-env=NOTA_FLOWS_SMOKE_CSC : nome da variável com o código do CSC}`; senha e CSC **somente por variável de ambiente** (nunca por argumento/histórico); usa sempre o driver real e a Action de cada etapa; imprime por etapa `ok|falhou(codigo)`, `ja_configurado`, `replay`; **não imprime** valores de resposta além de `referencia` truncada e `ambiente`.
- Passos: (1) situação inicial; (2) `CadastrarEmitenteNotaFlowsAction` (**duas vezes** → exige 2ª `replay`/`ja_configurado`); (3) certificado (se `--pfx`); (4) CSC (se informado); (5) situação final; (6) sai com código ≠ 0 se alguma premissa D14(a–e) divergir.
- Recusa rodar com `APP_ENV=production` e com venue sem vínculo `ativo`.
- Atualização documental: se o smoke revelar divergência de envelope/campos, **atualizar a seção 4 e `contracts/README.md`** (pin continua 2.0.0; o contrato pinado não é editado sem novo hash).

**Comportamento por modo:** CLI; mesmas Actions (lock por venue); sem jobs.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| venue inexistente/UUID inválido | falha | — (exit 1) | `venue_invalido` | `NotaFlowsSmokeFiscalCommandTest::test_venue_invalido` |
| env de produção | recusa | — (exit 1) | `ambiente_proibido` | `...::test_recusa_producao` |
| `--pfx` ilegível ou senha-env vazia | falha antes de I/O de rede | — (exit 1) | `certificado_entrada_invalida` | `...::test_pfx_sem_senha_falha_local` |
| saída contém senha/CSC/PFX | nunca | — | N/A | `...::test_saida_nao_vaza_segredos` |

**Segurança e privilégio:** só operador com acesso ao servidor; lê segredos de env do processo; sem log de valores.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSmokeFiscalCommandTest::test_fluxo_completo_com_fake_de_driver_real_mockado` | ordem dos passos e exit 0 com `Http::fake` + `preventStrayRequests` | `artisan()` real | testing | falha se um passo for pulado |
| `...::test_saida_nao_vaza_segredos` | sentinelas ausentes do output | `expectsOutputToContain`/captura | idem | falha se imprimir |
| demais da tabela | cada linha | comando real | idem | cada um falha sem a regra |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeFiscalCommandTest` → verdes (≥ 5), saída 0.
- **Manual (gate da fase, registrado no progress/revisão, não na suíte):** `vendor/bin/sail artisan notaflows:smoke-fiscal <venue-homologacao> --pfx=<arquivo>` com variáveis exportadas → exit 0 e a linha final `pronto: sim`; resultado sem divergências D14(a–e).

**Não fazer:**
- Não rodar o smoke contra produção nem com certificado real de cliente.
- Não passar senha/CSC como argumento de linha de comando.

**Armadilhas:** P11, P19 (default seguro: recusa produção), P21 (smoke reproduzível, variáveis documentadas).

### T3.10 — Guardas transversais (segredo permitido, contrato, rastreabilidade)

**Objetivo:** impor por teste as regras "só documentadas" (sem persistência/log de PFX/senha/CSC; rotas que exigem chave; delegado nas ações fiscais).

**Depende de:** T3.4–T3.8.

**Contrato:**
- Estender `tests/Feature/NotaFlows/NotaFlowsSegredoPermitidoTest.php`: (a) nenhum arquivo em `app/Actions/NotaFlows/*Fiscal*|Certificado*|Csc*|Emitente*` e `VenueFiscalController` contém `->store(`, `->storeAs(`, `->move(`, `Storage::`, `Log::.*(senha|pfx|csc|razao)` , `$request->all()`; (b) só `NotaFlowsCredencialResolver` lê `credencial_secret` (já existente) continua verde; (c) as Actions fiscais obtêm o principal **somente** por `NotaFlowsCredencialResolver` (sem `NotaFlowsPrincipal::delegado(` nelas).
- Estender `NotaFlowsContratoPinadoTest`: as 3 rotas desta fase com chave (`/v1/certificados`, `/v1/emitentes`, `/v1/emitentes/{ref}/series`) continuam em `EXIGEM_CHAVE_IDEMPOTENCIA` **e** `PUT .../csc` **não** (conferido contra o YAML pinado, `parameters` ausente).
- `$dontFlash` contém `senha`, `csc_codigo`, `arquivo` (teste em `VenueFiscalControllerTest`).

**Comportamento por modo:** N/A: testes estáticos.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código HTTP | `codigo` | Teste |
|---|---|---|---|---|
| nova Action fiscal que usa `->store(` | teste falha | — | N/A | `NotaFlowsSegredoPermitidoTest::test_acoes_fiscais_nao_persistem_arquivos` |
| Action fiscal que monta principal à mão | teste falha | — | N/A | `...::test_acoes_fiscais_usam_resolver` |
| rota de configuração sem chave no pin | teste falha | — | N/A | `NotaFlowsContratoPinadoTest::test_rotas_fiscais_exigem_chave_e_csc_nao` |

**Segurança e privilégio:** N/A: sem runtime.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSegredoPermitidoTest::test_acoes_fiscais_nao_persistem_arquivos` | varredura de código | filesystem | testing | falha se inserir `->store(` em qualquer Action fiscal (mutação manual descrita no progress) |
| `...::test_acoes_fiscais_usam_resolver` | uso do resolver | idem | idem | idem |
| `NotaFlowsContratoPinadoTest::test_rotas_fiscais_exigem_chave_e_csc_nao` | contrato × lista | parse YAML | idem | falha se lista divergir do YAML |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` → todos verdes, contagem ≥ (suíte atual da pasta) + 3 novos desta tarefa (registrar a contagem na revisão), saída 0.
- `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.

**Não fazer:**
- Não enfraquecer os testes existentes da fase-1/2 para passar.
- Não criar allowlist de arquivos que "podem" usar `store` — a regra é absoluta nas ações fiscais.

**Armadilhas:** P7 (guard fraco — exigir mutação), P11, P8, P9.

## 7. Ordem de execução e dependências

```
T3.2 ─┬─▶ T3.3 ─┐
T3.1 ─┘         ├─▶ T3.4 ─▶ T3.5 ─┐
                │          ├─▶ T3.6 ─┼─▶ T3.8 ─▶ T3.10
                └─▶ T3.7 ──────────┘      └─▶ T3.9 (smoke manual por último)
```

Paralelizáveis: T3.1 ∥ T3.2; T3.5 ∥ T3.6 ∥ T3.7 (após T3.4). T3.9 só após T3.8 (usa as mesmas Actions) e é o gate manual.

## 8. Critérios de saída

- [x] Serviço de API fiscal e Actions cobertos — verificação: `vendor/bin/sail artisan test --compact --filter="NotaFlowsConfiguracaoFiscalApiTest|CadastrarEmitenteNotaFlowsActionTest|EnviarCertificadoNotaFlowsActionTest|DefinirCscNotaFlowsActionTest|ConsultarSituacaoFiscalNotaFlowsActionTest"` → verdes (≥ 49), saída 0 — **59 passed (620 assertions)**
- [x] Persistência fiscal operacional sem coluna secreta, isolada por tenant e reversível — verificação: `vendor/bin/sail artisan test --compact --filter=VenueFiscalSettings` → verdes (≥ 5), saída 0 — **16 passed (145 assertions)**
- [x] UI/HTTP fiscal funcional e sem vazamento — verificação: `vendor/bin/sail artisan test --compact --filter="VenueFiscalControllerTest|NotaFlowsMensagensFiscaisTest|VenueFiscalSettingsRequest|VenueFiscalCertificateRequest|VenueFiscalCscRequest"` → verdes (≥ 26), saída 0 — **29 passed (694 assertions)**
- [x] PFX/senha/CSC nunca persistidos nem logados (controle negativo) — verificação: `vendor/bin/sail artisan test --compact --filter="test_pfx_e_senha_nao_aparecem|test_codigo_csc_nao_aparece|test_segredos_nao_vazam|test_acoes_fiscais_nao_persistem_arquivos"` → 4 verdes; e a mutação (inserir `->store(` numa Action fiscal) faz `test_acoes_fiscais_nao_persistem_arquivos` falhar (registrar no progress) — **4 passed (541 assertions)**; mutação registrada no progress
- [x] Contrato pinado e guardas — verificação: `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` → todos verdes, saída 0 — **279 passed (2521 assertions)**
- [x] Frontend compila — verificação: `vendor/bin/sail npm run build` → saída 0 — **✓ built (exit 0)**
- [x] Rotas registradas — verificação: `vendor/bin/sail artisan route:list --name=settings.fiscal` → 6 rotas — **6 rotas**
- [x] Smoke manual em homologação sem divergências D14(a–e) (inclui primeiro uso do token delegado) — verificação: `vendor/bin/sail artisan notaflows:smoke-fiscal <venue> --pfx=<arquivo>` → exit 0, `pronto: sim`; resultado registrado na revisão — **exit 0, `pronto: sim` (2026-12-28, Sol): `situacao_inicial ok` · `emitente ok ja_configurado sim` · `emitente_repeticao ok replay sim` · `certificado ok ja_configurado sim` · `csc ok` · `situacao_final ok`; sem segredo na saída; sem divergências D14(a–e)**
- [x] Emitente e certificado consultáveis via API após configuração pela UI — verificação: `GET /v1/emitentes` e `GET /v1/certificados` (via smoke) listam o emitente e o certificado `ativo` — **primeiro uso real do token delegado comprovado nas listagens/cadastro (`emitente`/`certificado` retornados `ja_configurado: sim`, org `b15482b4-...`); `GET /v1/emitentes` e `GET /v1/certificados` resolveram pela credencial delegada no smoke**
- [x] Formatação — verificação: `vendor/bin/sail bin pint --dirty --format agent` → sem pendências — **passed**
- [x] Suíte completa sem regressão — verificação: `vendor/bin/sail artisan test --compact` → saída 0 (contagem final registrada na revisão; o projeto não tem `composer qa`) — **4 skipped, 1362 passed (10008 assertions)**
- [x] Documentação — `contracts/README.md` e esta spec atualizadas com o resultado do smoke — verificação: `rg -n "smoke-fiscal" docs/plans/notaflows` → ≥ 2 ocorrências — **10 ocorrências; resultado do smoke registrado na spec (critérios 8/9 e §11) e no code-review; sem divergência D14 → sem atualização de contrato (T3.9)**

Definição de pronto: todos os critérios acima marcados **com evidência** pela revisão (`venus-revisa-plano`); status só muda lá.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| PFX/senha vazam por log, sessão, exceção ou storage | D4; Actions recebem string; `$dontFlash`; guardas estáticos | `test_pfx_e_senha_nao_aparecem...`, `test_segredos_nao_vazam...`, `test_acoes_fiscais_nao_persistem_arquivos` |
| Retry com mesma chave e corpo diferente (409) | chave derivada do corpo (D3) | `test_corpo_alterado_gera_nova_chave`, `test_senha_diferente_muda_chave` |
| `certificado_ja_ativo`/`emitente_ja_cadastrado` mascara divergência | confirmação por leitura (D5) | `test_409_cnpj_divergente`, `test_409_sem_confirmacao_falha` |
| Dados fiscais inválidos (422) / IBGE ausente | validação local (T3.3) + erros por campo (D10); IBGE informado pelo admin (D9) | `test_municipio_incompativel_com_uf`, `test_422_do_provedor_vira_erro_de_campo` |
| Token delegado recusado na primeira chamada real | smoke D14 antes de qualquer outra coisa; parar e decidir (fase-2: rotação/reprovisionamento) | smoke manual (critério de saída) |
| Campo de resposta diferente do suposto (raiz vs `dados`) | serviço tolera os dois e valida `referencia`; smoke confirma | `test_criar_emitente_aceita_raiz_e_dados` |
| Certificado vence/é revogado fora do Neurabar | situação ao vivo (D8); vencimento por webhook na fase-6 | `test_certificado_vencido` |
| Emitente cadastrado com dado errado fica "preso" (sem PATCH) | bloqueio explícito + dívida D-1; mitigação operacional: suporte | `test_update_bloqueado_apos_emitente` |
| Duplo submit | lock D11 + idempotência do provedor | `test_lock_ocupado` |
| Escrita local em conexão errada (tenant) | `BelongsToVenue` + `HasOperationalConnection`; sem `DB::transaction` | `test_isolamento_por_tenant`, `test_isolamento_entre_venues` |

## 10. Dívidas e pendências

| ID | Item | Dono/fase |
|---|---|---|
| D-1 | Edição do emitente após cadastrado (`PATCH /v1/emitentes/{ref}`; contrato com `PayloadGenerico`, campos a confirmar com a NotaFlows) — **absorvido parcialmente pela fase-10**: somente o campo `ambiente` entra no PATCH; edição dos dados cadastrais continua fora | fase futura (pós-MLP) — dono: produto Neurabar |
| D-2 | Substituir/revogar/testar certificado e renovação — **absorvido parcialmente pela fase-10**: somente `POST /v1/certificados/{ref}/testar`; substituir/revogar/renovação continuam fora | fase-6 (webhook `certificado.vencendo`) + fase futura |
| D-3 | Preenchimento assistido do código IBGE (CEP/cidade) | fase futura (UX) |
| D-4 | Regra "sem log de dados fiscais" é imposta só nas Actions/Controller fiscais (varredura por padrão), não em todo o código | aceita; revisar nas fases 5–7 |
| D-5 | Tradução `pt-BR`/demais locales de `Fiscal.json` além de `en` | T3.8 cria `en` e `pt-BR`; demais locales na fase de i18n do projeto |
| D-6 | Mensagem de vínculo não operacional pede contato com suporte; fluxo de autoatendimento de reprovisionamento não existe | dívida fase-2 D-1 |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Camada de API fiscal com principal delegado | T3.1 | `NotaFlowsConfiguracaoFiscalApi` | `NotaFlowsConfiguracaoFiscalApiTest::test_revendedor_e_recusado` | 13 passed (67 assertions) |
| Normaliza raiz/`dados`, replay, multipart | T3.1 | idem | `test_criar_emitente_aceita_raiz_e_dados`, `test_replay_marca_flag`, `test_certificado_envia_multipart_arquivo_e_senha` | 13 passed (67 assertions) |
| Persistência fiscal operacional sem segredos | T3.2 | migration + `VenueFiscalSettings` | `VenueFiscalSettingsMigrationTest::test_colunas_existem_sem_colunas_secretas` | 8 passed (92 assertions) |
| Isolamento por tenant | T3.2 | `BelongsToVenue` | `VenueFiscalSettingsModelTest::test_isolamento_por_tenant` | 8 passed (92 assertions) |
| `down()` reverte | T3.2 | migration | `test_rollback_remove_tabela` | 8 passed (92 assertions) |
| Validação de dados fiscais (UF×IBGE, IE, CEP, CRT) | T3.3 | FormRequests + `CodigoMunicipioDaUf` | `UpdateVenueFiscalSettingsRequestTest::*` | 12 passed (84 assertions) |
| Senha/CSC fora do flash | T3.3 | `$dontFlash` | `test_senha_nao_volta_no_flash` | 12 passed (84 assertions) |
| Cadastrar emitente idempotente e fail-closed | T3.4 | `CadastrarEmitenteNotaFlowsAction` | `test_cadastra_e_grava_referencia`, `test_mesma_entrada_gera_mesma_chave_e_replay_nao_duplica` | 19 passed (110 assertions) |
| 409 confirmado por leitura | T3.4/T3.5 | idem | `test_409_confirmado_vira_ja_configurado`, `test_409_sem_confirmacao_falha`, `test_409_cnpj_divergente` | 19/11 passed (110/213 assertions) |
| Série NFC-e (embutida/reparo) | T3.4 | idem | `test_reparo_de_serie` | 19 passed (110 assertions) |
| Estado local só após confirmação | T3.4 | idem | `test_estado_local_so_apos_confirmacao` | 19 passed (110 assertions) |
| Certificado A1 sem persistência/log | T3.5 | `EnviarCertificadoNotaFlowsAction` | `test_pfx_e_senha_nao_aparecem_em_log_banco_audit_nem_storage` | 11 passed (213 assertions) |
| Chave do certificado depende de PFX+senha | T3.5 | idem | `test_senha_diferente_muda_chave` | 11 passed (213 assertions) |
| CSC definido sem persistir o código | T3.6 | `DefinirCscNotaFlowsAction` | `test_define_e_grava_so_id_e_data`, `test_codigo_csc_nao_aparece_em_log_nem_audit` | 8 passed (159 assertions) |
| PUT sem retry | T3.6 | cliente + Action | `test_put_nao_e_repetido_em_5xx` | 8 passed (159 assertions) |
| "Pronto para emitir" ao vivo, nunca pronto em erro | T3.7 | `ConsultarSituacaoFiscalNotaFlowsAction` | `test_indisponivel_nunca_pronto`, `test_tudo_configurado_e_pronto` | 8 passed (71 assertions) |
| UI/HTTP, gate de papel/módulo e erros por campo | T3.8 | controller + rotas + `Fiscal.vue` | `VenueFiscalControllerTest::*` | 17 passed (610 assertions) |
| Mapeamento de erros (D10) | T3.8 | `NotaFlowsMensagensFiscais` | `NotaFlowsMensagensFiscaisTest::test_todo_codigo_mapeado_tem_mensagem_em_ingles` | 3 passed |
| Segredos não vazam em resposta/sessão/log/DB/storage | T3.8 | controller | `test_segredos_nao_vazam_em_resposta_sessao_log_banco_storage` | 17 passed (610 assertions) |
| Smoke real das premissas | T3.9 | `NotaFlowsSmokeFiscalCommand` | `NotaFlowsSmokeFiscalCommandTest::*` + execução manual | 6 passed (47 assertions); **smoke real 2026-12-28 (Sol): exit 0, `pronto: sim` — `emitente ok ja_configurado sim` · `emitente_repeticao ok replay sim` · `certificado ok ja_configurado sim` · `csc ok` · sem segredo na saída; primeiro uso real do token delegado confirmado (D14 a–e)** |
| Regras só documentadas viram teste | T3.10 | `NotaFlowsSegredoPermitidoTest`, `NotaFlowsContratoPinadoTest` | `test_acoes_fiscais_nao_persistem_arquivos`, `test_acoes_fiscais_usam_resolver`, `test_rotas_fiscais_exigem_chave_e_csc_nao` | 14 passed (153 assertions); mutação `->store(` derruba o guard (registrado no progress) |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` e `vendor/bin/sail bin pint --dirty --format agent` verdes; `vendor/bin/sail npm run build` sem erro.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido com `rg -n "function test_..." tests`).
3. Cada proteção crítica passa por experimento de remoção: inserir `->store(` numa Action fiscal; remover `senha` de `$dontFlash`; trocar `hmac32` por hash só do PFX; tratar 409 sem `GET` de confirmação; ler principal revendedor — a suíte precisa falhar em cada um (registrar no progress).
4. Cada célula da matriz de modos tem teste pelo caminho real (HTTP real em T3.8; CLI em T3.9).
5. Smoke manual D14(a–e) executado em homologação e registrado; qualquer divergência reabre a spec.
6. Critérios de saída marcados somente com evidência; o status do plano muda só na revisão (`venus-revisa-plano`).
