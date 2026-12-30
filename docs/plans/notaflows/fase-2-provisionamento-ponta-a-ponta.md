# fase-2 — Provisionamento ponta a ponta (organização + credencial delegada) (plano detalhado)

> **Status: Implementada** (2026-12-21) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Chega a "Implementada" só após a revisão confirmar os critérios de saída com evidência (seção 8).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md) (fase-2). Depende de: fase-1 (Implementada; [fase-1-conectividade-notaflows.md](fase-1-conectividade-notaflows.md)). Base normativa: RD1, RD2, RD10, RD11, RD13, RD16 (fechadas na seção 3), contrato pinado `contracts/v1-revendedor.yaml` 2.0.0, aprendizados do `AGENTS.md` (transação na conexão correta, Contract+Fake+Real, mensagens de erro em inglês simples no backend).

## 1. Objetivo e fora de escopo

**Objetivo:** cada venue pode ter **uma organização NotaFlows própria** e **uma credencial delegada operacional** (vínculo com 6 escopos, incluindo `organizacoes:provisionar`; credencial delegada com os 5 escopos concedíveis do MLP, RD16), provisionadas de forma **idempotente e recuperável** por comando e pelo backoffice, com a credencial guardada **criptografada** (RD10) na conexão `saas` (RD11); o vínculo pode ter o segredo **rotacionado**, ser **reconciliado** contra `GET /v1/revendedor/organizacoes` e **encerrado**. As fases seguintes obtêm o principal delegado de um venue por um único ponto (`NotaFlowsCredencialResolver`).

**Fora de escopo (com a fase que absorve):**
| Item | Fase |
|---|---|
| Emitente, certificado A1, série/CSC, campos fiscais do venue | fase-3 |
| Registro de webhook e segredo HMAC do webhook (a coluna não é criada aqui) | fase-6 (cria a própria coluna/tabela criptografada) |
| Emissão, `FiscalNote`, catálogo fiscal | fases 4–5 |
| Cobrança atacado, `cobranca:consultar`, teto | fase-8 |
| Revogação individual de credencial (`DELETE .../credenciais/{clientId}`, não consta do contrato pinado) | dívida D-2 (fase futura) |
| Reprovisionamento de vínculo `encerrado` | dívida D-1 |
| UI de operador/admin do **venue** (Settings fiscal) | fase-3; aqui só o backoffice da plataforma |
| Auditoria do representante `GET .../auditoria` (opt-in da plataforma) | fora do MLP |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Fase-1 integrada | `NotaFlowsContract` (`status`, `listarOrganizacoesDoRevendedor`, `enviar`), `NotaFlowsClient`, `FakeNotaFlowsClient` (`responder`, `requisicoes`, `afirmarEnviado`), `NotaFlowsPrincipal::revendedor()/delegado()`, `NotaFlowsTokenManager::token()/invalidar()`, 12 exceções em `App\Exceptions\NotaFlows\` | `ls app/Services/NotaFlows app/Exceptions/NotaFlows`; `grep -n "function " app/Services/NotaFlows/NotaFlowsTokenManager.php` |
| **Token manager envia o mesmo `scope` (`config('notaflows.oauth_scope')` = `organizacoes:provisionar notas:emitir notas:consultar`) para qualquer principal**, inclusive o delegado, que não tem `organizacoes:provisionar` | pedir escopo que a credencial não tem tende a `invalid_scope` (→ `NotaFlowsAutenticacaoException`) | `sed -n 140,160p app/Services/NotaFlows/NotaFlowsTokenManager.php`; `config/notaflows.php` |
| `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` tem 7 rotas; **não** inclui `POST /v1/organizacoes`, `.../credenciais` e `.../rotacao`, que o contrato pinado marca com `Idempotency-Key` **obrigatória** (`parameters.IdempotencyKey.required: true`; rotação: header `required: true`) | o cliente aceitaria enviar sem chave; fail-closed local incompleto | `cat app/Services/NotaFlows/NotaFlowsRotas.php`; `docs/plans/notaflows/contracts/v1-revendedor.yaml:436-470,557-700,1204-1212`; `tests/Feature/NotaFlows/NotaFlowsContratoPinadoTest.php:69` (`assertCount(7, ...)`) |
| Resposta de `POST .../credenciais` no contrato é `RespostaGenerica` (`{dados: object}`); o texto diz "o segredo aparece uma única vez; replay → 200 com `segredo_disponivel=false`", sem nomear os campos | a extração do `client_id`/`client_secret` é premissa a confirmar no smoke (T2.10); o código tolera `dados.*` e raiz | `contracts/v1-revendedor.yaml:609-670`; guia `/docs/guias/revendedores` |
| `Venue` na conexão `saas`, `tax_id` texto livre (14 dígitos esperados), `users()` pivot `user_venue.role` (`UserRole::Owner`), `HasUuids` | | `app/Models/Tenant/Venue.php`; `app/Models/UserVenue.php`; `app/Enums/UserRole.php`; `database/migrations/saas/2026_05_22_184239_create_venues_table.php` |
| Migrations saas em `database/migrations/saas/`; testes usam `RefreshAllDatabases` | | `ls database/migrations/saas`; `tests/Feature/Platform/AssignPlanToCorporationActionTest.php` |
| Backoffice: rotas `platform.` com middleware `auth`, `verified`, `platform_profile`, `platform_role:super_admin,...`; controllers em `App\Http\Controllers\Platform`; páginas Inertia em `resources/js/Pages/Platform` | | `routes/web/platform.php`; `bootstrap/app.php:49` |
| `AuditLog` (saas, morph `auditable`, `before`/`after` json) existe e é o canal de auditoria do roadmap | | `app/Models/AuditLog.php` |
| Agendador em `routes/console.php` com `Schedule::job(...)->onOneServer()->withoutOverlapping()` | | `routes/console.php:22-30` |
| Suíte: PHPUnit 11, `phpunit.xml` com `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`; sem script `composer qa` | | `phpunit.xml`; `composer.json` |
| Mascaramento | (1) cache `array` em teste vs Redis em produção: locks são exercitados com `Cache::lock` real do store configurado; (2) `Http::fake` sem `preventStrayRequests` deixa rede real passar: os testes desta fase usam o **Fake** do contrato (`NotaFlowsContract` rebindado) e, onde exercitam o real, `Http::preventStrayRequests()` | `phpunit.xml`; fase-1 D9 |
| Dívidas herdadas | nenhuma revisão (`docs/plans/notaflows/` sem `*-code-review.md`) | `ls docs/plans/notaflows` |

## 3. Decisões

| ID | Decisão | Opções | Motivo | Consequência |
|---|---|---|---|---|
| D1 (RD1, RD11) | Tabela `notaflows_organizacoes` na conexão **`saas`**, **uma linha por venue** (`venue_id` único), com máquina de estados `pendente → organizacao_criada → ativo` e laterais `suspenso`, `encerrado` | a) colunas em `venues`; b) tabela própria | (b) isola segredo do modelo `Venue` (que é serializado/compartilhado em muitas telas) e permite recuperar provisionamento parcial | `Venue::notaFlowsOrganizacao(): HasOne`; segredo nunca em `Venue` |
| D2 (RD10) | Credencial delegada criptografada com **`Crypt` (cast `encrypted`)** na coluna `credencial_secret` (text); `credencial_client_id` em claro (não é segredo). **RD10 fechada para a credencial**; o segredo de webhook fica para a fase-6 | `Crypt`/cast; KMS externo; hash | secret precisa ser **recuperável** (enviado ao OAuth), então hash não serve; `Crypt` já é padrão do Laravel/APP_KEY e KMS é custo sem requisito | rotação de `APP_KEY` exige recriptografar (registrado como dívida operacional D-3); model com `$hidden`; segredo fora de logs, JSON de Inertia e `AuditLog` |
| D3 (RD16) | **Vínculo** = `config('notaflows.escopos_vinculo')` = `['organizacoes:provisionar','notas:emitir','notas:consultar','certificados:gerir','organizacoes:gerir','webhooks:gerir']` (6: os 5 do MLP + `organizacoes:provisionar`; pré-condição do provedor para emitir credencial delegada; imutável após a criação). **Credencial delegada** = `config('notaflows.escopos_credencial_delegada')` = `['notas:emitir','notas:consultar','certificados:gerir','organizacoes:gerir','webhooks:gerir']` (5 do MLP): `organizacoes:provisionar` **não é concedível à credencial** (API rejeita com `422 escopo_nao_permitido`); concedíveis fora do MLP: `cobranca:consultar`, `documentacao:ler`. **Não** inclui `cobranca:consultar` (fase-8) nem `documentacao:ler` | seguir exemplo do guia; RD16 | diagnóstico NotaFlows + smoke real: o 403 `escopo_insuficiente` vem da checagem de domínio sobre o vínculo (mensagem enganosa), e a API rejeitou credencial com `organizacoes:provisionar` (`422 escopo_nao_permitido`) | **RD16 confirmada**; 403 `escopo_insuficiente` propaga fail-closed com o `codigo` do provedor (`ultimo_erro_codigo`), **sem nova tentativa**; nunca reduzir escopos do vínculo nem contornar |
| D4 (RD13) | Chaves de idempotência (formato `^[A-Za-z0-9._:-]{8,128}$`): provisionamento `neurabar:org:{venue_id}` (49 chars); credencial `neurabar:cred:{venue_id}:{tentativa_credencial}`; rotação `neurabar:rot:{venue_id}:{ulid}` onde o `ulid` é gerado ao iniciar a intenção, **persistido em `rotacao_chave`** antes da chamada e limpo só após sucesso com segredo | chave aleatória por chamada; chave determinística | determinística + persistida faz o retry (crash, timeout) reusar a chave e obter replay sem duplicar; o **corpo** do provisionamento também é persistido (`corpo_provisionamento`) porque o provedor exige mesmo corpo para a mesma chave (409 `chave_idempotencia_reutilizada`) | mudar `name`/`tax_id` do venue após a 1ª tentativa não quebra o retry |
| D5 | **Fluxo recuperável em 3 passos**, cada um persistido antes do seguinte: (1) cria org e grava `organizacao_uuid` (`organizacao_criada`); (2) cria credencial; (3) grava `credencial_client_id` + `credencial_secret` + `ativo` numa única escrita na conexão `saas`. Replay do passo 2 sem segredo (`segredo_disponivel:false`, crash entre resposta e gravação, ou 409 `credencial_nome_duplicado`) cai na **recuperação por rotação**: `GET .../credenciais` → achar a não revogada de nome `neurabar-integracao` → `POST .../rotacao` com chave nova → gravar segredo | falhar e pedir intervenção; recuperar sozinho | o roadmap define rotação como caminho de recuperação do secret 1× | o único estado que exige humano é "credencial de nome esperado ausente/revogada na listagem" (`credencial_irrecuperavel`) |
| D6 | **Sem HTTP dentro de transação e sem transação multi-passo.** Cada gravação é um `update` único na conexão `saas` explícita (`DB::connection('saas')`; regra do `AGENTS.md`). Exclusão mútua por venue com `Cache::lock('notaflows:vinculo:{venue_id}', 60)->block(5)`; a linha única (`venue_id` unique) é a 2ª barreira | transação envolvendo as chamadas; lock só em cache | transação aberta durante HTTP segura conexão e não desfaz o que o provedor já fez; lock sozinho não protege contra cache sem lock | falha ao obter o lock → `provisionamento_em_andamento` (não duplica) |
| D7 | **Principal delegado com escopos próprios:** `NotaFlowsPrincipal::delegado(string $clientId, string $clientSecret, ?array $escopos = null)`; o token manager envia `scope` = `$escopos` (separados por espaço) para o delegado e `config('notaflows.oauth_scope')` só para o revendedor. Delegado sem `$escopos` → `scope` **omitido** (nunca o escopo do revendedor) | manter global; por principal | corrige a premissa errada herdada da fase-1 sem mudar a chave de cache (`sha256(base_url\|client_id)`) | fase-1 ganha 2 testes novos (T2.1); resolver da fase-2 sempre passa `escopos_vinculo` |
| D8 | **Ponto único de uso do segredo:** `NotaFlowsCredencialResolver::principalDoVenue(Venue): NotaFlowsPrincipal` (decripta, exige `ativo`). Nenhuma outra classe lê `credencial_secret` | cada fase decripta | único lugar a auditar e a fazer fail-closed por estado | fases 3–7 só chamam o resolver |
| D9 | Reconciliação **somente leitura sobre o provedor** e **escrita local restrita**: atualiza `estado_remoto`, `ultima_reconciliacao_em` e, para vínculo local `ativo`/`suspenso`, o estado local conforme `estado` remoto (`ativa`↔`ativo`, `suspensa`→`suspenso`, `encerrada`→`encerrado`). Divergências estruturais (org remota sem vínculo local; vínculo local sem org remota) são **apenas reportadas** (exit code ≠ 0, sem apagar nada) | corrigir sozinho | apagar/criar por reconciliação pode esconder bug ou duplicar org; humano decide | paginação por `proximo_apos_id` (parâmetro de query `apos_id`, premissa a confirmar no smoke; se a 1ª página não trouxer `proximo_apos_id`, para) |
| D10 (RD1) | **Encerrar vínculo**: `DELETE /v1/organizacoes/{uuid}/vinculo` (204). Após sucesso: `estado = encerrado`, **`credencial_secret` e `credencial_client_id` apagados (null)**, token cacheado invalidado. Se a chamada devolver 404 (`organizacao_nao_autorizada`) trata como já encerrado (idempotente). Reprovisionar = dívida D-1 | manter segredo | vínculo encerrado não pode operar; reter segredo é risco sem uso | linha permanece (rastreio) |
| D11 | Dados de entrada do provisionamento: `nome` = `venue.name` (trim); `documento` = `tax_id` **somente dígitos**, validado localmente como CNPJ (14 dígitos + dígitos verificadores); `usuario_inicial` = `{nome, email}` do **primeiro** usuário `owner` do venue (ordem `user_venue.created_at` asc, `id` asc), com override explícito por argumento do comando/backoffice. Venue inativo (`active=false`) é recusado | usar CPF/CNPJ sem validar; pedir ao operador | NFC-e exige CNPJ; falhar localmente evita 422 e org órfã com dado errado | erros locais `venue_sem_documento`, `documento_invalido`, `usuario_inicial_ausente`, `venue_inativo` |
| D12 | Backoffice: ações restritas a `platform_role:super_admin` (provisionar, rotacionar, encerrar, reconciliar) e leitura de status para `super_admin,finance,registration`; **a plataforma nunca vê o segredo** (a tela mostra `client_id`, estado, datas, escopos, último erro) | exibir segredo mascarado; nunca exibir | o segredo é mostrado a ninguém (não há fluxo que precise) | resposta Inertia mapeada por Resource/array allow-list (campos nominais) |
| D13 | Observabilidade e auditoria: log (`Log::info/warning`) com `venue_id`, `etapa`, `codigo`, `principal`; **proibido** logar corpo, segredo, e-mail do usuário inicial, token. `AuditLog` (`action`: `notaflows.vinculo.provisionado`, `.rotacionado`, `.encerrado`, `.reconciliado`) com `after` contendo só `estado`, `organizacao_uuid`, `credencial_client_id` | log completo | RD10/roadmap §5 (segredos fora de logs) | testes de ausência de segredo (T2.4–T2.6) |

Perguntas ao usuário: **nenhuma**. RD10 e RD16 ficam **confirmadas** com as restrições acima (D2, D3); a única premissa externa que pode forçar decisão humana é a aceitação dos 6 escopos do vínculo pelos `escopos_maximos` do revendedor (gate de smoke em T2.10).

## 4. Modelo de dados / contratos externos

### 4.1 Tabela `notaflows_organizacoes` (conexão `saas`; migration nova em `database/migrations/saas/`)

| Coluna | Tipo | Regra |
|---|---|---|
| `id` | uuid PK | `HasUuids` |
| `venue_id` | uuid, FK `venues.id` `cascadeOnDelete`, **unique** | 1 linha por venue (RD1) |
| `estado` | string(24), default `pendente` | valores do enum `NotaFlowsVinculoEstado`: `pendente`, `organizacao_criada`, `ativo`, `suspenso`, `encerrado` |
| `organizacao_uuid` | uuid null, **unique** | preenchido no passo 1 |
| `estado_remoto` | string(24) null | `ativa`/`suspensa`/`encerrada` conforme provedor |
| `escopos` | json | cópia de `escopos_vinculo` no momento do provisionamento |
| `corpo_provisionamento` | json null | `nome`, `documento`, `usuario_inicial{nome,email}` congelados na 1ª tentativa (D4); **sem segredo** |
| `tentativa_credencial` | unsigned smallint, default 1 | sufixo da chave de credencial (D4) |
| `credencial_client_id` | uuid null | |
| `credencial_secret` | text null | cast `encrypted` (Crypt, D2); `$hidden` |
| `credencial_rotacionada_em` | timestamp null | |
| `rotacao_chave` | string(128) null | intenção de rotação em curso (D4) |
| `ultimo_erro_codigo` | string(64) null | `codigo` estável do último erro (nunca mensagem do provedor) |
| `ultima_reconciliacao_em` | timestamp null | |
| `provisionado_em`, `encerrado_em` | timestamp null | |
| `created_at`, `updated_at` | timestamps | |

Índices: unique `venue_id`; unique `organizacao_uuid`; index `estado`. `down()` faz `Schema::dropIfExists` (a tabela é nova; reverte de fato). Migration **nova** (nunca editar existente), sem segredo no SQL.

### 4.2 Contratos PHP (nomes exatos)

- `App\Enums\NotaFlowsVinculoEstado` (backed string): `Pendente`, `OrganizacaoCriada`, `Ativo`, `Suspenso`, `Encerrado`; `operavel(): bool` (true só em `Ativo`).
- `App\Models\NotaFlowsOrganizacao` (connection `saas`, `HasUuids`, `HasFactory`; `$fillable` nominal sem `credencial_secret`/`credencial_client_id`: esses dois só são atribuídos por `forceFill` dentro das actions/resolver, nunca por mass-assignment de request; `$hidden = ['credencial_secret']`; casts: `estado` → enum, `escopos`/`corpo_provisionamento` → array, `credencial_secret` → `encrypted`, datas).
- `App\Models\Tenant\Venue::notaFlowsOrganizacao(): HasOne`.
- `App\Services\NotaFlows\NotaFlowsOrganizacoesApi` (final; recebe `NotaFlowsContract`; **todas** com principal revendedor), métodos:
  - `provisionar(string $chave, array $corpo): array{uuid: string, estado: string}` → `POST /v1/organizacoes` (201 ou 200 replay).
  - `criarCredencial(string $organizacaoUuid, string $chave, string $nome, array $escopos): array{client_id: ?string, client_secret: ?string, segredo_disponivel: bool}` → `POST /v1/organizacoes/{uuid}/credenciais`.
  - `listarCredenciais(string $organizacaoUuid): list<array<string, mixed>>` → `GET .../credenciais` (`dados`).
  - `rotacionarCredencial(string $organizacaoUuid, string $clientId, string $chave): array{client_secret: ?string, segredo_disponivel: bool}` → `POST .../credenciais/{clientId}/rotacao`.
  - `encerrarVinculo(string $organizacaoUuid): void` → `DELETE .../vinculo` (204; 404 `organizacao_nao_autorizada` → retorna sem erro).
  - `listarOrganizacoes(): list<array<string, mixed>>` → `GET /v1/revendedor/organizacoes` paginando `proximo_apos_id` (limite de segurança 50 páginas → `NotaFlowsProtocoloException`).
  Validam UUIDs (`organizacaoUuid`, `clientId`) com `Str::isUuid` **antes** de montar o caminho (valor que entra em URL/log; P14); UUID inválido → `NotaFlowsRequisicaoInvalidaException` com `codigo = requisicao_invalida`.
- `App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException extends RuntimeException`: `__construct(string $message, private string $codigo)`, `codigo(): string`; **códigos fechados**: `venue_inativo`, `venue_sem_documento`, `documento_invalido`, `usuario_inicial_ausente`, `provisionamento_em_andamento`, `vinculo_em_estado_invalido`, `vinculo_inexistente`, `credencial_irrecuperavel`, `credencial_resposta_invalida`, `organizacao_resposta_invalida`, `organizacao_nao_ativa`.
- `App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction::execute(Venue $venue, ?array $usuarioInicial = null): NotaFlowsOrganizacao` (idempotente; retorna o vínculo `ativo`).
- `App\Actions\NotaFlows\RotacionarCredencialNotaFlowsAction::execute(Venue $venue): NotaFlowsOrganizacao`.
- `App\Actions\NotaFlows\EncerrarVinculoNotaFlowsAction::execute(Venue $venue): NotaFlowsOrganizacao`.
- `App\Actions\NotaFlows\ReconciliarOrganizacoesNotaFlowsAction::execute(): array{atualizadas: int, divergencias: list<array{tipo: string, organizacao_uuid: ?string, venue_id: ?string}>}` (`tipo` ∈ `remota_sem_vinculo`, `vinculo_sem_remota`).
- `App\Services\NotaFlows\NotaFlowsCredencialResolver::principalDoVenue(Venue $venue): NotaFlowsPrincipal` — `NotaFlowsProvisionamentoException` `vinculo_inexistente` (sem linha) ou `vinculo_em_estado_invalido` (estado ≠ `ativo` ou client_id/secret nulos); cria `NotaFlowsPrincipal::delegado($clientId, $secret, $escopos)` com `$escopos` = `config('notaflows.escopos_credencial_delegada')` (5; o vínculo tem 6); **não** persiste nem cacheia o principal.
- `NotaFlowsPrincipal::delegado(string $clientId, string $clientSecret, ?array $escopos = null)` (assinatura estendida, compatível); `escopos(): ?array`.
- Comandos artisan: `notaflows:provisionar {venue : uuid} {--usuario-nome=} {--usuario-email=}`, `notaflows:rotacionar-credencial {venue}`, `notaflows:encerrar-vinculo {venue} {--force}`, `notaflows:reconciliar`. Saídas **nunca** imprimem segredo; exit 0 = sucesso, 1 = erro de domínio/NotaFlows, 2 = (só `reconciliar`) divergências estruturais encontradas.
- Config acrescentada a `config/notaflows.php`: `'escopos_vinculo' => ['organizacoes:provisionar','notas:emitir','notas:consultar','certificados:gerir','organizacoes:gerir','webhooks:gerir']` (6; pré-condição do provedor para emitir credencial delegada), `'escopos_credencial_delegada' => ['notas:emitir','notas:consultar','certificados:gerir','organizacoes:gerir','webhooks:gerir']` (5; concedíveis à credencial delegada), `'nome_credencial_delegada' => 'neurabar-integracao'`.
- Rotas backoffice (grupo `platform.`, scope: `corporations/{corporation}/venues/{venue}/notaflows`, `scopeBindings()` para garantir venue ∈ corporation): `GET .../notaflows` (`platform.corporations.venues.notaflows.show`, `super_admin,finance,registration`), `POST .../notaflows/provisionar`, `POST .../notaflows/rotacionar`, `POST .../notaflows/encerrar` (todas `super_admin`), `POST /notaflows/reconciliar` (`platform.notaflows.reconciliar`, `super_admin`).

### 4.3 Contrato externo usado (2.0.0 pinado)

| Rota | Principal | Cabeçalho | Sucesso | Erros relevantes (mapeados pelas exceções da fase-1) |
|---|---|---|---|---|
| `POST /v1/organizacoes` | revendedor | `Idempotency-Key` obrigatória | 201 com recurso na raiz (`uuid`, `nome`, `documento`, `estado`, `usuario_inicial`, `vinculo`); replay 200 envelopa em `dados` + `Idempotent-Replay: true` | 403 `revendedor_suspenso`/`revendedor_encerrado`/escopo; 409 `chave_idempotencia_reutilizada`/`operacao_em_andamento`; 422 (documento, `limite_organizacoes`, `escopos` além de `escopos_maximos`) |
| `POST /v1/organizacoes/{uuid}/credenciais` | revendedor | obrigatória | 200; segredo só na execução original | 404 `organizacao_nao_autorizada`; 409 `credencial_nome_duplicado`; 422 |
| `GET /v1/organizacoes/{uuid}/credenciais` | revendedor | — | 200 `dados[]` (`client_id`, `nome`, `escopos`, `revogada_em`, …; nunca segredo) | 404 `organizacao_nao_autorizada` |
| `POST .../credenciais/{clientId}/rotacao` | revendedor | obrigatória | 200 `client_secret` (original) ou `segredo_disponivel:false` (replay) | 404 `credencial_nao_encontrada`/`organizacao_nao_autorizada`; 409 `credencial_revogada`/`chave_idempotencia_reutilizada` |
| `DELETE .../vinculo` | revendedor | — | 204 | 404 `organizacao_nao_autorizada` |
| `GET /v1/revendedor/organizacoes` | revendedor | — | 200 `dados[]` (`uuid`, `nome`, `documento`, `estado`, `vinculo`), `proximo_apos_id` | 403 |

**Mapa de decisão por exceção (fail-closed):** 401/`NotaFlowsAutenticacaoException`, 403 (`NotaFlowsAcessoNegadoException`), 422/400 (`NotaFlowsValidacaoException`), 5xx/conexão (transitórias) → a action **propaga** a exceção original (sem engolir), grava `ultimo_erro_codigo = codigo` (ou `conexao`/`erro_desconhecido`) e **não avança o estado**; a próxima execução retoma do passo persistido. 403 `revendedor_suspenso`/`revendedor_encerrado` **não** altera o estado do vínculo (a suspensão é do revendedor e reversível; só o sinal `ultimo_erro_codigo` é gravado, visível no backoffice). 403 `escopo_insuficiente` na criação de credencial delegada é checagem de domínio sobre `vinculo.escopos` (não sobre o token; a mensagem "o token não concede…" é enganosa): propaga fail-closed com `ultimo_erro_codigo = escopo_insuficiente`, **sem nova tentativa**; o vínculo precisa conter `organizacoes:provisionar` e seus escopos são imutáveis após a criação. A credencial delegada é criada com os 5 escopos de `escopos_credencial_delegada`: `organizacoes:provisionar` não é concedível à credencial e a API responde `422 escopo_nao_permitido` se enviado (propaga fail-closed como validação do provedor).

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP (backoffice) | CLI (comandos/schedule) | Job `sync`/worker | Teste |
|---|---|---|---|---|
| Lock `notaflows:vinculo:{venue_id}` (Cache) | action adquire com `block(5)` e libera no `finally` (**libera o próprio lock**, nunca `forceRelease`); falha → `provisionamento_em_andamento` | idem | **N/A: esta fase não despacha jobs** (D6; reconciliação é comando agendado via `Schedule::command`) | store `array` do teste exercita `Cache::lock` real |
| Estado persistido do vínculo (`estado`, `tentativa_credencial`, `rotacao_chave`) | define por passo com update único na conexão `saas`; restaura/limpa: `rotacao_chave` limpo **só** após sucesso com segredo; erro no meio **mantém** o último estado e a chave | idem | N/A | `ProvisionamentoRecuperavelTest` |
| Cache de token do delegado (`notaflows:token:{hash}`) | rotação e encerramento chamam `NotaFlowsTokenManager::invalidar($principalAntigo)` **depois** da gravação do novo segredo; aninhamento: invalidar é idempotente | idem | N/A | `RotacionarCredencialTest` |
| Principal em memória | criado por chamada via resolver; **nunca** guardado em propriedade/estático (`__serialize` já bloqueia fila) | idem | N/A | `CredencialResolverTest` |
| Binding `NotaFlowsContract` (fake em testing) | action recebe via container; testes rebindam `FakeNotaFlowsClient` como instância única do teste | idem | N/A | todos |

**Interações:**
- Lock do vínculo × lock de token (`notaflows:token-lock:*`, fase-1): chaves distintas e a action nunca chama o token manager com o lock de token já adquirido por ela; coexistem sem deadlock (a obtenção do token do revendedor ocorre dentro do lock do vínculo, que tem TTL maior). Teste: `ProvisionamentoRecuperavelTest::test_provisionar_com_cache_lock_real_nao_trava`.
- Rotação × cache de token: a rotação revoga tokens no provedor; se o cache não for invalidado o próximo uso recebe 401 e a fase-1 repete **uma** vez com o mesmo (segredo antigo) → falha. Por isso `invalidar()` é obrigatório após gravar o novo segredo. Teste: `test_rotacao_invalida_token_em_cache`.
- Reconciliação × provisionamento em curso: a reconciliação só altera vínculos em `ativo`/`suspenso` e adquire o mesmo lock por venue (`block(0)`; se ocupado, pula e conta como não atualizada), logo não sobrescreve passo em curso. Teste: `test_reconciliar_pula_vinculo_travado`.
- Encerrar × rotação: ambos sob o mesmo lock por venue; rotação em `encerrado` → `vinculo_em_estado_invalido`.

## 6. Tarefas

### T2.1 — Ajustes na fase-1: rotas com chave, escopos por principal, config

**Objetivo:** o cliente exige `Idempotency-Key` também nas 3 rotas de provisionamento e o token do delegado pede somente os escopos do próprio vínculo.

**Depende de:** D3, D7.

**Contrato:**
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` passa a ter **10** entradas: as 7 atuais + `/v1/organizacoes`, `/v1/organizacoes/{ref}/credenciais`, `/v1/organizacoes/{ref}/credenciais/{ref}/rotacao`.
- `NotaFlowsPrincipal::delegado(string $clientId, string $clientSecret, ?array $escopos = null)` e `escopos(): ?array`; `revendedor()` retorna `escopos() === null`.
- `NotaFlowsTokenManager`: o campo `scope` do `POST /oauth/token` = `implode(' ', $principal->escopos())` para delegado com escopos; **omitido** para delegado sem escopos; `config('notaflows.oauth_scope')` só para o revendedor.
- `config/notaflows.php`: chaves `escopos_vinculo` e `nome_credencial_delegada` (valores da seção 4.2); default de `oauth_scope` com os 6 escopos do MLP (`organizacoes:provisionar notas:emitir notas:consultar certificados:gerir organizacoes:gerir webhooks:gerir`), documentado no `.env.example`.
- `NotaFlowsContratoPinadoTest`: o teste de rotas é atualizado para 10 (e continua conferindo cada padrão contra o YAML pinado).

**Comportamento por modo:** N/A: sem estado compartilhado novo (a chave de cache do token não muda).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `POST /v1/organizacoes` sem chave | exceção local sem I/O | n/a | `chave_idempotencia_ausente` | `NotaFlowsValidadorRequisicaoTest::test_rotas_de_provisionamento_exigem_chave` |
| delegado sem `$escopos` | token pedido sem `scope` | n/a | n/a | `NotaFlowsTokenManagerTest::test_delegado_sem_escopos_omite_scope` |

**Segurança e privilégio:** o delegado nunca pede escopo do revendedor; escopos em log só nomes (não são segredo), secret nunca.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsValidadorRequisicaoTest::test_rotas_de_provisionamento_exigem_chave` | 3 rotas novas sem chave falham antes do I/O; com chave válida passam | `NotaFlowsValidadorRequisicao::validar` + `FakeNotaFlowsClient::enviar` | unit | falha se uma das 3 rotas sair da constante |
| `NotaFlowsTokenManagerTest::test_delegado_envia_somente_seus_escopos` | corpo do `/oauth/token` do delegado contém `scope=<5 escopos>` e **não** contém `organizacoes:provisionar` | `Http::fake` + `token()` | feature, `Http::preventStrayRequests` | falha se o manager voltar a usar `oauth_scope` global |
| `NotaFlowsTokenManagerTest::test_delegado_sem_escopos_omite_scope` | sem `$escopos` o campo não é enviado | idem | idem | idem |
| `NotaFlowsTokenManagerTest::test_revendedor_continua_enviando_oauth_scope` | regressão do revendedor | idem | idem | falha se o scope do revendedor for removido |
| `NotaFlowsContratoPinadoTest::test_rotas_que_exigem_chave_tem_idempotency_key_no_spec` (atualizado p/ 10) | as 10 rotas existem no YAML com header de chave | leitura do YAML pinado | feature | falha se constante e YAML divergirem |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → todos verdes, sem testes removidos, ≥ 4 testes novos.

**Não fazer:**
- Não alterar `chaveCache()` do principal — invalidaria tokens e quebraria o teste da fase-1.
- Não remover o `scope` do revendedor — o gate G1 da fase-1 depende dele.

**Armadilhas:** P10 (nomes divergentes entre plano e código: usar exatamente os nomes da seção 4.2), P2 (dois mecanismos de escopo: config global × principal; o do principal prevalece para delegado).

### T2.2 — Migration, enum, modelo e factory do vínculo

**Objetivo:** existe `notaflows_organizacoes` na conexão `saas` com o schema da seção 4.1 e o modelo expõe o segredo só decriptado em memória.

**Depende de:** D1, D2.

**Contrato:**
- Migration nova `database/migrations/saas/2026_12_22_000000_create_notaflows_organizacoes_table.php` (conexão `saas`; schema exato da seção 4.1; `down()` = `dropIfExists`).
- `App\Enums\NotaFlowsVinculoEstado`, `App\Models\NotaFlowsOrganizacao`, `Database\Factories\NotaFlowsOrganizacaoFactory` (estados `ativo()` com `credencial_client_id` uuid e `credencial_secret` aleatório, `pendente()`, `organizacaoCriada()`, `suspenso()`, `encerrado()`), `Venue::notaFlowsOrganizacao(): HasOne`.
- Criar via `vendor/bin/sail artisan make:model ... --no-interaction` conforme `AGENTS.md`, ajustando nomes/namespace acima.

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| 2ª linha para o mesmo `venue_id` | violação de unique | n/a | n/a | `NotaFlowsOrganizacaoModelTest::test_venue_id_e_unico` |
| `organizacao_uuid` duplicado | violação de unique | n/a | n/a | `test_organizacao_uuid_e_unico` |

**Segurança e privilégio:** `credencial_secret` cast `encrypted`; fora de `$fillable`; `$hidden`; `toArray()`/`toJson()` não o expõem.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsOrganizacaoModelTest::test_secret_fica_criptografado_no_banco` | o valor cru da coluna (`DB::connection('saas')->table(...)`) ≠ texto plano e `Crypt::decryptString` o recupera; `$model->credencial_secret` devolve o plano | insert real + leitura crua | `RefreshAllDatabases` | falha se o cast `encrypted` for removido |
| `NotaFlowsOrganizacaoModelTest::test_secret_nao_vaza_em_serializacao` | `toArray()`/`toJson()` não contêm a chave nem o valor | serialização | idem | falha se `$hidden` for removido |
| `NotaFlowsOrganizacaoModelTest::test_mass_assignment_nao_aceita_secret` | `fill(['credencial_secret'=>..])` não grava (`MassAssignmentException` ou ignora) | `fill()`/`create()` | idem | falha se o campo entrar em `$fillable` |
| `NotaFlowsOrganizacaoModelTest::test_venue_id_e_unico` / `test_organizacao_uuid_e_unico` | constraints | insert duplicado | idem | falha se a constraint for removida da migration |
| `NotaFlowsOrganizacaoModelTest::test_relacao_venue_e_conexao_saas` | `Venue::notaFlowsOrganizacao` e `getConnectionName() === 'saas'` | relação | idem | falha se a conexão mudar |
| `NotaFlowsOrganizacaoMigrationTest::test_down_remove_a_tabela` | `down()` reverte | `migrate:rollback` do arquivo (padrão dos testes em `tests/Feature/Migrations`) | idem | falha se `down()` não dropar |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsOrganizacao` → ≥ 8 testes verdes.
- `vendor/bin/sail artisan migrate:status --database=saas | grep create_notaflows_organizacoes` → `Ran`.

**Não fazer:**
- Não colocar `credencial_secret` em `$fillable` nem logar o model inteiro (`$model->toArray()`) — a serialização do Eloquent é o vazamento clássico.
- Não editar migration existente.

**Armadilhas:** P16/P17 (migration nova, `down()` real), P12 (colunas nulas só onde o estado permite; o resolver valida).

### T2.3 — `NotaFlowsOrganizacoesApi` (chamadas do revendedor)

**Objetivo:** existe um único serviço tipado que fala as 6 rotas da fase sobre `NotaFlowsContract::enviar()` com o principal revendedor.

**Depende de:** T2.1.

**Contrato:** métodos e assinaturas da seção 4.2; `final class` em `App\Services\NotaFlows`; registro por autowiring (recebe `NotaFlowsContract`); extração tolerante: `uuid`/`estado` aceitos na raiz (201) ou em `dados` (replay 200), e `client_id`/`client_secret`/`segredo_disponivel` aceitos em `dados.*` **ou** na raiz; `segredo_disponivel` = `false` quando `$resposta->ehReplayIdempotente()` **ou** o campo for `false` **ou** `client_secret` ausente/vazio.

**Comportamento por modo:** N/A: sem estado compartilhado (stateless).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `provisionar` sem `dados.uuid` válido | `NotaFlowsProtocoloException` | n/a | `resposta_invalida` | `NotaFlowsOrganizacoesApiTest::test_provisionar_sem_uuid_falha_fechado` |
| UUID inválido em path | `NotaFlowsRequisicaoInvalidaException` **sem enviar** | n/a | `requisicao_invalida` | `test_uuid_invalido_nao_envia_requisicao` |
| `listarOrganizacoes` > 50 páginas | `NotaFlowsProtocoloException` | n/a | `resposta_invalida` | `test_listagem_limita_paginas` |
| `encerrarVinculo` 404 `organizacao_nao_autorizada` | retorna sem erro | 404 | `organizacao_nao_autorizada` | `test_encerrar_vinculo_404_e_idempotente` |
| `encerrarVinculo` 404 com outro `codigo` | propaga | 404 | do provedor | `test_encerrar_vinculo_404_outro_codigo_propaga` |

**Segurança e privilégio:** só `NotaFlowsPrincipal::revendedor()`; nunca recebe segredo delegado; não loga corpo (a fase-1 já proíbe).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsOrganizacoesApiTest::test_provisionar_envia_corpo_chave_e_principal_revendedor` | método/caminho/corpo/chave/`rotulo()` = `revendedor` | `FakeNotaFlowsClient::requisicoes()` | feature | falha se usar principal delegado ou omitir a chave |
| `test_criar_credencial_extrai_segredo_de_dados_e_da_raiz` | ambos formatos | resposta programada | feature | falha se só um formato for aceito |
| `test_replay_sem_segredo_marca_segredo_indisponivel` | `Idempotent-Replay: true` e `segredo_disponivel:false` | `NotaFlowsResposta` com cabeçalho | feature | falha se replay devolver segredo vazio como sucesso |
| `test_rotacao_envia_chave_e_extrai_segredo` | caminho `.../rotacao` e chave | idem | feature | falha se a chave não for enviada |
| `test_listar_organizacoes_pagina_ate_fim` | usa `proximo_apos_id` até `null`, resultado concatenado, **não vazio** | 2 páginas programadas | feature | falha se parar na 1ª página |
| testes de erro da tabela acima | fail-closed | idem | feature | falha se removida a validação |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsOrganizacoesApiTest` → ≥ 9 testes verdes.

**Não fazer:**
- Não montar o caminho com UUID não validado — valor do chamador entra em URL e log.
- Não tratar `200` de `POST .../credenciais` sem segredo como sucesso — o replay sem segredo precisa acionar a recuperação (T2.4).

**Armadilhas:** P14 (formato de valor do cliente), P15 (mapeamento de erros: cobrir 404 com e sem `codigo`).

### T2.4 — Action de provisionamento idempotente e recuperável

**Objetivo:** `ProvisionarOrganizacaoNotaFlowsAction` leva um venue de "sem vínculo" a `ativo` com credencial gravada criptografada, retomando de qualquer passo persistido sem duplicar organização nem credencial.

**Depende de:** T2.2, T2.3, D4, D5, D6, D11, D13.

**Contrato:**
- `App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction::__construct(NotaFlowsOrganizacoesApi $api, NotaFlowsTokenManager $tokens)`; `execute(Venue $venue, ?array $usuarioInicial = null): NotaFlowsOrganizacao`.
- Algoritmo (ordem exata):
  1. Validar venue: `active` (senão `venue_inativo`); `documento` = só dígitos de `tax_id` (vazio → `venue_sem_documento`; CNPJ inválido → `documento_invalido`); `usuario_inicial` (argumento ou primeiro owner; ausente → `usuario_inicial_ausente`). Validação local acontece **antes** de qualquer lock/I/O/linha.
  2. Adquirir lock `notaflows:vinculo:{venue_id}` (`block(5)`; falha → `provisionamento_em_andamento`); `finally` libera.
  3. Obter ou criar a linha (`firstOrCreate` por `venue_id`, tratando `UniqueConstraintViolationException` com 1 releitura), `escopos = escopos_vinculo` (6, incluindo `organizacoes:provisionar` — pré-condição do provedor para emitir credencial delegada; imutável após a criação), `corpo_provisionamento` congelado **somente se nulo**.
  4. Estado `ativo` → retorna sem I/O. `suspenso`/`encerrado` → `vinculo_em_estado_invalido`.
  5. `pendente`: `api->provisionar('neurabar:org:{venue_id}', corpo_provisionamento + escopos)`. Resposta com `estado` ≠ `ativa` → grava `estado_remoto`, `ultimo_erro_codigo = organizacao_nao_ativa` e lança `organizacao_nao_ativa`. Sucesso → update único: `organizacao_uuid`, `estado_remoto`, `estado = organizacao_criada`, `provisionado_em`, `ultimo_erro_codigo = null`.
  6. `organizacao_criada`: `api->criarCredencial(uuid, 'neurabar:cred:{venue_id}:{tentativa_credencial}', config nome, escopos_credencial_delegada)` (5 escopos concedíveis; o vínculo tem 6).
     - Com `client_id` e `client_secret` → passo 7.
     - `segredo_disponivel = false`, ou 409 `credencial_nome_duplicado` → **recuperação** (D5): `listarCredenciais`, escolher a de `nome` = `nome_credencial_delegada` com `revogada_em` nulo (nenhuma → incrementa `tentativa_credencial`, `ultimo_erro_codigo = credencial_irrecuperavel` e lança `credencial_irrecuperavel`); `rotacionarCredencial(uuid, client_id, 'neurabar:rot:{venue_id}:{ulid}')` com a chave **persistida antes** em `rotacao_chave`; resposta sem segredo (replay) → nova chave e **uma** nova rotação; segunda resposta sem segredo → `credencial_resposta_invalida`.
     - 409 `chave_idempotencia_reutilizada` (mesma chave com corpo diferente, ex.: deploy alterou escopos entre retries): incrementa `tentativa_credencial` (persistida no vínculo), gera a nova chave `neurabar:cred:{venue_id}:{tentativa_credencial}` e reenvia **uma única vez** com a chave nova e o corpo atual; se o segundo envio falhar (mesmo código ou qualquer outro erro), propaga. Demais códigos de conflito propagam.
  7. Update único: `credencial_client_id`, `credencial_secret` (forceFill), `credencial_rotacionada_em` (só se veio de rotação), `rotacao_chave = null`, `estado = ativo`, `ultimo_erro_codigo = null`; `AuditLog` `notaflows.vinculo.provisionado` (D13); log `info` sem segredo.
- Toda exceção `NotaFlowsException` no meio: `ultimo_erro_codigo = $e->codigo() ?? 'erro_desconhecido'` (update), estado preservado, **exceção original relançada**.
- Falha de gravação do passo 7 (`Illuminate\Database\QueryException`) após segredo recebido: log `critical` **sem segredo** com `venue_id`/`etapa=gravar_credencial`, exceção relançada; o estado segue `organizacao_criada` e a próxima execução recupera por rotação (D5).

**Comportamento por modo:**
- HTTP (backoffice): síncrono; erro de domínio vira mensagem flash (T2.9); sem retry automático.
- CLI: idem; exit 1.
- Job em worker / job `sync`: N/A (sem job nesta fase).
- Erro no meio: estado e chaves persistidos permitem reexecução; lock liberado no `finally`.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| venue inativo | recusa sem linha nem I/O | 422 (backoffice) | `venue_inativo` | `ProvisionarOrganizacaoNotaFlowsActionTest::test_venue_inativo_nao_cria_linha_nem_chama_api` |
| `tax_id` vazio | idem | 422 | `venue_sem_documento` | `test_sem_documento_falha_fechado` |
| CNPJ inválido (dígito verificador) | idem | 422 | `documento_invalido` | `test_cnpj_invalido_falha_fechado` |
| sem owner e sem override | idem | 422 | `usuario_inicial_ausente` | `test_sem_usuario_inicial_falha_fechado` |
| lock ocupado | recusa sem I/O | 409 | `provisionamento_em_andamento` | `test_lock_ocupado_nao_duplica` |
| vínculo `suspenso`/`encerrado` | recusa | 409 | `vinculo_em_estado_invalido` | `test_estado_suspenso_ou_encerrado_recusa` |
| org remota `estado != ativa` | grava e lança | 409 | `organizacao_nao_ativa` | `test_organizacao_nao_ativa_nao_avanca` |
| `403 revendedor_suspenso` | propaga; estado preservado; `ultimo_erro_codigo` gravado | 403 | `revendedor_suspenso` | `test_revendedor_suspenso_nao_altera_estado` |
| `403 escopo_insuficiente` na credencial (vínculo sem `organizacoes:provisionar`) | propaga; estado preservado; `ultimo_erro_codigo` gravado; sem retry | 403 | `escopo_insuficiente` | `test_escopo_insuficiente_na_credencial_propaga_sem_retry` |
| 409 `chave_idempotencia_reutilizada` na credencial | incrementa `tentativa_credencial` e reenvia 1× com chave nova e corpo atual; falha no retry propaga | 409 | `chave_idempotencia_reutilizada` | `test_409_chave_idempotencia_reutilizada_incrementa_tentativa_e_reenvia`; `test_409_chave_idempotencia_reutilizada_persistente_propaga` |
| 422 `limite_organizacoes`/escopo acima do máximo | propaga; estado `pendente` | 422 | do provedor | `test_422_do_provedor_propaga_sem_avancar` |

**Segurança e privilégio:** só `NotaFlowsPrincipal::revendedor()`; o segredo só existe em variável local até o update com cast `encrypted`; logs, `AuditLog`, exceções e `ultimo_erro_codigo` não contêm segredo, e-mail do usuário inicial nem corpo. Nenhuma query lê o segredo para exibir.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `ProvisionarOrganizacaoNotaFlowsActionTest::test_fluxo_feliz_chega_a_ativo` | 3 chamadas na ordem POST org → POST credenciais; estado `ativo`; `credencial_secret` decripta ao plano; vínculo = 6 escopos (com `organizacoes:provisionar`) no POST org; credencial delegada = 5 escopos do MLP (sem `organizacoes:provisionar`) no POST credenciais | `execute()` + `FakeNotaFlowsClient` + banco `saas` | `RefreshAllDatabases` | falha se escopos mudarem (assert nominal dos 6 no vínculo e dos 5 na credencial) |
| `test_segunda_execucao_e_noop_sem_io` | `ativo` → 0 requisições novas, mesma linha | duas execuções | idem | falha se reexecutar chamar a API |
| `test_chave_de_idempotencia_do_provisionamento_e_estavel` | chaves `neurabar:org:{venue}` e `neurabar:cred:{venue}:1`; casam com `^[A-Za-z0-9._:-]{8,128}$` | `requisicoes()` | idem | falha se a chave for aleatória |
| `test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo` | 1ª execução 503 → estado `pendente`, `ultimo_erro_codigo` gravado; alterar `venue.name` e reexecutar → mesmo corpo/chave (corpo congelado), sucesso | duas execuções | idem | falha se o corpo for recalculado |
| `test_replay_da_organizacao_nao_duplica_linha` | resposta 200 + `Idempotent-Replay: true` aceita; 1 linha | idem | idem | falha se replay for tratado como erro |
| `test_falha_na_credencial_retoma_do_passo_persistido` | org criada, credencial 503 → `organizacao_criada` com `organizacao_uuid`; reexecução **não** chama `POST /v1/organizacoes` de novo | idem | idem | falha se refizer o passo 1 |
| `test_credencial_sem_segredo_recupera_por_rotacao` | `segredo_disponivel:false` → `GET credenciais` + `POST rotacao` com chave de `rotacao_chave`; `ativo` com segredo da rotação | idem | idem | falha se gravar `ativo` sem segredo |
| `test_409_nome_duplicado_recupera_por_rotacao` | idem para 409 | idem | idem | idem |
| `test_credencial_irrecuperavel_incrementa_tentativa` | listagem sem a credencial → `credencial_irrecuperavel`, `tentativa_credencial = 2`; próxima chave `neurabar:cred:{venue}:2` | idem | idem | falha se a tentativa não incrementar |
| `test_falha_ao_gravar_segredo_nao_loga_segredo_e_recupera` | força `QueryException` no update final (evento/mock no model), log capturado **não** contém o segredo; reexecução recupera por rotação | `Log::spy`/`Event` | idem | falha se o segredo aparecer no log |
| `test_nenhum_segredo_em_log_auditlog_ou_ultimo_erro` | varre log, `AuditLog.after` e `ultimo_erro_codigo` | idem | idem | falha se qualquer um contiver o segredo/e-mail |
| `test_transacao_nao_envolve_http` | nenhuma chamada da API ocorre com `DB::connection('saas')->transactionLevel() > 0` (verificado no fake via callback) | fake com hook | idem | falha se a action abrir transação em volta das chamadas |
| `test_provisionar_com_cache_lock_real_nao_trava` | lock real do store `array`; lock liberado após erro | idem | idem | falha se o `finally` não liberar |
| testes de erro da tabela acima | fail-closed | idem | idem | conforme linha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=ProvisionarOrganizacaoNotaFlowsActionTest` → ≥ 20 testes verdes.

**Não fazer:**
- Não usar `DB::transaction()` (conexão default `saas` só por acaso; aqui não há multi-escrita) nem envolver HTTP em transação — o provedor não desfaz com rollback.
- Não gerar `Idempotency-Key` aleatória por chamada — retry duplicaria org/credencial.
- Não "corrigir" 422 reduzindo escopos sozinho — viola RD16 sem decisão humana.
- Não gravar o segredo antes do estado `ativo` em linha separada (duas escritas deixam `ativo` sem segredo).

**Armadilhas:** P1/P2 (lock e estado persistido: definir/restaurar/limpar explícitos na matriz), P5/P24 (testar pela action/comando, não por helper), P12 (entrada ausente nunca vira valor-padrão: usuário inicial, documento), P14 (UUID e chaves validados), P18 (segredo não vai a SQL cru, log ou migration).

### T2.5 — Rotação do segredo da credencial delegada

**Objetivo:** o segredo do vínculo `ativo` é rotacionado, gravado criptografado e o token antigo deixa de ser usado, de forma recuperável.

**Depende de:** T2.4, D4, D8.

**Contrato:**
- `App\Actions\NotaFlows\RotacionarCredencialNotaFlowsAction::__construct(NotaFlowsOrganizacoesApi $api, NotaFlowsTokenManager $tokens)`; `execute(Venue $venue): NotaFlowsOrganizacao`.
- Ordem: lock por venue (D6) → exige linha `ativo` com `organizacao_uuid` e `credencial_client_id` (senão `vinculo_inexistente`/`vinculo_em_estado_invalido`) → `rotacao_chave` = existente ou nova `neurabar:rot:{venue_id}:{ulid}` **persistida antes** da chamada → `api->rotacionarCredencial` → com segredo: update único (`credencial_secret`, `credencial_rotacionada_em`, `rotacao_chave = null` (limpa), `ultimo_erro_codigo = null`; restaura o segredo anterior em caso de falha ao gravar), `invalidar() do principal **antigo** (construído antes da gravação com o segredo anterior), `AuditLog` `notaflows.vinculo.rotacionado`; replay sem segredo (`segredo_disponivel:false`) → gera **nova** chave, persiste e repete **uma** vez; segunda vez sem segredo → `credencial_resposta_invalida`.
- Erros do provedor: 404 `credencial_nao_encontrada`/409 `credencial_revogada` → `ultimo_erro_codigo` gravado e relançado (humano; a tela indica reprovisionamento, D-1/D-2).

**Comportamento por modo:** HTTP/CLI síncronos; sem job. Erro no meio mantém `rotacao_chave` (retry reusa a chave), segredo anterior permanece gravado (não é perdido por falha de rede).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem vínculo | recusa | 404 (backoffice) | `vinculo_inexistente` | `RotacionarCredencialNotaFlowsActionTest::test_sem_vinculo_falha_fechado` |
| vínculo ≠ `ativo` | recusa | 409 | `vinculo_em_estado_invalido` | `test_estado_nao_ativo_recusa` |
| `409 credencial_revogada` | propaga, segredo antigo preservado | 409 | `credencial_revogada` | `test_credencial_revogada_nao_apaga_segredo` |
| replay sem segredo duas vezes | falha | 409 | `credencial_resposta_invalida` | `test_replay_sem_segredo_duas_vezes_falha` |

**Segurança e privilégio:** só revendedor (rota de rotação autentica como representante); segredo novo só em memória até a gravação; resposta/telas/CLI nunca o exibem.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `test_rotacao_grava_novo_segredo_e_audita` | segredo decriptado = novo; `credencial_rotacionada_em` preenchido; `AuditLog` sem segredo | action + banco | `RefreshAllDatabases` | falha se gravar o segredo antigo |
| `test_rotacao_invalida_token_em_cache` | token do delegado cacheado antes; após rotação a chave de cache não existe e o próximo `token()` faz novo `POST /oauth/token` com o **novo** secret (`Http::fake` + `preventStrayRequests`) | cache `array` real | idem | falha se `invalidar()` não for chamado |
| `test_falha_de_rede_mantem_segredo_antigo_e_chave` | 503 → `rotacao_chave` preservada, segredo antigo intacto, retry reusa a chave | 2 execuções | idem | falha se a chave mudar entre retries |
| `test_replay_sem_segredo_gera_nova_chave_e_recupera` | 1ª resposta `segredo_disponivel:false` → 2ª chamada com chave diferente → segredo gravado | idem | idem | falha se não repetir com chave nova |
| `test_rotacao_nao_vaza_segredo_em_log` | log sem segredo | `Log::spy` | idem | falha se logar |
| testes de erro da tabela | fail-closed | idem | idem | conforme linha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=RotacionarCredencialNotaFlowsActionTest` → ≥ 9 testes verdes.

**Não fazer:**
- Não apagar o segredo antigo antes de ter o novo gravado — falha no meio deixaria o venue sem emissão.
- Não esquecer `invalidar()` — o token em cache tem até 14 min e o provedor o revogou.

**Armadilhas:** P1 (ciclo de vida de `rotacao_chave`: define antes, limpa só após sucesso), P2 (cache de token × rotação), P8 (controle negativo do `invalidar`).

### T2.6 — Encerramento do vínculo

**Objetivo:** `DELETE .../vinculo` encerra a relação e o Neurabar descarta a credencial local.

**Depende de:** T2.4, D10.

**Contrato:** `App\Actions\NotaFlows\EncerrarVinculoNotaFlowsAction::__construct(NotaFlowsOrganizacoesApi $api, NotaFlowsTokenManager $tokens)`; `execute(Venue $venue): NotaFlowsOrganizacao`. Lock por venue → exige linha com `organizacao_uuid` (`vinculo_inexistente` senão; vínculo `pendente` sem org também é `vinculo_inexistente`) → `api->encerrarVinculo` → update único: `estado = encerrado`, `encerrado_em`, `credencial_secret = null`, `credencial_client_id = null`, `rotacao_chave = null` → `invalidar()` do principal antigo (se havia credencial) → `AuditLog` `notaflows.vinculo.encerrado`. Já `encerrado` → retorna sem I/O.

**Comportamento por modo:** HTTP/CLI síncronos; erro de API antes do update preserva credencial (nada é apagado se o provedor falhar).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem vínculo/sem org | recusa | 404 | `vinculo_inexistente` | `EncerrarVinculoNotaFlowsActionTest::test_sem_organizacao_falha_fechado` |
| 5xx/403 do provedor | propaga; credencial **preservada** | conforme | do provedor | `test_falha_do_provedor_preserva_credencial` |
| 404 `organizacao_nao_autorizada` | trata como encerrado e apaga local | 404→ok | n/a | `test_404_nao_autorizada_e_idempotente` |

**Segurança e privilégio:** após encerrar, `NotaFlowsCredencialResolver` falha (`vinculo_em_estado_invalido`); segredo zerado na coluna (verificado por leitura crua).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `test_encerrar_apaga_credencial_e_marca_encerrado` | colunas nulas na leitura **crua**, estado `encerrado`, 1 `DELETE` | action + banco | `RefreshAllDatabases` | falha se o segredo permanecer |
| `test_encerrar_e_idempotente` | 2ª execução 0 requisições | 2 execuções | idem | falha se reenviar DELETE |
| `test_encerrar_invalida_token_em_cache` | chave de cache removida | cache `array` | idem | falha sem `invalidar()` |
| `test_resolver_recusa_apos_encerrar` | `principalDoVenue` → `vinculo_em_estado_invalido` | resolver real | idem | falha se resolver ignorar estado |
| testes de erro da tabela | fail-closed | idem | idem | conforme linha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=EncerrarVinculoNotaFlowsActionTest` → ≥ 7 testes verdes.

**Não fazer:**
- Não apagar o segredo local antes do `DELETE` ter sucesso — uma falha de rede deixaria org viva sem credencial local.
- Não apagar a linha: ela é o rastro e bloqueia reprovisionamento acidental (D-1).

**Armadilhas:** P1 (ordem apagar × chamar), P8.

### T2.7 — `NotaFlowsCredencialResolver` (ponto único de uso do segredo)

**Objetivo:** fases seguintes obtêm o principal delegado de um venue sem tocar o segredo.

**Depende de:** T2.1, T2.2, D7, D8.

**Contrato:** `App\Services\NotaFlows\NotaFlowsCredencialResolver::principalDoVenue(Venue $venue): NotaFlowsPrincipal` (seção 4.2). Resolução por `NotaFlowsOrganizacao::where('venue_id', $venue->id)` (nunca por id vindo do request). Retorna `NotaFlowsPrincipal::delegado($clientId, $secret, $escopos)` com `$escopos` = `config('notaflows.escopos_credencial_delegada')` (5 escopos da credencial delegada; o vínculo tem 6).

**Comportamento por modo:** N/A: sem estado compartilhado; lê por chamada, não guarda o principal.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| sem linha | exceção | n/a | `vinculo_inexistente` | `CredencialResolverTest::test_sem_vinculo_falha_fechado` |
| estado ≠ `ativo` (4 estados) | exceção | n/a | `vinculo_em_estado_invalido` | `test_estados_nao_operaveis_falham_fechado` (data provider) |
| `ativo` com secret/client_id nulos | exceção | n/a | `vinculo_em_estado_invalido` | `test_ativo_sem_credencial_falha_fechado` |

**Segurança e privilégio:** venue A nunca obtém principal do venue B (busca só por `venue_id` do argumento).

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `CredencialResolverTest::test_devolve_principal_delegado_com_escopos` | `tipo()` delegado, `clientId`, `clientSecret` plano, `escopos()` = 5 (sem `organizacoes:provisionar`) | resolver + banco | `RefreshAllDatabases` | falha se retornar revendedor |
| `test_isolamento_entre_venues` | dois venues `ativo` com segredos distintos: cada resolver devolve o seu (ruído presente) | idem | idem | falha se buscar por outro critério |
| testes de erro | fail-closed | idem | idem | conforme linha |
| `test_principal_nao_e_serializavel` | `serialize($principal)` lança `LogicException` (herdado) | idem | idem | falha se o resolver devolver objeto serializável |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=CredencialResolverTest` → ≥ 8 testes verdes (data provider conta casos).
- `grep -rn "credencial_secret" app --include=*.php` → ocorrências **somente** em `NotaFlowsOrganizacao`, no resolver e nas 3 actions (T2.4–T2.6); nenhuma em controllers, Resources ou views.

**Não fazer:**
- Não cachear o principal nem o segredo em propriedade estática/singleton.
- Não expor o resolver por rota.

**Armadilhas:** P4 (estático/singleton), P11 (a regra "só o resolver lê o segredo" é imposta pelo `grep` do aceite e por `test_segredo_so_e_referenciado_por_classes_permitidas` — teste que varre `app/` e falha com arquivo fora da allow-list).

### T2.8 — Reconciliação com `GET /v1/revendedor/organizacoes`

**Objetivo:** o estado local de vínculos reflete o provedor (suspensão/encerramento remotos) e divergências estruturais são reportadas.

**Depende de:** T2.3, D9.

**Contrato:**
- `ReconciliarOrganizacoesNotaFlowsAction::execute()` (seção 4.2): `api->listarOrganizacoes()` (revendedor); mapa `uuid → estado`; para cada vínculo local em `ativo`/`suspenso` com `organizacao_uuid`: adquire lock por venue com `block(0)` (ocupado → pula); atualiza `estado_remoto`, `ultima_reconciliacao_em` e `estado` (`ativa`→`ativo`, `suspensa`→`suspenso`, `encerrada`→`encerrado` com `credencial_secret`/`credencial_client_id` **apagados** como em D10) apenas se mudou, com `AuditLog` `notaflows.vinculo.reconciliado`; remota sem vínculo local → divergência `remota_sem_vinculo`; vínculo local (`ativo`/`suspenso`/`organizacao_criada`) cuja `organizacao_uuid` não aparece → `vinculo_sem_remota`. Vínculos `pendente`/`encerrado` são ignorados.
- Comando `notaflows:reconciliar` (exit 0 sem divergências; 2 com divergências, imprimindo `tipo`, `organizacao_uuid`, `venue_id`; 1 em erro NotaFlows). Agendado em `routes/console.php`: `Schedule::command('notaflows:reconciliar')->dailyAt('06:00')->onOneServer()->withoutOverlapping()`.
- Estado `estado_remoto` desconhecido (≠ `ativa|suspensa|encerrada`) → grava `estado_remoto`, **não** muda `estado`, conta como divergência `estado_remoto_desconhecido`.

**Comportamento por modo:** CLI/agendador (único modo). Erro no meio: cada vínculo é independente (um erro de gravação não aborta os demais; o erro é relançado ao final com contagem). Sem job/fila.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| API falha (403/5xx) | exit 1; **nenhum** vínculo alterado | n/a | do provedor | `ReconciliarOrganizacoesCommandTest::test_falha_da_api_nao_altera_nada` |
| lista vazia com vínculos locais `ativo` | divergência `vinculo_sem_remota` para cada um; **estado inalterado** | n/a | n/a | `test_lista_vazia_nao_derruba_vinculos` |
| lock ocupado | pula vínculo | n/a | n/a | `test_reconciliar_pula_vinculo_travado` |

**Segurança e privilégio:** só leitura no provedor; não cria nem apaga organização/vínculo no provedor; apaga apenas credencial local de vínculo `encerrado` remotamente.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `ReconciliarOrganizacoesCommandTest::test_suspensa_remota_vira_suspenso_local` | estado e `estado_remoto` | `artisan('notaflows:reconciliar')` + fake | `RefreshAllDatabases` | falha se o mapa de estados mudar |
| `test_reativada_remota_volta_a_ativo` | `suspenso`→`ativo` | idem | idem | idem |
| `test_encerrada_remota_apaga_credencial_local` | leitura crua com colunas nulas | idem | idem | falha se mantiver segredo |
| `test_remota_sem_vinculo_e_reportada_com_exit_2` | saída lista tipo e uuid; exit 2 | idem | idem | falha se criar vínculo |
| `test_paginacao_completa` | duas páginas | idem | idem | falha se só 1ª página |
| `test_schedule_registrado` | `php artisan schedule:list` contém `notaflows:reconciliar` às 06:00 | `Artisan::call('schedule:list')` | idem | falha se o schedule for removido |
| testes de erro da tabela | fail-closed | idem | idem | conforme linha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=ReconciliarOrganizacoesCommandTest` → ≥ 9 testes verdes.
- `vendor/bin/sail artisan schedule:list | grep notaflows:reconciliar` → 1 linha.

**Não fazer:**
- Não criar/apagar vínculo por divergência estrutural — só reportar.
- Não tratar lista vazia como "todas encerradas" — pode ser falha de escopo/limite do provedor.

**Armadilhas:** P12 (lista vazia não é "ausência" confiável), P15 (estado remoto desconhecido), P24.

### T2.9 — Comandos de operação e backoffice (status e ações)

**Objetivo:** operar o provisionamento por comando e pelo backoffice, vendo o estado sem ver segredo.

**Depende de:** T2.4, T2.5, T2.6, T2.8, D12.

**Contrato:**
- Comandos `notaflows:provisionar {venue}` (`--usuario-nome`, `--usuario-email`; ambos ou nenhum, senão exit 1 `usuario_inicial_ausente`), `notaflows:rotacionar-credencial {venue}`, `notaflows:encerrar-vinculo {venue} {--force}` (sem `--force` pede confirmação; não interativo sem `--force` → exit 1). `{venue}` valida `Str::isUuid` e existência (senão exit 1, mensagem sem eco do valor bruto). Saída: estado, `organizacao_uuid`, `credencial_client_id`; **jamais** o segredo. Exit codes da seção 4.2.
- `App\Http\Controllers\Platform\VenueNotaFlowsController` (`show`, `provisionar`, `rotacionar`, `encerrar`, `reconciliar`) + FormRequests `ProvisionarNotaFlowsRequest` (`usuario_nome`, `usuario_email` opcionais, `email` válido, ambos ou nenhum). Rotas e papéis da seção 4.2; páginas `resources/js/Pages/Platform/Corporations/Venues/NotaFlows/Show.vue`.
- `show` passa ao Inertia **allow-list nominal**: `estado`, `estado_remoto`, `organizacao_uuid`, `credencial_client_id`, `escopos`, `credencial_rotacionada_em`, `ultima_reconciliacao_em`, `ultimo_erro_codigo`, `provisionado_em`, `encerrado_em`, mais booleans `pode_provisionar`/`pode_rotacionar`/`pode_encerrar` (derivados do papel e do estado). Nunca o model.
- Mensagens flash em inglês simples (convenção i18n do projeto; traduzidas no Vue); `ultimo_erro_codigo = revendedor_suspenso`/`revendedor_encerrado` renderiza alerta destacado "NotaFlows reseller suspended" (sinalização do risco de cascata).
- Ações destrutivas/segredo (`rotacionar`, `encerrar`) pedem confirmação no frontend e usam `POST` com CSRF (padrão do projeto).

**Comportamento por modo:** HTTP síncrono; domínio → `NotaFlowsProvisionamentoException`/`NotaFlowsException` capturadas no controller e convertidas em redirect com flash de erro (sem 500); autorização por middleware `platform_role`.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| usuário sem `platform_profile` | redirect/negado (padrão) | 302/403 | n/a | `VenueNotaFlowsControllerTest::test_nao_platform_nao_acessa` |
| papel `finance` em ação | negado | 403 | n/a | `test_finance_so_le_nao_age` |
| venue de outra corporation na URL | 404 | 404 | n/a | `test_venue_de_outra_corporation_404` |
| `usuario_email` inválido | validação | 422 | n/a | `test_usuario_email_invalido_422` |
| erro de domínio/NotaFlows | flash de erro, sem 500, estado visível | 302 | do `codigo` | `test_erro_de_dominio_vira_flash_sem_500` |

**Segurança e privilégio:** super_admin age; super_admin/finance/registration leem. Fora: qualquer `venue`/`corporation` user (operador do venue não vê nada nesta fase). Segredo ausente de props/HTML/flash.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `VenueNotaFlowsControllerTest::test_show_nao_expoe_segredo` | props Inertia contêm campos allow-list e a resposta crua **não** contém o segredo de um vínculo `ativo` | `actingAs` super_admin + `get` | `RefreshAllDatabases`, `NotaFlowsContract` fake | falha se o model for passado inteiro |
| `test_provisionar_via_http_chega_a_ativo` | POST cria vínculo `ativo` pelo fake, redirect com sucesso | HTTP real | idem | falha se não chamar a action |
| `test_rotacionar_e_encerrar_via_http` | estados/colunas esperados | HTTP real | idem | idem |
| `test_reconciliar_via_http_reporta_divergencias` | flash com contagem | HTTP real | idem | idem |
| `test_revendedor_suspenso_exibe_alerta` | prop `ultimo_erro_codigo` e página renderiza alerta (teste do componente via props) | HTTP | idem | falha se o alerta não existir |
| `ProvisionarNotaFlowsCommandTest::test_provisiona_e_nao_imprime_segredo` | saída não contém o segredo; exit 0 | `artisan()` | idem | falha se imprimir |
| `test_uuid_invalido_exit_1` / `test_encerrar_sem_force_nao_interativo_exit_1` | validação | `artisan()` | idem | conforme linha |
| testes de erro da tabela | fail-closed | idem | idem | conforme linha |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter="VenueNotaFlowsControllerTest|ProvisionarNotaFlowsCommandTest"` → ≥ 12 testes verdes.
- `vendor/bin/sail artisan route:list --name=notaflows` → 5 rotas de backoffice com os middlewares `platform_role` da seção 4.2.
- `vendor/bin/sail npm run build` → exit 0.

**Não fazer:**
- Não colocar o botão "mostrar segredo": o segredo não é exibido a ninguém (D12).
- Não passar `NotaFlowsOrganizacao` inteiro ao Inertia — `$hidden` não protege contra `->only()`/`->makeVisible()` futuros.
- Não aceitar `venue_id` do corpo do request: o venue vem da rota com `scopeBindings()`.

**Armadilhas:** P5 (testar via HTTP/artisan reais), P12/P14 (e-mail/UUID), P6 (testar também com `finance`, papel inferior ao do admin que usa o fluxo).

### T2.10 — Documentação, smoke em homologação e fechamento

**Objetivo:** a fase termina com documentação do contrato de uso e o gate de smoke real registrado (critério do roadmap).

**Depende de:** T2.1–T2.9.

**Contrato:**
- Arquivo `docs/plans/notaflows/fase-2-provisionamento-ponta-a-ponta.md` permanece como spec; **não** criar doc nova além de: atualizar `docs/plans/notaflows/contracts/README.md` com a lista de rotas usadas pela fase-2 (6) e a premissa dos campos de resposta de `POST .../credenciais`; atualizar §11 do roadmap (índice) na revisão.
- **Smoke manual (gate humano, fora da suíte)** em homologação com o driver real: `NOTA_FLOWS_DRIVER=real vendor/bin/sail artisan notaflows:provisionar <venue>` → `notaflows:reconciliar` lista a org (exit 0) → `notaflows:rotacionar-credencial <venue>` → replay: repetir `notaflows:provisionar <venue>` (no-op, sem nova org). O uso efetivo do token delegado (escopos aceitos pelo `/oauth/token`) **não** é smokeado aqui (não há comando para isso e a fase não o cria); fica como evidência da primeira chamada delegada da fase-3 (D-5).
- Em caso de 422 por `escopos_maximos`/`limite_organizacoes`, **PARAR** e registrar como pendência externa (D3).

**Comportamento por modo:** N/A: documentação e procedimento manual.

**Erros e fail-closed:** o smoke nunca imprime segredo; falha de qualquer passo é registrada no relatório de revisão, não contornada.

**Segurança e privilégio:** credenciais reais só em `.env` local, nunca em argumento de comando nem no repositório.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsContratoPinadoTest::test_hash_dos_contratos_pinados_nao_mudou` (existente) | specs pinados intactos | leitura de arquivo | feature | falha se o YAML mudar |
| `NotaFlowsSegredoPermitidoTest::test_segredo_so_e_referenciado_por_classes_permitidas` (de T2.7) | allow-list de uso de `credencial_secret` | varredura de `app/` | feature | falha se um novo arquivo usar o campo |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → 0 falhas; total ≥ (suíte da fase-1) + 70.
- `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.
- `vendor/bin/sail artisan test --compact` → 0 falhas (suíte completa).
- Smoke manual executado em homologação e anotado na revisão (resultado de `notaflows:provisionar` e `notaflows:reconciliar`), **sem** segredo.

**Não fazer:**
- Não rodar smoke com `NOTA_FLOWS_DRIVER=fake` e declarar o gate cumprido.
- Não colar segredo em doc, log ou relatório.

**Armadilhas:** P25 (plano e resumo declaram vitória: o gate G-fase-2 só é cumprido com evidência do smoke real), P26 (dívidas com dono na seção 10).

## 7. Ordem de execução e dependências

```
T2.1 ─┬─▶ T2.3 ─┬─▶ T2.4 ─┬─▶ T2.5 ─┐
      │         │         ├─▶ T2.6 ─┼─▶ T2.9 ─▶ T2.10
T2.2 ─┘         └─▶ T2.8 ─┘         │
T2.2 + T2.1 ─────▶ T2.7 ────────────┘
```

T2.1 e T2.2 em paralelo; T2.5, T2.6, T2.7 e T2.8 em paralelo após suas dependências; T2.9 só depois das actions; T2.10 por último.

## 8. Critérios de saída

- [x] Rotas de provisionamento exigem chave localmente e o token do delegado pede só seus escopos — verificação: `vendor/bin/sail artisan test --compact tests/Unit/NotaFlows tests/Feature/NotaFlows` → 0 falhas (200 passed/1378 assertions), testes novos de T2.1 presentes.
- [x] Tabela `notaflows_organizacoes` na conexão `saas` com segredo criptografado e sem vazamento — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsOrganizacao` → ≥ 8 verdes (9 passed).
- [x] Provisionamento idempotente e recuperável (replay, crash entre passos, segredo perdido) — verificação: `vendor/bin/sail artisan test --compact --filter=ProvisionarOrganizacaoNotaFlowsActionTest` → ≥ 20 verdes (27 passed).
- [x] Rotação de segredo grava o novo segredo e invalida o token em cache — verificação: `--filter=RotacionarCredencialNotaFlowsActionTest` → ≥ 9 verdes (9 passed).
- [x] Encerramento apaga a credencial local só após sucesso do provedor — verificação: `--filter=EncerrarVinculoNotaFlowsActionTest` → ≥ 7 verdes (8 passed).
- [x] Resolver é o único consumidor do segredo (isolamento entre venues) — verificação: `--filter=CredencialResolverTest` → ≥ 8 verdes (10 passed); `grep -rn "credencial_secret" app --include=*.php` → só arquivos da allow-list de T2.7.
- [x] Reconciliação agendada, somente reporta divergências estruturais — verificação: `--filter=ReconciliarOrganizacoesCommandTest` → ≥ 9 verdes (12 passed); `vendor/bin/sail artisan schedule:list | grep notaflows:reconciliar` → 1 linha.
- [x] Backoffice e comandos operam sem expor segredo — verificação: `--filter="VenueNotaFlowsControllerTest|ProvisionarNotaFlowsCommandTest"` → ≥ 12 verdes (22 passed); `vendor/bin/sail npm run build` → exit 0.
- [x] Controle negativo dos mecanismos críticos (cast `encrypted`, `invalidar()` pós-rotação, escopos por principal, corpo congelado, ordem apagar×chamar) — verificação: 8 experimentos de remoção executados e registrados na revisão (`fase-2-...-code-review.md` §3): cada proteção removida faz a suíte falhar.
- [x] Suíte completa e formatação — verificação: `vendor/bin/sail composer test` → 0 falhas (4 skipped, 1255 passed/8514 assertions); `vendor/bin/sail bin pint --dirty --format agent` → sem pendências.
- [x] Smoke real em homologação: org provisionada, listada por `notaflows:reconciliar` (exit 0), replay sem duplicar, rotação operante — verificação: evidência humana (Sol) anotada na revisão (org `1226b410-…`, credencial `01a29a4a-…`, comandos e saídas sem segredo).

**Definição de pronto:** todos os critérios acima marcados pela revisão (`venus-revisa-plano`) com evidência, `docs/plans/notaflows/contracts/README.md` atualizado, índice do roadmap `Implementada`, nenhuma dívida sem dono.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Secret delegado aparece 1× e a gravação falha | recuperação por rotação (D5); log sem segredo | `test_falha_ao_gravar_segredo_nao_loga_segredo_e_recupera`, `test_credencial_sem_segredo_recupera_por_rotacao` |
| `revendedor_suspenso`/`revendedor_encerrado` em cascata | não altera estado local; sinaliza `ultimo_erro_codigo` e alerta no backoffice; reconciliação reflete `suspensa` | `test_revendedor_suspenso_nao_altera_estado`, `test_revendedor_suspenso_exibe_alerta`, `test_suspensa_remota_vira_suspenso_local` |
| `escopos_maximos`/`limite_organizacoes` insuficientes (premissa externa) | 422 propaga e para; sem reduzir escopos (D3) | `test_422_do_provedor_propaga_sem_avancar`; smoke T2.10 |
| Formato de resposta de `POST .../credenciais` não pinado (`RespostaGenerica`) | extração tolerante + fail-closed + recuperação por rotação | `test_criar_credencial_extrai_segredo_de_dados_e_da_raiz`; smoke |
| Mudança de nome/documento do venue entre tentativas | corpo congelado | `test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo` |
| Provisionamento concorrente (2 admins/CLI) | lock + unique | `test_lock_ocupado_nao_duplica` |
| Token em cache após rotação | `invalidar()` | `test_rotacao_invalida_token_em_cache` |
| Segredo vazando por serialização/Inertia/log | cast, `$hidden`, allow-list, varredura | `test_secret_nao_vaza_em_serializacao`, `test_show_nao_expoe_segredo`, `test_nenhum_segredo_em_log_auditlog_ou_ultimo_erro` |
| Paginação/`apos_id` do `GET /v1/revendedor/organizacoes` diferir do assumido | limite de 50 páginas; confirmar no smoke | `test_listagem_limita_paginas` |

## 10. Dívidas e pendências

| ID | Item | Dono / fase |
|---|---|---|
| D-1 | Reprovisionar venue com vínculo `encerrado` (nova geração de chave/linha) | fase futura (pós-MLP), dono: produto Neurabar |
| D-2 | Revogação individual de credencial (`DELETE .../credenciais/{clientId}`, fora do contrato pinado) e limpeza de órfãs (`credencial_irrecuperavel`) | fase futura; exige atualizar contrato pinado |
| D-3 | Rotação de `APP_KEY` exige recriptografar `credencial_secret` (e segredo de webhook da fase-6) — runbook | fase-6 (runbook de operação), dono: operação |
| D-4 | Regra "só o resolver lê o segredo" é imposta por teste de varredura (`test_segredo_so_e_referenciado_por_classes_permitidas`), não por tipo | T2.7; aceito |
| D-5 | Confirmado no smoke: `POST /v1/organizacoes` devolve recurso na raiz no 201 e em `dados` no replay 200. Ainda confirmar com a NotaFlows: nomes dos campos da resposta de `POST .../credenciais` (criação 201/replay 200) e `GET .../credenciais`, e parâmetro de paginação `apos_id` de `GET /v1/revendedor/organizacoes` | smoke T2.10, dono: Neurabar + NotaFlows |
| D-6 | Segredo de webhook (RD10, 2ª metade) | fase-6 |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Rotas de provisionamento exigem `Idempotency-Key` | T2.1 | `NotaFlowsRotas` | `NotaFlowsValidadorRequisicaoTest::test_rotas_de_provisionamento_exigem_chave` | 200 passed (suíte NotaFlows); `NotaFlowsContratoPinadoTest` confirma 10 rotas × YAML pinado |
| Delegado pede só seus escopos (RD16) | T2.1 | `NotaFlowsPrincipal`, `NotaFlowsTokenManager` | `NotaFlowsTokenManagerTest::test_delegado_envia_somente_seus_escopos` | 200 passed; `escopos_credencial_delegada` (5) sem `organizacoes:provisionar` |
| Vínculo na `saas`, 1 por venue (RD1, RD11) | T2.2 | migration, `NotaFlowsOrganizacao` | `NotaFlowsOrganizacaoModelTest::test_venue_id_e_unico` | `--filter=NotaFlowsOrganizacao` 9 passed; `migrate:status` `[3] Ran` |
| Credencial criptografada (RD10) | T2.2 | cast `encrypted` | `test_secret_fica_criptografado_no_banco` | 9 passed; experimento de remoção do cast → suíte falha |
| Segredo não vaza | T2.2, T2.9 | `$hidden`, allow-list Inertia | `test_secret_nao_vaza_em_serializacao`, `test_show_nao_expoe_segredo` | 9 passed · 22 passed; experimento de remoção de `$hidden` → falha |
| Cliente das 6 rotas do revendedor | T2.3 | `NotaFlowsOrganizacoesApi` | `NotaFlowsOrganizacoesApiTest::test_provisionar_envia_corpo_chave_e_principal_revendedor` | 14 passed |
| Provisionar org com `usuario_inicial` e `escopos` (RD1, RD16) | T2.4 | `ProvisionarOrganizacaoNotaFlowsAction` | `test_fluxo_feliz_chega_a_ativo` | 27 passed (vínculo 6 escopos, credencial 5) |
| Replay idempotente sem duplicar (RD13) | T2.4 | chave `neurabar:org:{venue}` | `test_chave_de_idempotencia_do_provisionamento_e_estavel`, `test_replay_da_organizacao_nao_duplica_linha` | 27 passed |
| Retomada por passo persistido | T2.4 | estados + corpo congelado | `test_falha_na_credencial_retoma_do_passo_persistido`, `test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo` | 27 passed; experimento de remoção do congelamento → falha |
| Recuperação do secret 1× por rotação | T2.4 | passo 6 | `test_credencial_sem_segredo_recupera_por_rotacao` | 27 passed |
| Validar documento/usuário/venue ativo | T2.4 | passo 1 | `test_cnpj_invalido_falha_fechado`, `test_sem_documento_falha_fechado` | 27 passed |
| Rotação grava segredo e invalida token | T2.5 | `RotacionarCredencialNotaFlowsAction` | `test_rotacao_grava_novo_segredo_e_audita`, `test_rotacao_invalida_token_em_cache` | 9 passed; experimento de remoção de `invalidar()` → falha |
| Encerrar vínculo e apagar credencial local | T2.6 | `EncerrarVinculoNotaFlowsAction` | `test_encerrar_apaga_credencial_e_marca_encerrado` | 8 passed; experimento de inversão apagar×chamar → falha |
| Resolver único e isolamento | T2.7 | `NotaFlowsCredencialResolver` | `test_isolamento_entre_venues`, `test_segredo_so_e_referenciado_por_classes_permitidas` | 10 passed · 2 passed; grep `credencial_secret` só na allow-list |
| Reconciliação (comando + schedule) | T2.8 | `ReconciliarOrganizacoesNotaFlowsAction`, `notaflows:reconciliar` | `ReconciliarOrganizacoesCommandTest::test_suspensa_remota_vira_suspenso_local`, `test_schedule_registrado` | 12 passed; `schedule:list` 1 linha (06:00) |
| `revendedor_suspenso` sinalizado, sem alterar estado | T2.4, T2.9 | `ultimo_erro_codigo`, alerta | `test_revendedor_suspenso_nao_altera_estado`, `test_revendedor_suspenso_exibe_alerta` | 27 passed · 22 passed |
| Status e ações no backoffice (papéis) | T2.9 | `VenueNotaFlowsController`, `Show.vue` | `VenueNotaFlowsControllerTest::test_finance_so_le_nao_age` | 22 passed; `route:list --name=notaflows` 5 rotas |
| Comandos sem imprimir segredo | T2.9 | 3 comandos | `ProvisionarNotaFlowsCommandTest::test_provisiona_e_nao_imprime_segredo` | 22 passed |
| Smoke real em homologação | T2.10 | procedimento manual | evidência humana | Sol: provisionar/reconciliar/rotacionar/replay exit 0; org `1226b410-…`, credencial `01a29a4a-…` (code-review §6.2) |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` e `vendor/bin/sail bin pint --dirty --format agent` verdes.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido com `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-2-provisionamento-ponta-a-ponta.md --nivel grande --testes`).
3. Cada proteção crítica (cast `encrypted`, `$hidden`, `invalidar()` pós-rotação, escopos por principal, corpo congelado, chave persistida de rotação, ordem apagar×chamar, allow-list do segredo) passa por experimento de remoção: a suíte precisa falhar.
4. Cada célula da matriz de modos tem teste pelo caminho real (action, artisan ou HTTP; nunca helper interno).
5. Critérios de saída marcados somente com evidência, incluindo o smoke real em homologação; o status do plano muda só aqui.
