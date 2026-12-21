# fase-1 — Conectividade NotaFlows (OAuth2 + cliente HTTP) (plano detalhado)

> **Status: Implementada** (2026-12-21) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 8).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md) (fase-1). Depende de: nenhuma fase. Base normativa: RD1, RD2, RD10 (só o princípio de segredo não logado), RD13 (formato de chave), RD16 (escopos citados, não implementados); padrão `PaymentGatewayContract` + Real + Fake (`app/Providers/AppServiceProvider.php`); aprendizados do `AGENTS.md` (contrato+fake+real; boot seguro fora de local/testing; `Http` com `PendingRequest`).

## 1. Objetivo e fora de escopo

**Objetivo:** existir, no Neurabar, uma camada de conectividade com a NotaFlows **2.0.0** que (a) obtém e cacheia tokens OAuth2 `client_credentials` para **dois tipos de principal** (revendedor e credencial delegada de um venue), (b) envia requisições HTTP à API `/api/v1` com timeouts, retry seguro e `Idempotency-Key`, (c) converte respostas `application/problem+json` em exceções tipadas e estáveis, (d) tem driver `Fake` para `local`/`testing`, (e) tem os contratos 2.0.0 pinados e um teste que impede deriva do cliente em relação a eles, e (f) tem um comando de smoke real (`/v1/status` e `GET /v1/revendedor/organizacoes`).

**Fora de escopo (com a fase que absorve):**
| Item | Fase |
|---|---|
| Tabela de vínculo venue↔organização, persistência/criptografia de credencial delegada (RD10, RD11) | fase-2 |
| Provisionar organização, credencial delegada, rotação (`POST /v1/organizacoes`, credenciais, rotação) | fase-2 |
| Emitente, certificado A1 (multipart com PFX), série/CSC | fase-3 (o cliente só precisa **suportar** `multipart` e a regra de `Idempotency-Key`) |
| Emissão/consulta/cancelamento de NFC-e, mapeamento `tPag` (RD12) | fases 5–7 |
| Receptor de webhook, HMAC | fase-6 |
| Cobrança de atacado | fase-8 |
| Métodos de domínio no contrato (`provisionar()`, `emitirNfce()`…) | cada fase os acrescenta sobre `enviar()` |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| `config/notaflows.php` | existe com só `base_url`, `client_id`, `client_secret` (revendedor); sem timeouts/retry/versão/driver | `cat config/notaflows.php` |
| Código `NotaFlows` em `app/`, `routes/`, `.env.example` | inexistente (nenhum uso da config) | `grep -rn -i notaflows app routes .env.example` → vazio |
| Padrão de integração | `PaymentGatewayContract` + `AsaasPaymentGateway`/`FakePaymentGateway`; binding em `AppServiceProvider::register()`; SMS usa binding **lazy** que lança fora de local/testing | `app/Providers/AppServiceProvider.php:40-111` |
| Padrão HTTP | `Http::baseUrl()->acceptJson()->timeout()->connectTimeout()`; reads com retry, writes nunca repetidos cegamente | `app/Services/Subscription/AsaasPaymentGateway.php:421-440` |
| Cache/fila | `.env.example`: `CACHE_STORE=database`, `QUEUE_CONNECTION=database`; produção usa Redis para cache/filas; `phpunit.xml`: `CACHE_STORE=array`, `QUEUE_CONNECTION=sync` | `.env.example:50-53`, `phpunit.xml:25-32`, `docs/implantacao-ec2.md:21` |
| Suíte | PHPUnit 11; `composer test` = `artisan config:clear` + `artisan test`; não há script `qa` | `composer.json:58-61` |
| Contrato NotaFlows | OpenAPI **2.0.0** em `https://api.nota-flows.com/docs/openapi/{v1,v1-revendedor}.yaml`; `servers[0].url = https://api.nota-flows.com/api`; **`tokenUrl = https://api.nota-flows.com/oauth/token`** (fora do prefixo `/api`); erros `application/problem+json` com `tipo,titulo,status,codigo,detalhe?,erros?`; `GET /v1/status` público (`security: []`); `GET /v1/revendedor/organizacoes` exige escopo `organizacoes:provisionar` | download em 2026-12-21 (sha256 na seção 4.5) |
| Idempotência 2.0.0 | `Idempotency-Key` obrigatória nas 7 rotas de configuração; replay → `200` + `Idempotent-Replay: true`; conflito `409` com `chave_idempotencia_reutilizada`, `operacao_em_andamento` (com `Retry-After: 1`) ou `idempotencia_recurso_indisponivel` | `v1.yaml` linhas 185/218/360/1172/1205; roadmap §4 |
| Dívidas/planos anteriores | nenhuma revisão anterior desta integração (`docs/plans/notaflows/` só tem roadmap e `token_log.md`) | `ls docs/plans/notaflows` |
| Mascaramento de problemas | (1) teste usa cache `array` e fila `sync` enquanto produção usa Redis e workers: o token manager é testado também com lock; (2) `Http::fake` sem `preventStrayRequests` deixa chamada real passar silenciosamente | `phpunit.xml`; ver D9 |

## 3. Decisões

| ID | Decisão | Opções | Motivo | Consequência |
|---|---|---|---|---|
| D1 (RD1, RD2) | **Dois principals** modelados por `NotaFlowsPrincipal` (value object imutável): `revendedor()` (lê `config`) e `delegado(string $clientId, string $clientSecret)` (fase-2 fornece os valores). O cliente **não** guarda nem persiste credencial delegada | a) cliente carrega credencial do banco; b) principal passado por chamada | (b) mantém a fase-1 sem banco e sem decidir RD10/RD11; (a) acoplaria fase-1 a fase-2 | fase-2 decripta e passa o principal; `Crypt` fica lá |
| D2 (RD2) | Token cacheado por principal, chave `notaflows:token:{sha256(base_url\|client_id)}`; **nunca** o secret na chave nem no valor logado; TTL = `min(expires_in − token_margem_segundos, 840)` s; se TTL ≤ 0 não cacheia | TTL fixo 840 vs derivado | RD2 exige TTL < 900; o provedor pode mudar `expires_in` | `expires_in` ausente/inválido → `NotaFlowsProtocolException` |
| D3 | **Single-flight:** obtenção de token sob `Cache::lock('notaflows:token-lock:{hash}', 10)->block(5)`; ao ganhar o lock, relê o cache antes de pedir token | sem lock vs lock | evita rajada de `POST /oauth/token` com N workers; trata aninhamento sem estado em memória | falha em obter o lock → segue sem lock (token duplicado é inofensivo), registrado em log `warning` sem segredo |
| D4 | Cache store configurável: `notaflows.cache_store` (`NOTA_FLOWS_CACHE_STORE`); `null` = store padrão. Produção deve definir `redis` (RD2). Store sem suporte a lock (`array`/`redis`/`database` suportam) é aceito | fixar redis vs configurável | testes usam `array`; local usa `database` | `.env.example` documenta `NOTA_FLOWS_CACHE_STORE=redis` para produção |
| D5 | **Retry** (via loop próprio, não `->retry()` genérico, para controlar a regra por método): máx. `retry_tentativas` (3) tentativas **totais**; backoff exponencial `retry_base_ms * 2^(n-1)` + jitter, teto `retry_max_ms` (5000); respeita `Retry-After` (segundos, teto 5 s). Repete: erro de conexão/timeout, `429`, `502/503/504`, e `409 operacao_em_andamento`. **Elegibilidade:** `GET`/`HEAD`, ou qualquer método **com `Idempotency-Key`** (mesma chave e mesmo corpo). `POST/PUT/PATCH/DELETE` sem chave **nunca** são repetidos | repetir tudo; só GET; regra acima | provedor garante replay seguro só com chave; repetir POST sem chave pode duplicar | `500` não é repetido (erro de lógica do provedor, não transiente) |
| D6 | **Renovação por 401:** em `401` de uma chamada autenticada, invalida o token cacheado do principal e repete **uma única vez** com token novo (mesma `Idempotency-Key`); novo `401` → `NotaFlowsAuthenticationException` | sem renovação; renovação ilimitada | token pode ser revogado/expirar antes do TTL; limite 1 impede loop | falha do endpoint `/oauth/token` com `invalid_client`/`invalid_scope`/`unauthorized_client` → `NotaFlowsAuthenticationException` (sem repetir) |
| D7 | **`Idempotency-Key` validada localmente** (fail-closed antes de qualquer I/O): formato `^[A-Za-z0-9._:-]{8,128}$` sempre que fornecida; **obrigatória** nas 7 rotas `POST` da 2.0.0 (`/v1/certificados`, `/v1/certificados/{ref}/substituir`, `/v1/emitentes`, `/v1/emitentes/{ref}/series`, `/v1/clientes`, `/v1/produtos`, `/v1/webhooks`). Ausente/inválida → `NotaFlowsRequisicaoInvalidaException` com `codigo = chave_idempotencia_ausente` / `chave_idempotencia_invalida`, **sem enviar** | validar só no provedor | economiza round-trip e evita multipart de PFX enviado à toa; formato é valor do cliente que vai a cabeçalho (P14) | lista das 7 rotas fica em constante única (`NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA`) e é conferida contra o spec pinado (T1.6) |
| D8 (RD8) | Contrato pinado: `notaflows.contract_version = '2.0.0'`; cópias dos dois YAML em `docs/plans/notaflows/contracts/` com `SHA256SUMS`; teste de contrato lê o `info.version` e confere sha256 | só texto no roadmap | “pinar” sem artefato é desejo (P11) | mudança de versão exige atualizar YAML, hash, config e passar nos testes (processo no §10) |
| D9 | Testes usam `Http::fake()` + `Http::preventStrayRequests()` e **nunca** rede real; smoke real é comando artisan manual, fora da suíte | smoke como teste `@group` | suíte determinística; segredo real não em CI | smoke é gate G1 manual (critério de saída com evidência humana) |
| D10 (AGENTS.md) | Binding **lazy** `NotaFlowsContract` → driver conforme `notaflows.driver` (`real`\|`fake`\|`null`): `null` = `fake` em local/testing e `real` nos demais. Fora de local/testing: `fake` → `RuntimeException`; `real` sem `client_id`/`client_secret`/`base_url` → `RuntimeException` (mensagem nomeia as variáveis, nunca valores) | resolver no boot (aborta tudo) | mesma escolha do SMS: não derruba o boot de quem não usa NotaFlows, mas falha na primeira resolução | local com `NOTA_FLOWS_DRIVER=real` permite o smoke |
| D11 | Exceções tipadas sob `App\Exceptions\NotaFlows\`; mensagens **nunca** contêm corpo da requisição, cabeçalho `Authorization`, secret, token nem PFX; contêm `codigo`, `status`, `titulo`, `detalhe` do problem+json (texto do provedor, truncado a 500 caracteres) | uma exceção só | fases seguintes decidem por classe e `codigo` (fail-closed por `codigo`) | mapeamento exato no §4.3 |
| D12 | Log: canal padrão, uma linha por tentativa com `metodo`, `caminho` (sem query), `status`, `duracao_ms`, `tentativa`, `codigo?`, `principal` (`revendedor` ou `delegado:{hash8 do client_id}`); proibido logar corpo, cabeçalhos, query, secret, token | log completo para depurar | segredos/PFX (P18; roadmap §10) | teste prova ausência (T1.5) |

Perguntas ao usuário: **nenhuma** — todas as decisões se inferem do roadmap, do código e dos specs. D4 (Redis em produção) e o limite de rate (`429` público 60/min, roadmap §8 fase-6) são premissas operacionais registradas no §10.

## 4. Modelo de dados / contratos externos

Sem tabelas nesta fase (a persistência vem na fase-2). Nenhuma migration.

### 4.1 Configuração (`config/notaflows.php`, valores efetivos)

| Chave | Env | Default | Observação |
|---|---|---|---|
| `driver` | `NOTA_FLOWS_DRIVER` | `null` | `null` → fake em local/testing, real nos demais; aceita `real`/`fake` |
| `base_url` | `NOTA_FLOWS_BASE_URL` | `https://api.nota-flows.com` | host **sem** `/api` |
| `api_prefix` | — | `/api` | prefixo das rotas `/v1/...` |
| `token_url` | `NOTA_FLOWS_TOKEN_URL` | `{base_url}/oauth/token` (derivado quando `null`) | **fora** do prefixo `/api` |
| `client_id` / `client_secret` | `NOTA_FLOWS_CLIENT_ID_REVENDEDOR` / `NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR` | `null` | mantidos (já existentes) |
| `contract_version` | — | `2.0.0` | pinada; não configurável por env |
| `timeout_segundos` / `connect_timeout_segundos` | `NOTA_FLOWS_TIMEOUT` / `NOTA_FLOWS_CONNECT_TIMEOUT` | `30` / `5` | |
| `retry_tentativas` / `retry_base_ms` / `retry_max_ms` | `NOTA_FLOWS_RETRY_*` | `3` / `200` / `5000` | tentativas **totais** |
| `token_margem_segundos` | — | `60` | TTL cacheado = `min(expires_in − margem, 840)` |
| `cache_store` | `NOTA_FLOWS_CACHE_STORE` | `null` | produção: `redis` |

Valores por ambiente: **local** driver fake (padrão) / real se `NOTA_FLOWS_DRIVER=real`; **testing** fake por padrão e os testes do driver real configuram `config(['notaflows.driver'=>'real', ...])` explicitamente; **produção** real obrigatório, `cache_store=redis`. `.env.example` ganha as chaves (valores vazios, segredos vazios).

### 4.2 Contrato PHP (nomes exatos)

- `App\Contracts\NotaFlows\NotaFlowsContract`
  - `status(): array` — `GET /v1/status` sem autenticação; devolve o JSON decodificado.
  - `listarOrganizacoesDoRevendedor(): array` — `GET /v1/revendedor/organizacoes` com principal revendedor; devolve o JSON decodificado.
  - `enviar(NotaFlowsPrincipal $principal, string $metodo, string $caminho, array $corpo = [], ?string $chaveIdempotencia = null, array $consulta = [], array $multipart = []): NotaFlowsResposta` — envia `/v1/...` (o prefixo `/api` é do cliente; `$caminho` começa por `/v1/`); `$corpo` vira JSON; `$multipart` (lista Laravel `[['name'=>,'contents'=>,'filename'=>?]]`) é mutuamente exclusivo com `$corpo` não vazio.
- `App\Services\NotaFlows\NotaFlowsPrincipal` (`final readonly`): `static revendedor(): self` (lê config; **não** valida credencial até o uso), `static delegado(string $clientId, string $clientSecret): self`, `tipo(): NotaFlowsPrincipalTipo` (enum `Revendedor|Delegado`), `clientId(): string`, `clientSecret(): string`, `rotulo(): string` (`revendedor` ou `delegado:{primeiros 8 chars de sha256(client_id)}`), `chaveCache(): string`. `__debugInfo()`/`__serialize()` **omitem/mascaram** `clientSecret` (impede vazamento por `var_dump`/serialização na fila).
- `App\Services\NotaFlows\NotaFlowsResposta` (`final readonly`): `status(): int`, `json(): array` (`[]` se corpo vazio), `cabecalho(string $nome): ?string`, `ehReplayIdempotente(): bool` (`Idempotent-Replay: true`).
- `App\Services\NotaFlows\NotaFlowsTokenManager`: `token(NotaFlowsPrincipal $p): string`, `invalidar(NotaFlowsPrincipal $p): void`. Lança `NotaFlowsConfiguracaoException` (credencial vazia), `NotaFlowsAutenticacaoException`, `NotaFlowsProtocoloException`, `NotaFlowsConexaoException`.
- `App\Services\NotaFlows\NotaFlowsClient implements NotaFlowsContract` (driver real); `App\Services\NotaFlows\FakeNotaFlowsClient implements NotaFlowsContract` (driver fake).
- `App\Services\NotaFlows\NotaFlowsRotas`: constante `EXIGEM_CHAVE_IDEMPOTENCIA` (7 padrões, ver D7) e `static exigeChaveIdempotencia(string $metodo, string $caminho): bool`.
- Comando: `App\Console\Commands\NotaFlowsSmokeCommand` — assinatura `notaflows:smoke`.

### 4.3 Mapeamento de erros (exceções sob `App\Exceptions\NotaFlows\`)

Base `NotaFlowsException extends RuntimeException` com `status(): ?int`, `codigo(): ?string`, `titulo(): ?string`, `detalhe(): ?string`, `erros(): array`, `retryAfter(): ?int`, `ehTransitoria(): bool`. Corpo não-problem+json em erro HTTP → `codigo = resposta_invalida`.

| Origem | Classe | `ehTransitoria()` | `codigo` |
|---|---|---|---|
| `/oauth/token` `invalid_client`/`invalid_scope`/`unauthorized_client`/401, ou 401 persistente | `NotaFlowsAutenticacaoException` | não | `oauth_*` do corpo ou `nao_autenticado` |
| credencial/URL de config vazia | `NotaFlowsConfiguracaoException` | não | `nao_configurado` |
| `chave_idempotencia_ausente`/`_invalida` locais; `$corpo`+`$multipart` juntos; caminho fora de `/v1/` | `NotaFlowsRequisicaoInvalidaException` | não | conforme D7 / `requisicao_invalida` |
| HTTP 400/422 | `NotaFlowsValidacaoException` (`erros()` preenchido do problem+json) | não | `codigo` do provedor |
| HTTP 403 | `NotaFlowsAcessoNegadoException` | não | `codigo` do provedor (ex.: `revendedor_suspenso`, `revendedor_encerrado`, `emissao_bloqueada_por_inadimplencia`, `teto_de_consumo_atingido`, `requer_usuario`) |
| HTTP 404 | `NotaFlowsNaoEncontradoException` | não | `codigo` do provedor |
| HTTP 409 | `NotaFlowsConflitoException` | só se `codigo = operacao_em_andamento` | `chave_idempotencia_reutilizada`, `operacao_em_andamento`, `idempotencia_recurso_indisponivel`, e os de negócio (`emitente_ja_cadastrado`, `certificado_ja_ativo`…) — a interpretação de negócio é da fase dona |
| HTTP 429 | `NotaFlowsLimiteException` (`retryAfter()`) | sim | `limite_requisicoes` se o provedor não enviar `codigo` |
| HTTP 5xx | `NotaFlowsServidorException` | sim para 502/503/504; **não** para 500 | `codigo` do provedor |
| timeout/conexão (`ConnectionException`) | `NotaFlowsConexaoException` | sim | `conexao` |
| 2xx com JSON inválido, `access_token` ausente, `expires_in` inválido | `NotaFlowsProtocoloException` | não | `resposta_invalida` |
| outros 4xx | `NotaFlowsException` (base) | não | `codigo` do provedor ou `resposta_invalida` |

### 4.4 Protocolo OAuth2

`POST {token_url}` `application/x-www-form-urlencoded`: `grant_type=client_credentials`, `client_id`, `client_secret` e `scope` com os escopos separados por espaço quando `config('notaflows.oauth_scope')` for string não vazia (env `NOTA_FLOWS_OAUTH_SCOPE`, default `organizacoes:provisionar notas:emitir notas:consultar`); config vazia/ausente omite o campo (correção do gate G1: sem `scope` o provedor devolve token com `scopes: []`). Resposta esperada `{access_token, token_type: "Bearer", expires_in}`. Chamadas autenticadas: `Authorization: Bearer <token>`, `Accept: application/json`, `User-Agent: Neurabar/{app.version ou "dev"} notaflows-contrato/2.0.0`. `status()` não envia `Authorization`.

### 4.5 Contratos pinados

`docs/plans/notaflows/contracts/v1.yaml`, `v1-revendedor.yaml` e `SHA256SUMS`, baixados de `https://api.nota-flows.com/docs/openapi/` em 2026-12-21, ambos `info.version: 2.0.0`:
- `v1-revendedor.yaml` sha256 `f9fa9072a04b9a5e4d79029f09b8aeef07afad05a8ef87e8ee9f511629769a64`
- `v1.yaml` sha256 `0c378b2ab173efa23d05c973aefb05a739cf4f5a0a95aa946f303c42736f274e`

(o executor deve **rebaixar** e comparar; se o hash divergir, parar e reportar mudança de contrato antes de prosseguir — não regravar o hash em silêncio.)

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP | Worker assíncrono | Job `sync` dentro de requisição | CLI | Teste |
|---|---|---|---|---|---|
| Token cacheado (cache store) | define: miss → `POST /oauth/token` sob lock; restaura: N/A (valor imutável até TTL); aninhamento: chamadas aninhadas leem o mesmo cache; erro: nada é gravado, lock liberado no `finally` | idem; token compartilhado entre workers pelo store (redis) | idem; sem estado em memória, logo nada a restaurar | idem (smoke usa o mesmo manager) | store `array`; `Cache::flush()` no `setUp` |
| Lock de single-flight | adquire com `block(5)`; libera no `finally`; falha ao adquirir → segue sem lock | idem | idem; lock é por chave, não reentrante: ninguém o segura ao chamar `enviar()` | idem | `Cache::lock` do store array |
| Invalidação por 401 | `invalidar()` apaga só a chave do principal; repete 1× | idem | idem | idem | N/A |
| Estado estático/singleton | `NotaFlowsContract` é `bind` (não singleton): nenhuma credencial delegada fica em propriedade do cliente | idem | idem | idem | `FakeNotaFlowsClient` guarda requisições **por instância**; `setUp` resolve nova instância |
| Contexto de log | linha por tentativa; sem contexto global (`Log::withContext` **não** é usado) | idem | idem: não toca o contexto da requisição | idem | `Log::spy`/handler de teste |

**Interações:** (1) *Retry × `Idempotency-Key`*: repetir só com chave/mesmo corpo evita duplicar; o retry de `401` reusa a mesma chave. Teste `reenvia_mesma_chave_e_mesmo_corpo_nos_retries`. (2) *Invalidação por 401 × lock*: invalidar e renovar ocorrem em sequência na mesma chamada; outro worker pode renovar entre as duas, o que é inofensivo (releitura do cache sob lock). (3) *Cache × múltiplos principais*: a chave é por `client_id` hasheado, então token do revendedor e de venues não se misturam; teste `tokens_de_principals_distintos_nao_se_misturam`. (4) *Fake × binding*: o fake não toca cache nem HTTP; teste de boot garante que não é usado fora de local/testing. Sem outras interações: nenhum listener, middleware ou estado global é criado.

## 6. Tarefas

### T1.1 — Configuração, `.env.example` e binding seguro

**Objetivo:** `NotaFlowsContract` resolve o driver certo por ambiente e falha fechado fora de local/testing.

**Depende de:** D1, D10.

**Contrato:**
- `config/notaflows.php` com as chaves do §4.1 (mantendo `base_url`, `client_id`, `client_secret` e seus nomes de env).
- `App\Contracts\NotaFlows\NotaFlowsContract` (§4.2) — apenas a interface.
- `AppServiceProvider::register()`: `$this->app->bind(NotaFlowsContract::class, fn () => $this->app->make($this->resolveNotaFlowsDriver()))`; `resolveNotaFlowsDriver(): string` retorna `NotaFlowsClient::class` ou `FakeNotaFlowsClient::class` (D10). Exceção: `RuntimeException` com mensagem que lista nomes de variáveis, nunca valores.
- `.env.example`: `NOTA_FLOWS_DRIVER=`, `NOTA_FLOWS_BASE_URL=https://api.nota-flows.com`, `NOTA_FLOWS_CLIENT_ID_REVENDEDOR=`, `NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR=`, `NOTA_FLOWS_CACHE_STORE=` (comentário: `redis` em produção) e demais chaves de timeout/retry comentadas.

**Comportamento por modo:** N/A: sem estado compartilhado (binding não singleton; resolução lazy).

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| env `production`, driver `fake` | `RuntimeException` na resolução | N/A (boot não aborta) | N/A | `NotaFlowsBindingTest::test_fake_recusado_fora_de_local_e_testing` |
| env `production`, driver `real`, credencial vazia | `RuntimeException` citando `NOTA_FLOWS_CLIENT_ID_REVENDEDOR`/`NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR` | N/A | N/A | `test_real_sem_credencial_falha_fora_de_local` |
| env `production`, driver `null` | resolve `NotaFlowsClient` | N/A | N/A | `test_driver_nulo_em_producao_resolve_real` |
| env `testing`, driver `null` | resolve `FakeNotaFlowsClient` | N/A | N/A | `test_driver_nulo_em_testing_resolve_fake` |
| driver desconhecido (`foo`) | `RuntimeException` | N/A | N/A | `test_driver_desconhecido_falha` |

**Segurança e privilégio:** mensagens de exceção nunca incluem o secret; `.env.example` sem segredos.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `Tests\Feature\NotaFlows\NotaFlowsBindingTest` (5 métodos acima) | seleção do driver e fail-closed | `app()->make(NotaFlowsContract::class)` com `app()['env']` trocado via `$this->app->detectEnvironment(fn () => 'production')` | testing | remover a checagem `! $isLocal` faz `test_fake_recusado_...` falhar |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsBindingTest` → 5 testes verdes.
- `vendor/bin/sail artisan config:show notaflows.contract_version` → `2.0.0`.

**Não fazer:**
- Não resolver o driver no `boot()` — derruba quem não usa NotaFlows (mesma razão do SMS).
- Não registrar como `singleton` — reteria estado entre testes/requests (P4).
- Não commitar `.env` com credenciais.

**Armadilhas:** P4, P19 (default inseguro: fake nunca é default fora de local/testing), P21.

### T1.2 — Contratos 2.0.0 pinados

**Objetivo:** os dois specs 2.0.0 existem no repositório com hash verificável.

**Depende de:** D8.

**Contrato:** arquivos `docs/plans/notaflows/contracts/v1.yaml`, `v1-revendedor.yaml`, `SHA256SUMS` (formato `sha256sum`: `<hash>  <arquivo>`), obtidos por `curl -fsS https://api.nota-flows.com/docs/openapi/<arquivo>`. Se o hash diferir do §4.5 ou `info.version` ≠ `2.0.0`: **parar e reportar** (mudança de contrato).

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| hash divergente | execução interrompida, relatar | N/A | N/A | `NotaFlowsContratoPinadoTest::test_hashes_conferem` |

**Segurança e privilégio:** specs são públicos; não contêm segredos (conferir com `grep -i secret` apenas por nomes de campo).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsContratoPinadoTest::test_hashes_conferem` | `hash_file('sha256')` de cada YAML = `SHA256SUMS` | lê os arquivos reais | testing | alterar um byte do YAML falha |
| `NotaFlowsContratoPinadoTest::test_versao_pinada_igual_a_config` | `info.version` dos dois = `config('notaflows.contract_version')` | idem | testing | trocar a config para `2.0.1` falha |

**Aceite:**
- `(cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS)` → `v1.yaml: OK` e `v1-revendedor.yaml: OK`.
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest` → verde.

**Não fazer:**
- Não editar os YAML à mão; não regravar `SHA256SUMS` para “fazer passar”.
- Não incluir `v1-admin.yaml` — não é consumido pelo Neurabar (roadmap §4).

**Armadilhas:** P11 (pinagem só em texto), P10.

### T1.3 — Exceções tipadas e leitor de problem+json

**Objetivo:** toda resposta de erro vira exceção tipada com `codigo` estável, sem vazar dados sensíveis.

**Depende de:** D11.

**Contrato:** classes do §4.3 em `App\Exceptions\NotaFlows\`; `App\Services\NotaFlows\NotaFlowsProblema::deResposta(Illuminate\Http\Client\Response $r): NotaFlowsException` — mapeia status→classe conforme a tabela; lê `codigo`, `titulo`, `detalhe`, `erros` do JSON (campos ausentes → `null`/`[]`); trunca `detalhe` a 500 caracteres; lê `Retry-After` numérico (inteiro ≥ 0, senão `null`).

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| 4xx/5xx com corpo HTML ou vazio | exceção da classe do status com `codigo=resposta_invalida` | conforme status | `resposta_invalida` | `NotaFlowsProblemaTest::test_corpo_nao_json_vira_resposta_invalida` |
| 403 `revendedor_suspenso` | `NotaFlowsAcessoNegadoException`, `codigo()` = `revendedor_suspenso` | 403 | idem | `test_403_preserva_codigo_do_provedor` |
| 422 com `erros` | `NotaFlowsValidacaoException::erros()` = mapa campo→lista | 422 | do provedor | `test_422_expoe_erros_por_campo` |
| 409 `operacao_em_andamento` com `Retry-After: 1` | `NotaFlowsConflitoException`, `ehTransitoria()`=true, `retryAfter()`=1 | 409 | idem | `test_409_operacao_em_andamento_e_transitoria` |
| 500 | `NotaFlowsServidorException`, `ehTransitoria()`=false | 500 | do provedor | `test_500_nao_e_transitoria` |
| 503 | idem, `ehTransitoria()`=true | 503 | do provedor | `test_503_e_transitoria` |
| `Retry-After: abc` | `retryAfter()`=null | 429 | N/A | `test_retry_after_invalido_vira_nulo` |

**Segurança e privilégio:** mensagem da exceção = `"NotaFlows {status} {codigo}: {titulo}"`; sem corpo, sem cabeçalhos. `detalhe` entra só pelo getter.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `Tests\Unit\NotaFlows\NotaFlowsProblemaTest` (7 métodos acima + `test_mensagem_nao_contem_detalhe_bruto_do_corpo`) | tabela §4.3 completa, um caso por linha, incluindo 400, 401, 404, 429 | `Http::fake` + resposta real do `Http` client | testing | remover um `case` do mapeamento deixa a linha caindo na base e o teste correspondente falha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsProblemaTest` → todos verdes (≥ 12 testes: um por linha da tabela §4.3 + os acima).

**Não fazer:**
- Não incluir `$response->body()` na mensagem — pode conter dados do cliente/PFX.
- Não tratar `409` como sucesso aqui — `certificado_ja_ativo`/`emitente_ja_cadastrado` são decisão das fases 3+.
- Não transformar 500 em transitório.

**Armadilhas:** P15 (mapeamento incompleto), P12.

### T1.4 — `NotaFlowsPrincipal` e `NotaFlowsTokenManager`

**Objetivo:** token válido por principal, cacheado, sem vazar segredo, tolerante a concorrência.

**Depende de:** T1.1, D1–D4, D6.

**Contrato:** conforme §4.2 e §4.4. `token()`: (1) valida `client_id`/`client_secret`/`token_url` não vazios (senão `NotaFlowsConfiguracaoException` sem I/O); (2) `Cache::store(cache_store)->get(chave)`; (3) miss → lock (D3), reler, `POST token_url`; (4) valida `access_token` string não vazia e `expires_in` inteiro > 0; (5) grava com TTL de D2; retorna o token. Erro do endpoint (400/401 com `error`) → `NotaFlowsAutenticacaoException` (`codigo` = campo `error` do corpo OAuth, como `invalid_client`); 429/5xx/conexão → exceções transitórias correspondentes (o retry do token usa a política D5 — leitura, `POST` de token é idempotente, **permitido repetir**).

**Comportamento por modo:** ver §5 (linhas token, lock, invalidação): HTTP/worker/sync/CLI todos definem via cache, nenhum guarda estado em memória; erro no meio não grava cache e libera o lock.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| `client_id` ou `client_secret` vazio | `NotaFlowsConfiguracaoException`, **zero** requisições | N/A | `nao_configurado` | `NotaFlowsTokenManagerTest::test_credencial_vazia_falha_sem_http` |
| `invalid_client` | `NotaFlowsAutenticacaoException` | 401 | `invalid_client` | `test_invalid_client_vira_autenticacao` |
| resposta sem `access_token` | `NotaFlowsProtocoloException` | N/A | `resposta_invalida` | `test_resposta_sem_access_token` |
| `expires_in` ausente/0/negativo/string | `NotaFlowsProtocoloException`, nada cacheado | N/A | `resposta_invalida` | `test_expires_in_invalido_nao_cacheia` |
| `expires_in` = 900 | TTL cacheado = 840 | N/A | N/A | `test_ttl_menor_que_900_com_margem` |
| `expires_in` = 30 (≤ margem) | token retornado, **não** cacheado | N/A | N/A | `test_expires_in_menor_que_margem_nao_cacheia` |

**Segurança e privilégio:** `NotaFlowsPrincipal::__debugInfo()` mascara o secret; `__serialize()` lança `LogicException` (principal **não** pode ir para a fila — fase-2 serializa `venue_id`, não o principal). O secret só aparece no corpo do `POST` ao token endpoint (form), nunca em cache/log/exceção; cache guarda apenas o token.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsTokenManagerTest::test_segunda_chamada_usa_cache` | 1 único `POST` token para 2 `token()` | `Http::fake` + `Http::assertSentCount(1)` | store `array` | sem cache, contagem seria 2 |
| `test_tokens_de_principals_distintos_nao_se_misturam` | revendedor e delegado têm tokens e chaves distintos; chave não contém secret | idem | idem | chave por `client_id` igual falharia |
| `test_invalidar_forca_novo_token` | após `invalidar()`, nova chamada refaz o `POST` | idem | idem | — |
| `test_chave_de_cache_e_valores_nao_contem_secret` | `Cache::get` de todas as chaves não contém o secret | inspeção do store | idem | gravar o secret na chave falha |
| `test_lock_evita_dois_posts_concorrentes` | dentro do callback de `Http::fake`, uma segunda chamada a `token()` (simulando concorrência) encontra o token já gravado e não faz segundo `POST` | `Http::fake` com closure que chama `token()` | idem | remover releitura sob lock → 2 POSTs |
| `test_principal_nao_serializa_e_mascara_secret` | `serialize()` lança; `print_r`/`var_export` via `__debugInfo` não contém o secret | direto | idem | — |
| + os 6 da tabela de erros | | | | |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsTokenManagerTest` → ≥ 12 testes verdes.

**Não fazer:**
- Não cachear o token em propriedade estática/singleton — vaza entre testes e requests (P4).
- Não colocar o secret na chave de cache nem no log.
- Não enviar `scope` arbitrário: usar apenas o valor de `config('notaflows.oauth_scope')` (env `NOTA_FLOWS_OAUTH_SCOPE`), omitindo o campo quando a config for vazia.
- Não usar TTL ≥ 900.

**Armadilhas:** P1 (estado compartilhado: o cache é o único estado e tem ciclo definido), P4, P6 (teste em `array` não prova lock real — ver Riscos), P18.

### T1.5 — `NotaFlowsClient` (driver real)

**Objetivo:** enviar requisições `/v1/...` autenticadas com retry seguro, `Idempotency-Key` validada e erros tipados.

**Depende de:** T1.3, T1.4, D5–D7, D11, D12.

**Contrato:** `NotaFlowsClient` implementa `NotaFlowsContract` (§4.2). Fluxo de `enviar()` (ordem fixa): (1) validar caminho (começa com `/v1/`, sem `..` nem `://`), `$corpo`×`$multipart`, `Idempotency-Key` (D7) — falha → `NotaFlowsRequisicaoInvalidaException` sem I/O; (2) `$principal->...` via `TokenManager::token()` (omitido em `status()`); (3) enviar a `{base_url}{api_prefix}{caminho}` com `timeout`/`connectTimeout` da config e cabeçalhos do §4.4 (+ `Idempotency-Key`); (4) status 2xx → `NotaFlowsResposta`; (5) `401` → `invalidar` + 1 repetição (D6); (6) demais erros → `NotaFlowsProblema::deResposta()`; (7) retry conforme D5 reaproveitando mesma chave/corpo; (8) uma linha de log por tentativa (D12). `status()` e `listarOrganizacoesDoRevendedor()` são açúcar sobre o mesmo caminho (`GET /v1/status` sem token; `GET /v1/revendedor/organizacoes` com `NotaFlowsPrincipal::revendedor()`).

**Comportamento por modo:** ver §5. Sem estado em memória; log por tentativa não toca contexto global. Erro no meio: exceção tipada; nenhuma credencial fica em propriedade.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| `POST /v1/emitentes` sem chave | exceção local, 0 requisições HTTP (nem token) | N/A | `chave_idempotencia_ausente` | `NotaFlowsClientTest::test_rota_de_configuracao_sem_chave_nao_envia` (um data provider com as 7 rotas) |
| chave `abc` (curta) ou com espaço | exceção local | N/A | `chave_idempotencia_invalida` | `test_chave_fora_do_formato_nao_envia` |
| caminho `/v2/x`, `/v1/../x`, `https://x` | exceção local | N/A | `requisicao_invalida` | `test_caminho_invalido_nao_envia` |
| `$corpo` e `$multipart` ambos | exceção local | N/A | `requisicao_invalida` | `test_corpo_e_multipart_exclusivos` |
| 401 → novo token → 200 | sucesso; 2 tokens, mesma chave | 200 | N/A | `test_401_renova_token_e_repete_uma_vez` |
| 401 → 401 | `NotaFlowsAutenticacaoException`, exatamente 2 chamadas à rota | 401 | `nao_autenticado` | `test_401_persistente_nao_entra_em_loop` |
| `POST` sem chave (rota que não exige) → 503 | **sem retry**, `NotaFlowsServidorException` | 503 | do provedor | `test_post_sem_chave_nao_e_repetido` |
| `POST` com chave → 503, 503, 200 | 3 tentativas, mesma chave e mesmo corpo, sucesso | 200 | N/A | `test_post_com_chave_repete_em_503_com_mesma_chave_e_corpo` |
| `GET` → timeout, 200 | repete | 200 | N/A | `test_get_repete_em_falha_de_conexao` |
| `GET` → 500 | sem retry | 500 | do provedor | `test_500_nao_e_repetido` |
| 429 com `Retry-After: 1` | aguarda (sleep injetável, nunca `sleep()` real em teste) e repete | 200 | N/A | `test_429_respeita_retry_after_com_teto` |
| tentativas esgotadas | exceção da última falha | conforme | conforme | `test_esgotar_tentativas_lanca_ultima_excecao` |
| 409 `operacao_em_andamento` com chave | repete; `chave_idempotencia_reutilizada` **não** repete | 409 | idem | `test_409_em_andamento_repete_mas_reutilizada_nao` |
| resposta 200 com `Idempotent-Replay: true` | `ehReplayIdempotente()`=true, sem erro | 200 | N/A | `test_replay_idempotente_e_sucesso_sinalizado` |
| `status()` | não envia `Authorization` nem chama `/oauth/token` | 200 | N/A | `test_status_e_publico_sem_token` |
| multipart enviado | `Content-Type: multipart/form-data`, partes `arquivo`/`senha` chegam; sem JSON | 200 | N/A | `test_multipart_e_enviado_como_partes` |

**Segurança e privilégio:** só o principal informado é usado (sem fallback para o revendedor quando um delegado é passado); log sem corpo/cabeçalho/query/secret/token (teste inspeciona **todas** as linhas de log capturadas, incluindo em erro, e nenhum conteúdo de `$multipart`); mensagens de exceção sem corpo. A URL de token e a base vêm só da config (valor do cliente nunca forma host).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `Tests\Feature\NotaFlows\NotaFlowsClientTest` (todos da tabela acima) | cada linha da matriz de erros e retry | `app(NotaFlowsContract::class)` com `config(['notaflows.driver'=>'real',...])`; `Http::fake` + `Http::preventStrayRequests()` | testing, store `array`, sleeper injetado | remover a checagem de D7 ou de elegibilidade de retry falha o teste correspondente |
| `NotaFlowsClientTest::test_log_nao_contem_segredos_nem_corpo` | linhas de log sem secret, token, senha/PFX do multipart, query | executa sucesso, 401, 422 e 503 e inspeciona o log | idem | logar `$corpo` faria falhar |
| `NotaFlowsClientTest::test_principais_distintos_usam_tokens_distintos` | chamada com delegado envia **o token do delegado**, nunca o do revendedor | `Http::assertSent` com cabeçalho | idem | usar sempre o revendedor falha |
| `NotaFlowsClientTest::test_url_final_inclui_prefixo_api_e_token_fica_fora` | rota = `https://api.nota-flows.com/api/v1/...`; token = `https://api.nota-flows.com/oauth/token` | `Http::assertSent` | idem | concatenar `/api` no token falha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsClientTest` → ≥ 22 testes verdes (as 7 rotas do data provider contam individualmente).

**Não fazer:**
- Não usar `->retry()` genérico do `Http` (repetiria `POST` sem chave; P15).
- Não repetir `500`.
- Não gerar a `Idempotency-Key` dentro do cliente — a chave é semântica (RD13) e vem do chamador; gerá-la aleatória por tentativa anula a idempotência.
- Não dormir de verdade em teste (injetar `Closure $dormir` no construtor; teste passa um no-op e registra os atrasos).
- Não transformar `409` em sucesso.
- Não logar a URL com query nem o corpo.

**Armadilhas:** P5 (testar pelo binding/contrato, não instanciando partes soltas), P12, P14, P15, P18, P23.

### T1.6 — Teste de deriva: cliente × contrato pinado

**Objetivo:** o que o cliente declara saber do provedor (rotas que exigem chave, rotas do smoke, `tokenUrl`) coincide com os specs 2.0.0.

**Depende de:** T1.2, T1.5.

**Contrato:** `Tests\Feature\NotaFlows\NotaFlowsContratoPinadoTest` (mesmo arquivo de T1.2) acrescenta, usando `symfony/yaml` (já presente via Laravel; confirmar com `vendor/bin/sail composer show symfony/yaml` — se ausente, **parar** e pedir aprovação, pois não se altera dependência sem aprovação):
- `test_rotas_que_exigem_chave_tem_idempotency_key_no_spec`: para cada padrão de `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA`, o path correspondente existe em `v1.yaml` com `post` e a descrição/parâmetros mencionam `Idempotency-Key`.
- `test_rotas_do_smoke_existem_nos_specs`: `GET /v1/status` em `v1.yaml` e `v1-revendedor.yaml`; `GET /v1/revendedor/organizacoes` em `v1-revendedor.yaml` com escopo `organizacoes:provisionar`.
- `test_token_url_do_spec_igual_ao_derivado_da_config`: `components.securitySchemes.oauth2.flows.clientCredentials.tokenUrl` = `{base_url}/oauth/token` com a config default; e `servers[0].url` = `{base_url}{api_prefix}`.

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| rota listada no cliente sem `post` no spec | teste falha | N/A | N/A | `test_rotas_que_exigem_chave_tem_idempotency_key_no_spec` |
| YAML ilegível | teste falha com mensagem clara | N/A | N/A | idem |

**Segurança e privilégio:** N/A: só leitura de arquivos versionados.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsContratoPinadoTest::test_rotas_que_exigem_chave_tem_idempotency_key_no_spec`, `test_rotas_do_smoke_existem_nos_specs`, `test_token_url_do_spec_igual_ao_derivado_da_config` | deriva cliente×spec detectada | lê YAML real | testing | acrescentar um padrão inexistente a `EXIGEM_CHAVE_IDEMPOTENCIA` falha o 1º; mudar `api_prefix` falha o 3º |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest` → 5 testes verdes (2 de T1.2 + 3).

**Não fazer:**
- Não validar o spec inteiro contra respostas fake (escopo de cada fase).
- Não baixar o spec da rede dentro do teste (D9).

**Armadilhas:** P11, P23 (lista de rotas comparada de forma não vazia: exigir os 7 itens, `assertCount(7, ...)`).

### T1.7 — `FakeNotaFlowsClient` (driver fake)

**Objetivo:** fases seguintes testam seu código sem HTTP, com semântica de idempotência fiel.

**Depende de:** T1.1, T1.3, T1.5.

**Contrato:** `FakeNotaFlowsClient implements NotaFlowsContract` com API de teste: `responder(string $metodo, string $caminho, NotaFlowsResposta|NotaFlowsException $resultado): self` (fila FIFO por par método+caminho), `requisicoes(): list<array{principal:string,metodo:string,caminho:string,corpo:array,chaveIdempotencia:?string,multipart:bool}>` (**nunca** grava o secret nem conteúdo de multipart), `afirmarEnviado(string $metodo, string $caminho): void`. Comportamentos: `enviar()` aplica **as mesmas validações locais do cliente real** (D7, caminho, corpo×multipart) reutilizando um validador comum `App\Services\NotaFlows\NotaFlowsValidadorRequisicao::validar(...)`; chamada sem resposta programada → `NotaFlowsException` (`codigo=fake_sem_resposta`) — nunca devolve sucesso implícito; simula idempotência: mesma `(principal, chave)` + mesmo corpo → devolve a resposta gravada com `Idempotent-Replay: true`; mesma chave com outro corpo → `NotaFlowsConflitoException` `chave_idempotencia_reutilizada`. `status()` default: `{"status":"operacional"}`; `listarOrganizacoesDoRevendedor()` default: `{"dados":[]}` (sobrescritíveis).

**Comportamento por modo:** N/A: estado só em propriedades da instância; `bind` (não singleton) entrega instância nova por resolução; testes que querem compartilhar usam `$this->app->instance(NotaFlowsContract::class, $fake)`.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| sem resposta programada | exceção | N/A | `fake_sem_resposta` | `FakeNotaFlowsClientTest::test_sem_resposta_programada_falha` |
| rota de configuração sem chave | mesma exceção do real | N/A | `chave_idempotencia_ausente` | `test_fake_aplica_as_mesmas_validacoes_do_real` |
| mesma chave, corpo diferente | 409 | 409 | `chave_idempotencia_reutilizada` | `test_chave_reutilizada_com_outro_corpo` |
| mesma chave, mesmo corpo | replay com cabeçalho | 200 | N/A | `test_replay_com_mesmo_corpo` |

**Segurança e privilégio:** gravações do fake não contêm secret nem multipart; `NotaFlowsPrincipal` só entra por `rotulo()`.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `Tests\Unit\NotaFlows\FakeNotaFlowsClientTest` (4 acima + `test_requisicoes_nao_guardam_secret`) | semântica do fake | resolve via `app(NotaFlowsContract::class)` (driver nulo em testing) | testing | remover o validador comum falha `test_fake_aplica_...` |
| `NotaFlowsValidadorRequisicaoTest::test_real_e_fake_usam_o_mesmo_validador` | ambos delegam ao mesmo validador (testado pelos mesmos casos da T1.5) | via contrato | testing | duplicar a regra e divergir falha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=FakeNotaFlowsClientTest` → 5 verdes.

**Não fazer:**
- Não retornar sucesso quando não houve resposta programada — mascara testes de fases futuras (P6).
- Não duplicar as regras do real no fake; usar o validador comum.

**Armadilhas:** P6, P10, P24.

### T1.8 — Comando de smoke real (`notaflows:smoke`)

**Objetivo:** provar manualmente, em homologação, autenticação e leitura reais contra `/v1/status` e `GET /v1/revendedor/organizacoes`.

**Depende de:** T1.5.

**Contrato:** `App\Console\Commands\NotaFlowsSmokeCommand`, assinatura `notaflows:smoke`, sem opções de credencial (usa a config). Sempre usa o driver **real** (instancia `NotaFlowsClient` via container, ignorando `notaflows.driver`) e se recusa a rodar se `client_id`/`client_secret` estiverem vazios (`NotaFlowsConfiguracaoException` → exit 1, mensagem com os nomes das variáveis). Saída: `status: <valor do campo status>` e `organizacoes: <N>` (contagem de itens de `dados`, ou do array raiz se não houver chave `dados`). Exit 0 se ambos funcionam; 1 em qualquer `NotaFlowsException` (imprime `status`, `codigo`, `titulo`; nunca corpo/token/secret).

**Comportamento por modo:** CLI: o manager cacheia o token no store configurado (mesmo comportamento de runtime). Erro no meio: exit 1 sem resíduo.

**Erros e fail-closed:**
| Entrada ausente/inválida | Resultado | Código | `codigo` | Teste |
|---|---|---|---|---|
| credencial vazia | exit 1, mensagem com nomes das env | N/A | `nao_configurado` | `NotaFlowsSmokeCommandTest::test_sem_credencial_falha_sem_http` |
| `/v1/status` 200 e orgs 200 | exit 0, imprime `status:` e `organizacoes:` | N/A | N/A | `test_sucesso_imprime_status_e_contagem` |
| orgs 403 `revendedor_suspenso` | exit 1, imprime o `codigo` | 403 | idem | `test_falha_do_provedor_sai_com_1_sem_vazar_segredo` |

**Segurança e privilégio:** saída verificada para não conter secret/token; não grava nada em banco.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `Tests\Feature\NotaFlows\NotaFlowsSmokeCommandTest` (3 acima) | comportamento e saída | `$this->artisan('notaflows:smoke')` com `Http::fake` e config real | testing | imprimir o corpo faria falhar o 3º (asserção de ausência do secret/token) |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeCommandTest` → 3 verdes.
- **Smoke real (gate G1, manual, homologação):** `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:smoke` com credenciais reais → exit 0 e saída com `status:` e `organizacoes: 0` (ou N atual). O executor registra a saída (sem segredos) no progress file; se não houver credenciais no ambiente, registra “smoke real pendente” e o critério de saída correspondente permanece **desmarcado** (sem simular).

**Não fazer:**
- Não rodar o smoke dentro da suíte nem em CI.
- Não aceitar credenciais por argumento/CLI (ficariam no histórico do shell).

**Armadilhas:** P18, P21.

### T1.9 — Documentação e fechamento

**Objetivo:** o processo de manter o contrato pinado e o uso do cliente ficam registrados no repositório.

**Depende de:** T1.1–T1.8.

**Contrato:** `docs/plans/notaflows/contracts/README.md` (≤ 40 linhas) com: versão pinada, URLs de origem, como atualizar (baixar → conferir changelog → atualizar YAML + `SHA256SUMS` + `contract_version` → rodar os testes de contrato → revisar o cliente), e a lista de principais (revendedor×delegado). Não criar outros documentos (guideline do projeto).

**Comportamento por modo:** N/A: apenas documentação.

**Erros e fail-closed:** N/A: sem entrada.

**Segurança e privilégio:** README sem credenciais.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsContratoPinadoTest::test_readme_menciona_versao_pinada` | README contém `config('notaflows.contract_version')` | lê arquivo | testing | trocar a versão na config falha |

**Aceite:**
- `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.
- `vendor/bin/sail artisan test --compact --filter=NotaFlows` → todos os testes da fase verdes (≥ 55).

**Não fazer:**
- Não documentar credenciais reais nem prints de resposta com dados de organizações.

**Armadilhas:** P25 (não declarar vitória no progress/resumo sem a revisão), P26.

## 7. Ordem de execução e dependências

```
T1.1 ─┬─▶ T1.4 ─▶ T1.5 ─▶ T1.6 ─┐
T1.2 ─┤        ▲     │          ├─▶ T1.9
T1.3 ─┘────────┘     ├─▶ T1.7 ──┤
                     └─▶ T1.8 ──┘
```
Paralelo possível: T1.2 ∥ T1.3 ∥ T1.1 (sem dependência entre si); T1.6 ∥ T1.7 ∥ T1.8 após T1.5. Ordem sugerida: T1.2 (confirma o contrato primeiro), T1.1, T1.3, T1.4, T1.5, T1.7, T1.6, T1.8, T1.9. (O validador comum de D7 nasce na T1.5 e é reaproveitado em T1.7; a T1.7 só começa depois dele.)

## 8. Critérios de saída

- [x] Contratos 2.0.0 pinados e íntegros — verificação: `(cd docs/plans/notaflows/contracts && sha256sum -c SHA256SUMS)` → `OK` nos 2 arquivos
- [x] Binding e fail-closed por ambiente — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsBindingTest` → 5 verdes
- [x] Mapeamento de erros problem+json completo — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsProblemaTest` → ≥ 12 verdes
- [x] Autenticação, cache de token (TTL < 900), principals separados, single-flight, segredo ausente de cache/log — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsTokenManagerTest` → ≥ 12 verdes
- [x] Cliente: retry seguro, renovação por 401, `Idempotency-Key` local e replay idempotente — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsClientTest` → ≥ 22 verdes
- [x] Deriva cliente×contrato — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest` → 6 verdes
- [x] Fake fiel ao real — verificação: `vendor/bin/sail artisan test --compact --filter="FakeNotaFlowsClientTest|NotaFlowsValidadorRequisicaoTest"` → verdes
- [x] Smoke (automatizado) — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeCommandTest` → 3 verdes
- [x] Smoke real em homologação — verificação: `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:smoke` → exit 0, linhas `status:` e `organizacoes:` (evidência humana, sem segredos; gate G1)
- [x] Nenhuma requisição real na suíte — verificação: `grep -rn "preventStrayRequests" tests/Feature/NotaFlows tests/Unit/NotaFlows` → presente em cada classe que usa `Http::fake`
- [x] Controles negativos executados: para cada proteção crítica (D7 local, elegibilidade de retry, segredo fora do log/cache, fake proibido em produção, hashes do contrato) a suíte falha ao remover a proteção — verificação: `grep -c 'remoção' docs/plans/notaflows/fase-1-conectividade-notaflows-progress.md` → ≥ 5 (um experimento de remoção registrado por proteção, com o teste que falhou)
- [x] Formatação — verificação: `vendor/bin/sail bin pint --dirty --format agent` → sem pendências
- [x] Suíte completa sem regressão — verificação: `vendor/bin/sail composer test` → exit 0, contagem ≥ baseline + testes da fase (baseline medida no início e registrada no progress file)
- [x] Documentação — verificação: `docs/plans/notaflows/contracts/README.md` existe e `NotaFlowsContratoPinadoTest::test_readme_menciona_versao_pinada` verde

**Definição de pronto:** todos os checkboxes acima marcados **pela revisão** com evidência, nenhum achado Crítico/Alto aberto, progress file com desvios (se houver) e baseline.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Contrato muda (2.0.0 foi quebra sem transição) | pinagem + hashes + deriva; processo no README | `NotaFlowsContratoPinadoTest` |
| Retry duplica escrita | retry só com chave ou leitura (D5) | `test_post_sem_chave_nao_e_repetido`, `test_post_com_chave_repete_...` |
| Token vaza (cache, log, exceção, fila) | chave por hash, mascaramento, `__serialize` bloqueado, logs sem corpo | `test_chave_de_cache_e_valores_nao_contem_secret`, `test_log_nao_contem_segredos_nem_corpo`, `test_principal_nao_serializa_e_mascara_secret` |
| Lock não comprovado em Redis real (teste usa store `array`) | teste de concorrência simulada prova a releitura; lock real em Redis é validado no smoke com mais de um processo (dívida D-1 no §10) | `test_lock_evita_dois_posts_concorrentes` |
| Rate limit `429` (60/min por IP em rotas públicas) | backoff com `Retry-After` e teto; sem loop | `test_429_respeita_retry_after_com_teto` |
| `revendedor_suspenso`/`encerrado` | mapeado a `NotaFlowsAcessoNegadoException` com `codigo` preservado; **sinalização ao venue é fase-2** | `test_403_preserva_codigo_do_provedor` |
| Credencial revendedor sem escopo (ex.: `403` em orgs) | smoke acusa `codigo`; pendência externa já listada no roadmap | `test_falha_do_provedor_sai_com_1_sem_vazar_segredo` |
| Produção com cache `database` em vez de Redis | doc em `.env.example`; não bloqueia (lock funciona no database store) | N/A (dívida D-2) |

Armadilhas do catálogo aplicáveis (marcadas nas tarefas): P1, P4, P5, P6, P10, P11, P12, P14, P15, P18, P19, P21, P23, P24, P25, P26.

## 10. Dívidas e pendências

| # | Item | Dono/fase |
|---|---|---|
| D-1 | Prova do lock com Redis real e dois processos (hoje só simulação em `array`) | fase-2 (primeiro uso em worker) — critério: smoke concorrente documentado |
| D-2 | `NOTA_FLOWS_CACHE_STORE=redis` em produção é configuração operacional, **só documentada** (sem enforcement: o store `database` também funciona) | operação/deploy (`docs/implantacao-ec2.md` na fase-2) |
| D-3 | Persistência/criptografia da credencial delegada (RD10) e uso de `NotaFlowsPrincipal::delegado()` | fase-2 |
| D-4 | Interpretação de negócio dos `409` (`emitente_ja_cadastrado`, `certificado_ja_ativo`…) e dos `403` de bloqueio (RD14) | fases 3, 5, 6 |
| D-5 | Observabilidade além de log (métricas, alertas de `revendedor_suspenso`) | fase-2 (sinalização) / pós-MLP |
| D-6 | Acompanhar changelog NotaFlows a cada release (processo, não código) | squad da integração; checklist no README dos contratos |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Specs 2.0.0 pinados e íntegros | T1.2 | `docs/plans/notaflows/contracts/*` | `NotaFlowsContratoPinadoTest::test_hashes_conferem`, `test_versao_pinada_igual_a_config` | `sha256sum -c SHA256SUMS` → 2× SUCESSO; `NotaFlowsContratoPinadoTest` 6 passed (70 assertions) |
| Config de timeouts/retry/versão/driver | T1.1 | `config/notaflows.php`, `.env.example` | `NotaFlowsBindingTest` | `config:show notaflows.contract_version` → 2.0.0; `NotaFlowsBindingTest` 5 passed (12 assertions) |
| Driver por ambiente, fake nunca em produção | T1.1 | `AppServiceProvider::resolveNotaFlowsDriver` | `NotaFlowsBindingTest::test_fake_recusado_fora_de_local_e_testing`, `test_real_sem_credencial_falha_fora_de_local` | `NotaFlowsBindingTest` 5 passed |
| Mapeamento de erros problem+json | T1.3 | `App\Exceptions\NotaFlows\*`, `NotaFlowsProblema` | `NotaFlowsProblemaTest` | 18 passed (94 assertions) |
| Autenticação OAuth2 por principal | T1.4 | `NotaFlowsPrincipal`, `NotaFlowsTokenManager` | `NotaFlowsTokenManagerTest::test_invalid_client_vira_autenticacao`, `test_tokens_de_principals_distintos_nao_se_misturam` | `NotaFlowsTokenManagerTest` 14 passed (89 assertions) |
| Cache de token com TTL < 900 e single-flight | T1.4 | `NotaFlowsTokenManager` | `test_ttl_menor_que_900_com_margem`, `test_segunda_chamada_usa_cache`, `test_lock_evita_dois_posts_concorrentes` | `NotaFlowsTokenManagerTest` 14 passed |
| Segredo não vaza (cache/log/exceção/serialização) | T1.4, T1.5 | idem + `NotaFlowsClient` | `test_chave_de_cache_e_valores_nao_contem_secret`, `test_principal_nao_serializa_e_mascara_secret`, `test_log_nao_contem_segredos_nem_corpo` | verdes (TokenManager 14 + Client 27 passed) |
| `Idempotency-Key` local e replay | T1.5 | `NotaFlowsValidadorRequisicao`, `NotaFlowsRotas`, `NotaFlowsClient` | `test_rota_de_configuracao_sem_chave_nao_envia`, `test_chave_fora_do_formato_nao_envia`, `test_replay_idempotente_e_sucesso_sinalizado` | `NotaFlowsClientTest` 27 passed (292 assertions) |
| Retry seguro e renovação por 401 | T1.5 | `NotaFlowsClient` | `test_post_com_chave_repete_...`, `test_post_sem_chave_nao_e_repetido`, `test_401_renova_token_e_repete_uma_vez`, `test_401_persistente_nao_entra_em_loop` | `NotaFlowsClientTest` 27 passed |
| Multipart suportado | T1.5 | `NotaFlowsClient` | `test_multipart_e_enviado_como_partes` | verde (Client 27 passed) |
| URLs corretas (`/api` × `/oauth/token`) | T1.5, T1.6 | config, `NotaFlowsClient` | `test_url_final_inclui_prefixo_api_e_token_fica_fora`, `test_token_url_do_spec_igual_ao_derivado_da_config` | verdes (Client 27 + ContratoPinado 6 passed) |
| Deriva cliente×spec | T1.6 | `NotaFlowsContratoPinadoTest` | `test_rotas_que_exigem_chave_tem_idempotency_key_no_spec`, `test_rotas_do_smoke_existem_nos_specs` | `NotaFlowsContratoPinadoTest` 6 passed |
| Driver fake fiel | T1.7 | `FakeNotaFlowsClient` | `FakeNotaFlowsClientTest`, `NotaFlowsValidadorRequisicaoTest` | 6 passed (64 assertions) |
| Smoke real | T1.8 | `NotaFlowsSmokeCommand` | `NotaFlowsSmokeCommandTest` + execução manual | automatizado 3 passed (15 assertions); real exit 0 (`status: degradado`, `organizacoes: 0`) |
| Documentação do processo de pin | T1.9 | `contracts/README.md` | `test_readme_menciona_versao_pinada` | README existe; verde (ContratoPinado 6 passed) |

## 12. Protocolo de revisão

1. `vendor/bin/sail composer test` verde e `vendor/bin/sail bin pint --dirty --format agent` sem pendências.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido com `verificar_spec.py --testes`).
3. Cada proteção crítica (D7 local, regra de retry, segredo fora de log/cache/serialização, fake recusado em produção, hashes do contrato) passa por experimento de remoção ou teste equivalente: a suíte precisa falhar.
4. Cada célula da matriz de modos tem teste pelo caminho real (binding do contrato, `Http::fake`, comando artisan).
5. Os critérios de saída são marcados somente com evidência; o smoke real exige a saída humana registrada; o status do plano muda só na revisão.
