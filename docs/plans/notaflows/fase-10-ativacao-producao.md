# fase-10 — Ativação de produção (testar certificado + trocar ambiente) (plano detalhado)

> **Status: Implementada** (2026-12-30) · **Nível:** grande. Estados e quem os altera: `fluxo.md` §4. Revisão Vênus 2026-12-30: critérios de saída (seção 8) confirmados com evidência; smoke real executado (gate humano da Sol).

> Parte de [notaflows-roadmap.md](notaflows-roadmap.md). Depende de: fase-3 ([spec](fase-3-configuracao-fiscal-api.md)), fase-6 ([spec](fase-6-sincronizacao-webhook.md)). Decisões herdadas: **RD8 (revisada)**, **RD14**, **RD21**; requisito §5 item 12; riscos §10. Contrato pinado: `contracts/v1.yaml` 2.0.0 (`POST /v1/certificados/{referencia}/testar`, `PATCH /v1/emitentes/{referencia}`). Guia público: `https://api.nota-flows.com/docs/guias/ativacao-producao`. Convenção de mensagens: backend em inglês estável, tradução no Vue (`resources/translations/{locale}/*.json`).

## 1. Objetivo e fora de escopo

**Objetivo.** O admin do venue (`owner`/`general_manager`, RD21), pela página Fiscal do Settings: (a) **testa o certificado A1** contra a SEFAZ de homologação (grava `testado_em` na NotaFlows) e (b) **alterna o ambiente do emitente** `homologacao` ⇄ `producao` (ida e volta, sem carência), com checklist "pronto para produção", avisos, auditoria e estados de erro claros. Notas que terminam em `erro` por um gate de produção da plataforma passam a mostrar o **motivo classificado** (pendência do venue × pendência da plataforma). Os pré-requisitos da **plataforma** (chave global `FISCAL_PRODUCAO_HABILITADA`, CSRT por UF exigente, responsável técnico, município NFS-e) continuam externos: são **sinalizados como pendências informadas**, nunca contornados.

**Dívidas absorvidas:** fase-3 **D-1** (somente a parte "PATCH do emitente", restrita ao campo `ambiente`; edição dos dados cadastrais do emitente continua fora) e fase-3 **D-2** (somente `testar`; substituir/revogar/renovar continuam fora).

**Fora de escopo (e quem absorve):**

| Item | Destino |
|---|---|
| Edição de dados cadastrais do emitente via `PATCH` (razão social, IE, CRT…) | continua dívida fase-3 D-1 (parcial) — fase futura |
| Substituir/revogar certificado, renovação automática | dívida fase-3 D-2 (parcial) — fase futura |
| Habilitar `FISCAL_PRODUCAO_HABILITADA`, CSRT, `infRespTec`, município NFS-e | plataforma NotaFlows (externo; runbook T10.9) |
| NFS-e municipal, NFe modelo 55, contingência offline | fora do roadmap / fases futuras |
| Persistir `testado_em` localmente | **não** — o dado vive na NotaFlows e é lido ao vivo (D1) |
| Virada efetiva para produção do primeiro venue | gate humano da Sol (smoke T10.8); não automatizável |

## 2. Estado de partida

| Item | Situação | Como foi verificado |
|---|---|---|
| Rotas `testar` e `PATCH emitente` no contrato pinado | presentes; `testar`: escopo `certificados:gerir`, body `PayloadGenerico`, 200 `RespostaGenerica` (`dados` livre), erros 401/403/422/429/500 documentados (409/502/503 **não** constam no YAML; vêm do guia) ; `PATCH`: escopo `organizacoes:gerir`, 200 `RespostaEmitente` | `docs/plans/notaflows/contracts/v1.yaml:435,1286` |
| `Certificado.testado_em` no GET de certificados | existe (`date-time`, nullable) | `v1.yaml:6633` (schema `Certificado`) |
| Escopos da credencial delegada | `certificados:gerir` e `organizacoes:gerir` já incluídos (RD16) | `config/notaflows.php` `escopos_credencial_delegada` |
| `NotaFlowsConfiguracaoFiscalApi` | tem `criarEmitente`, `listarEmitentes`, `listarSeries`, `criarSerie`, `enviarCertificado`, `listarCertificados`, `definirCsc`; **não** tem `testar` nem `PATCH` | `app/Services/NotaFlows/NotaFlowsConfiguracaoFiscalApi.php` |
| Idempotência | `/v1/certificados/{ref}/testar` e `PATCH /v1/emitentes/{ref}` **não** estão em `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` (e o validador só exige chave em `POST` listado); sem chave, o cliente **não** repete automaticamente (`permiteRepeticao` só para GET/HEAD ou com chave) → falha transitória vira retry **manual** | `NotaFlowsRotas.php`, `NotaFlowsClient.php:267` |
| Mapeamento de erros do provedor | status 400/422→`NotaFlowsValidacaoException`; 409→`NotaFlowsConflitoException`; 5xx (inclui 502/503)→`NotaFlowsServidorException` (distinguir por `codigo()`); `deErroDoProvedor` devolve intacto 409 ≠ `operacao_em_andamento` e 5xx vira `provedor_indisponivel` | `NotaFlowsProblema.php:52-58`, `NotaFlowsConfiguracaoFiscalException.php` |
| Checklist atual | `ConsultarSituacaoFiscalNotaFlowsAction`: emitente+série+CSC+certificado ativo/não vencido; **não lê `testado_em`**; qualquer ambiente ≠ `homologacao` gera `ambiente_inesperado` (portanto hoje produção **nunca** é "pronto") | `app/Actions/NotaFlows/ConsultarSituacaoFiscalNotaFlowsAction.php:90` |
| Consumidores de `pronto` | `NotaFlowsSmokeEmissaoCommand` (exige `ambiente=homologacao` e `pronto`), `NotaFlowsSmokeFiscalCommand`, `VenueFiscalController::edit/situacao` | `grep` em `app/` |
| Motivo da nota em `erro` | `SincronizarFiscalNoteAction` grava `motivo_provedor` (texto do GET `motivo`, truncado em 500) e `ambiente` da nota; `FiscalNoteResource` expõe `motivo_provedor`; `FiscalNote/Index.vue` mostra `Provider reason: …`. **Não há classificação** dos motivos de gate e **o formato exato do `motivo`** (código estável × texto livre) **não está no contrato** — `motivo` é `string` livre no YAML | `SincronizarFiscalNoteAction.php:177`, `FiscalNoteResource.php`, `Index.vue:495`, `v1.yaml:6453` |
| Webhook → motivo | `nota.erro` dispara `SincronizarFiscalNoteAction` (GET) pelo `ProcessarWebhookNotaFlowsJob`; o motivo chega pelo GET | `app/Jobs/NotaFlows/ProcessarWebhookNotaFlowsJob.php` |
| `VenueFiscalSettings` | colunas `emitente_referencia`, `certificado_referencia`, `certificado_titular_cnpj`, `certificado_valido_ate`, `certificado_enviado_em`, `csc_configurado_em`, gatilhos; **sem** coluna de ambiente/testado | `app/Models/Settings/VenueFiscalSettings.php` |
| UI/rotas | `settings.fiscal.{edit,update,emitente,certificado,csc,gatilhos,situacao}` sob `module:fiscal_note` + `role:owner,general_manager`; página `Settings/Fiscal.vue` (431 linhas) com checklist e formulários Inertia | `routes/web/operational.php:305`, `resources/js/Pages/Settings/Fiscal.vue` |
| Padrão de Actions fiscais | lock `Cache::lock('notaflows:fiscal:'.$venue->id)`, `AuditLogger::record`, log estruturado sem segredo, exceções `NotaFlowsConfiguracaoFiscalException::porCodigo`, `falhar()` do controller com `NotaFlowsMensagensFiscais` | `EnviarCertificadoNotaFlowsAction.php`, `VenueFiscalController.php` |
| Smoke atual | `notaflows:smoke-fiscal` e `smoke-emissao` recusam ambiente de produção do Laravel; emissão smoke recusa emitente fora de `homologacao` | `NotaFlowsSmokeFiscalCommand.php`, `NotaFlowsSmokeEmissaoCommand.php:127` |
| Fakes | `FakeNotaFlowsClient::responder(metodo, caminho, resposta\|exceção)` + `requisicoes()` | `app/Services/NotaFlows/FakeNotaFlowsClient.php` |
| Suíte/QA | testes em `tests/Feature/NotaFlows` (PHPUnit); comando de QA do projeto: `vendor/bin/sail artisan test --compact`, `vendor/bin/sail bin pint --dirty --format agent`, `vendor/bin/sail npm run build` | `AGENTS.md`; confirmar no implementador (`composer.json` não tem script `qa`) |
| Mascaramento | em teste o cliente é o Fake (sem rede) e o usuário de teste é owner; a proteção de papel só se prova com `role` ≠ owner/GM no mesmo request | `tests/Feature/NotaFlows/VenueFiscalControllerTest.php` (padrão) |

## 3. Decisões

**D1 — Onde mora `testado_em`.** Opções: (a) coluna local em `VenueFiscalSettings`; (b) ler ao vivo do GET `/v1/certificados` (campo `testado_em` já no schema). **Escolha: (b), sem coluna nova.** Motivo: `ConsultarSituacao...` já lista certificados ao vivo; o dado muda no provedor (substituição de certificado zera o teste, a confirmar no smoke) e um espelho local ficaria desatualizado e seria bypassável. Consequência: sem migration; o checklist reflete a verdade do provedor; `indisponivel` (falha de leitura) continua nunca `pronto`.

**D2 — Semântica do checklist.** Opções: manter `pronto` só homologação × estender. **Escolha:** `pronto` passa a significar "pronto para emitir **no ambiente vigente do emitente**": homologação → checklist atual; `producao` → checklist atual **+ certificado testado**; ambiente fora de `homologacao|producao` (ou ausente com emitente configurado) → `ambiente_inesperado`. Novo bloco `producao: {pronto, pendencias}` responde "posso virar para produção?" independentemente do ambiente atual: pendências = as do checklist base (exceto `ambiente_inesperado`) + `certificado_nao_testado` + (`ambiente_homologacao` enquanto ainda não alternado). Motivo: o smoke de emissão e o painel hoje consomem `pronto`; não mudar o significado em homologação preserva-os, e produção deixa de ser permanentemente "inesperada". Consequência: testes da fase-3 que afirmam `ambiente_inesperado` para `producao` são **atualizados** (T10.5), não removidos.

**D3 — Gate local antes do PATCH para produção (fail-closed local).** Opções: confiar só no gate da plataforma × bloquear localmente. **Escolha:** bloquear localmente com `producao_checklist_incompleto` se `producao.pendencias` (exceto `ambiente_homologacao`) não estiver vazio; ida para homologação nunca é bloqueada pelo checklist (somente por vínculo/credencial/indisponibilidade). Motivo: evita notas reais em `erro` por culpa do venue e é o requisito §5 item 12; o gate da plataforma continua sendo a defesa final. Consequência: o PATCH não é enviado com pendência conhecida.

**D4 — Confirmação explícita para produção e aviso.** `PUT /settings/fiscal/ambiente` com `ambiente=producao` exige `confirmar=true` (checkbox "I understand each note uses the environment at the time of issuance; automatic triggers will emit real notes"). O resultado devolve `gatilhos_automaticos: bool` (salão ou delivery em `automatico`) e `notas_nao_enviadas: int` (notas `aguardando|enviando|falhou` do venue) para a UI avisar; **aviso, não bloqueio** (cada nota carrega o ambiente do instante da solicitação — guia). Consequência: sem estado novo.

**D5 — Idempotência/retry do `testar` e do `PATCH`.** Sem `Idempotency-Key` (rotas não a exigem — D7 da fase-1 permanece) e **sem retry automático** (cliente só repete GET ou chamada com chave); 502/503/429/5xx viram erro com **retry manual** na UI. `PATCH ambiente` é naturalmente idempotente; `testar` é seguro de repetir. Consequência: nenhuma chave nova, `NotaFlowsRotas` intocado (teste de contrato prova).

**D6 — Mapeamento de erros (códigos estáveis da UI).** 409 `certificado_nao_ativo`→`certificado_nao_ativo` (já existe; passa a ser mapeado — hoje o 409 passaria cru); 422 `emitente_nao_encontrado`→`emitente_inconsistente` (existente; indica divergência local×provedor); 502 `sefaz_resposta_ilegivel`→novo `sefaz_resposta_ilegivel`; 503 `sefaz_indisponivel`→novo `sefaz_indisponivel`; demais 5xx/429/conexão→`provedor_indisponivel`; 401→`credencial_invalida`; 403→`credencial_sem_permissao`. Resposta 200 com `dados.disponivel !== true` ⇒ **não é sucesso**: código `certificado_nao_aprovado` (a SEFAZ respondeu, mas o serviço não está disponível/aprovou) e nenhuma afirmação de "testado"; a verdade do checklist continua sendo o `testado_em` do GET.

**D7 — Classificação dos motivos de gate nas notas.** Como o formato de `motivo` não é contratual, a classificação é **defensiva**: procura, de forma case-insensitive, os tokens `producao_desabilitada`, `certificado_nao_testado`, `municipio_nfse_nao_habilitado`, `csrt_nao_configurado` e `FalhaAntesDoEnvio` dentro de `motivo_provedor` (texto original **sempre** preservado e exibido). Sem token reconhecido ⇒ nada classificado (comportamento atual). Só classifica notas em `erro` (RD14: sinalização, nunca bypass). O smoke real (T10.8) confirma o formato; divergência vira dívida registrada, não silêncio.

**D8 — Tipos de pendência do gate.** `venue` (o admin resolve: `certificado_nao_testado` → botão Testar) × `plataforma` (informar à NotaFlows: `producao_desabilitada`, `csrt_nao_configurado`, `municipio_nfse_nao_habilitado`, responsável técnico) × `desconhecido-pre-envio` (`FalhaAntesDoEnvio` → tentar novamente/contatar suporte). Reenvio/reemissão seguem as regras de estado da fase-5/6 (nenhuma ação nova).

**D9 — Auditoria.** `AuditLogger::record('notaflows.fiscal.certificado_testado', $settings, null, {certificado_referencia, disponivel, codigo_status, testado_em})` e `'notaflows.fiscal.ambiente_alterado', $settings, {ambiente: antes}, {ambiente: depois, confirmado: bool}`. Falhas viram log estruturado (`notaflows.fiscal.certificado_teste_falhou`, `notaflows.fiscal.ambiente_falhou`) com `venue_id`, `etapa`, `codigo`; **nunca** corpo de resposta, referências de certificado em log de falha não são segredo mas PFX/senha/CSC não existem nesta fase.

**D10 — Pré-requisitos da plataforma na UI.** Lista estática traduzida ("informed by NotaFlows — cannot be verified from here"): chave global de produção, CSRT por UF exigente (PR, SC, PE, AL, MT, PB, TO), responsável técnico, município NFS-e (n/a para NFC-e, omitido da UI; mantido no runbook). Exibida quando `producao.pronto` ou `ambiente=producao`. Nunca marcada como "OK"; é texto informativo.

**D11 — Smoke.** Novo comando `notaflows:smoke-ativacao` (homologação do Laravel; recusa `production`), segue o padrão `NotaFlowsSmokeFiscalCommand`, usa as mesmas Actions; a ida para `producao` exige `--confirmo-chave-global-desligada` **e** gatilhos NFC-e do venue ambos `manual` **e** zero notas `aguardando|enviando|falhou`; sempre restaura `homologacao` no `finally` e confirma por GET. Motivo: a ida de teste a `producao` com a chave global ligada poderia emitir nota real.

## 4. Modelo de dados / contratos externos

**Sem migration, sem coluna nova** (D1).

**Contratos NotaFlows consumidos (principal delegado do venue):**

| Rota | Escopo | Request | Sucesso | Erros relevantes |
|---|---|---|---|---|
| `POST /v1/certificados/{referencia}/testar` | `certificados:gerir` | `{}` (corpo ignorado; JSON vazio) | `200 {dados:{disponivel:bool, codigo_status:int\|null, testado_em:date-time}}` | `409 certificado_nao_ativo`, `422 emitente_nao_encontrado`, `502 sefaz_resposta_ilegivel`, `503 sefaz_indisponivel`, 401/403/429/500 |
| `PATCH /v1/emitentes/{referencia}` | `organizacoes:gerir` | `{"ambiente":"producao"\|"homologacao"}` (**somente esse campo**) | `200` `RespostaEmitente` (`ambiente`, `ativo`, `csc_configurado`, `series`) | 401/403/422/429/500 |
| `GET /v1/certificados` | `certificados:gerir` | — | `dados[].testado_em` (nullable) | — |
| `GET /v1/emitentes` | — | — | `dados[].ambiente` | — |

**Rotas Neurabar novas** (grupo `settings.fiscal`, mesmo middleware `module:fiscal_note`+`role:owner,general_manager`):

| Rota | Nome | Request | Resposta | Throttle |
|---|---|---|---|---|
| `POST /settings/fiscal/certificado/testar` | `settings.fiscal.certificado.testar` | vazio | redirect `back()` com `success` ou `errors.fiscal` | `throttle:5,1` |
| `PUT /settings/fiscal/ambiente` | `settings.fiscal.ambiente` | `ambiente` (`homologacao\|producao`), `confirmar` (obrigatório e `accepted` se `producao`) | redirect `back()` com `success` ou `errors.fiscal`; aviso em flash `ambiente_aviso` (`{gatilhos_automaticos, notas_nao_enviadas}`) | `throttle:5,1` |

**Contrato de `situacao` (estendido, retrocompatível):**
`certificado.testado_em: ?string` (ISO-8601 ou `null`) e `producao: {pronto: bool, pendencias: list<string>}`. Pendências possíveis em `producao.pendencias`: as do base (`emitente`, `serie_nfce`, `csc`, `certificado`, `certificado_vencido`, `vinculo`, `indisponivel`) + `certificado_nao_testado`, `ambiente_homologacao`. `ambiente_inesperado` só para valor de ambiente desconhecido.

**Resource da nota (estendido):** `gate_producao: null | {codigo: string, tipo: 'venue'|'plataforma'|'pre_envio', mensagem: string}`.

**Códigos novos de erro estável (UI):** `sefaz_indisponivel`, `sefaz_resposta_ilegivel`, `certificado_nao_aprovado`, `certificado_sem_referencia`, `producao_checklist_incompleto`, `ambiente_invalido`, `ambiente_confirmacao_ausente`. Mensagens em inglês em `NotaFlowsMensagensFiscais`; `CODIGOS` e `NotaFlowsConfiguracaoFiscalException::CODIGOS` atualizados.

## 5. Mecanismos × modos de execução

| Mecanismo | HTTP (Inertia, request do venue) | Worker/Job | Job `sync` em requisição | CLI (smoke) | Teste |
|---|---|---|---|---|---|
| Lock `notaflows:fiscal:{venue}` (120 s; `block(5)`) | Actions `testar`/`alternar` adquirem e **liberam no `finally`**; falha de lock → `fiscal_em_andamento` (409) | N/A: nenhuma das duas Actions roda em job | N/A | idem HTTP | `Cache` array; teste de lock ocupado |
| Contexto de tenant (`app('tenant')`, conexão operacional) | middleware do venue já define; Action recebe `Venue` | N/A | N/A | `ExecutarNoContextoDoVenue` define/restaura (padrão fase-3/5) | factory do venue; contexto restaurado após o comando |
| Token OAuth delegado (cache Redis por principal) | `NotaFlowsCredencialResolver::principalDoVenue` → cliente cacheia; 401 não é repetido pela Action | N/A | N/A | idem | `FakeNotaFlowsClient` |
| Leitura ao vivo (`listarEmitentes`/`listarCertificados`) | uma leitura por chamada à situação; falha → `indisponivel` | N/A | N/A | idem | `Http::fake`/Fake |
| Auditoria (`AuditLogger`, ator = `Auth::user()`) | ator = usuário logado | N/A | N/A | ator `null` (CLI) | asserção em `AuditLog` |
| Flash `ambiente_aviso` | define na resposta; consumido na próxima visita | N/A | N/A | N/A | teste de controller |
| Erro no meio | `PATCH` falha ⇒ nada local mudou (não há estado local); `testar` falha ⇒ nada gravado local; auditoria só após sucesso do provedor | N/A | N/A | `finally` do smoke restaura `homologacao` | testes de falha com exceção do Fake |

**Interações:**
- `AlternarAmbiente...` × `ConsultarSituacao...`: a Action **lê** a situação ao vivo para aplicar o gate D3; a leitura não grava estado, então não há desfazimento mútuo. Se a leitura falha (`indisponivel`), a ida para produção é **recusada** (`provedor_indisponivel`), nunca presumida pronta. Teste: `test_producao_recusada_quando_situacao_indisponivel`.
- `Testar` × `Enviar certificado`: ambos usam o mesmo lock por venue; um não roda durante o outro (409 `fiscal_em_andamento`). Teste: `test_testar_com_lock_ocupado`.
- `Alternar` × emissão automática (`AgendarEmissaoAutomaticaNfceAction`/`EmitirNfceJob`): a nota carrega o ambiente do emitente no instante da solicitação no provedor; o Neurabar não faz cache do ambiente. Cooperam por construção (nenhum estado local de ambiente); o aviso D4 cobre o risco operacional.
- `Alternar` × smoke de emissão: o smoke de emissão exige `homologacao`; depois de uma ida para produção e esquecimento de voltar, o smoke recusa (comportamento desejado).

## 6. Tarefas

### T10.1 — Camada de API: `testarCertificado` e `atualizarAmbienteEmitente`

**Objetivo:** `NotaFlowsConfiguracaoFiscalApi` passa a chamar as duas rotas pinadas, com validação local fail-closed e sem vazar corpo.

**Depende de:** D5, D6.

**Contrato:**
- `App\Enums\AmbienteFiscal` (string backed): `Homologacao = 'homologacao'`, `Producao = 'producao'`.
- `NotaFlowsConfiguracaoFiscalApi::testarCertificado(NotaFlowsPrincipal $principal, string $certificadoReferencia): array{disponivel: ?bool, codigo_status: ?int, testado_em: ?string}` — `POST /v1/certificados/{ref}/testar` com corpo `[]`, **sem** `Idempotency-Key`; `NotaFlowsRequisicaoInvalidaException` (`principal_invalido`/`requisicao_invalida`) se o principal não for delegado ou a referência não for UUID; `NotaFlowsProtocoloException` (`resposta_invalida`) se a resposta não for objeto.
- `NotaFlowsConfiguracaoFiscalApi::atualizarAmbienteEmitente(NotaFlowsPrincipal $principal, string $emitenteReferencia, AmbienteFiscal $ambiente): array{referencia: string, ambiente: ?string, ativo: ?bool, csc_configurado: ?bool}` — `PATCH /v1/emitentes/{ref}` com corpo exatamente `['ambiente' => $ambiente->value]`; mesmas exceções de validação; `resposta_invalida` se a resposta não trouxer `referencia` UUID igual à pedida.
- `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA` **não muda**.

**Comportamento por modo:** N/A: sem estado compartilhado (classe sem estado, `final`).

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| principal revendedor | exceção local, sem I/O | — | `principal_invalido` | `NotaFlowsConfiguracaoFiscalApiTest::test_testar_certificado_exige_principal_delegado` |
| referência não-UUID | exceção local, sem I/O | — | `requisicao_invalida` | `...::test_testar_certificado_valida_uuid` |
| resposta sem `dados` objeto | exceção de protocolo | 200 | `resposta_invalida` | `...::test_testar_certificado_resposta_invalida` |
| PATCH devolve outra referência | exceção de protocolo | 200 | `resposta_invalida` | `...::test_patch_emitente_referencia_divergente` |
| 409/422/502/503 do provedor | exceção tipada do cliente (intacta) | idem | `codigo()` do problema | `...::test_testar_certificado_propaga_erros_tipados` |

**Segurança e privilégio:** só principal delegado (escopos `certificados:gerir`/`organizacoes:gerir` já concedidos, RD16); corpo do PATCH restrito a `ambiente` (allow-list de um campo — nenhum campo cadastral). Nada de corpo de resposta em mensagens de exceção.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsConfiguracaoFiscalApiTest::test_testar_certificado_envia_post_sem_chave` | método/caminho corretos, corpo `[]`, sem `Idempotency-Key`, retorna `testado_em` | `FakeNotaFlowsClient::requisicoes()` | Fake + principal delegado | falha se a chamada enviasse chave ou outro caminho |
| `...::test_patch_emitente_envia_somente_ambiente` | corpo é exatamente `{"ambiente":"producao"}` | idem | idem | falha se o corpo carregasse outro campo |
| `...::test_testar_certificado_exige_principal_delegado` / `_valida_uuid` | validação local antes de I/O (`requisicoes()` vazio) | idem | idem | falha se a validação for removida |
| `NotaFlowsContratoPinadoTest::test_rotas_testar_e_patch_emitente_pinadas` | as duas rotas existem em `v1.yaml` com os escopos esperados e **não** exigem chave | leitura do YAML pinado | `Symfony\Yaml` | falha se a rota sumir do YAML ou entrar em `EXIGEM_CHAVE_IDEMPOTENCIA` |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsConfiguracaoFiscalApiTest` → 0 falhas, com os 6 testes novos acima.
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest` → 0 falhas.

**Não fazer:**
- Não adicionar `Idempotency-Key` nem as rotas a `EXIGEM_CHAVE_IDEMPOTENCIA` — o provedor não a exige e o validador passaria a recusar chamadas válidas.
- Não aceitar `ambiente` como `string` solta — use o enum; valor inválido nunca chega ao provedor.
- Não enviar campos cadastrais no PATCH — o contrato é `PayloadGenerico` e os campos editáveis não estão pinados (dívida D-1 parcial).

**Armadilhas:** P10 (nomes do plano = código), P15 (mapeamento incompleto de erros), P12.

### T10.2 — Mapeamento de erros e mensagens

**Objetivo:** 409/422/502/503 do `testar` e falhas do PATCH viram códigos estáveis com mensagens em inglês traduzíveis.

**Depende de:** T10.1, D6.

**Contrato:**
- `NotaFlowsConfiguracaoFiscalException::deErroDoProvedor()` passa a mapear, **antes** do tratamento genérico: `NotaFlowsConflitoException` com `codigo()==='certificado_nao_ativo'` → `porCodigo('certificado_nao_ativo', 409)`; `NotaFlowsServidorException` com `codigo()==='sefaz_indisponivel'` → `porCodigo('sefaz_indisponivel', 503, retryAfter)`; com `'sefaz_resposta_ilegivel'` → `porCodigo('sefaz_resposta_ilegivel', 502)`; `NotaFlowsValidacaoException` com `codigo()==='emitente_nao_encontrado'` → `porCodigo('emitente_inconsistente', 422)`. Demais comportamentos **inalterados**.
- `NotaFlowsConfiguracaoFiscalException::CODIGOS` e `NotaFlowsMensagensFiscais::CODIGOS/MENSAGENS` ganham: `sefaz_indisponivel` ("The SEFAZ test service is unavailable. Please try again later."), `sefaz_resposta_ilegivel` ("SEFAZ returned an unreadable response. Please try again."), `certificado_nao_aprovado` ("The certificate test was not approved by SEFAZ. Please try again."), `certificado_sem_referencia` ("Send the certificate before testing it."), `producao_checklist_incompleto` ("Complete the production checklist before switching environments."), `ambiente_invalido` ("The environment is invalid."), `ambiente_confirmacao_ausente` ("Confirm the environment change to continue.").
- Traduções pt/es/(demais locales existentes) em `resources/translations/{locale}/Fiscal.json` para cada mensagem nova.

**Comportamento por modo:** N/A: funções puras/constantes.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| 503 `sefaz_indisponivel` | erro com retry manual | 503 | `sefaz_indisponivel` | `NotaFlowsConfiguracaoFiscalExceptionTest::test_mapeia_sefaz_indisponivel` |
| 502 `sefaz_resposta_ilegivel` | idem | 502 | `sefaz_resposta_ilegivel` | `...::test_mapeia_sefaz_resposta_ilegivel` |
| 409 `certificado_nao_ativo` | erro estável | 409 | `certificado_nao_ativo` | `...::test_mapeia_certificado_nao_ativo_409` |
| 422 `emitente_nao_encontrado` | erro estável | 422 | `emitente_inconsistente` | `...::test_mapeia_emitente_nao_encontrado` |
| 500 genérico | continua `provedor_indisponivel` | 500 | `provedor_indisponivel` | `...::test_5xx_generico_inalterado` |
| código desconhecido | mensagem genérica | — | — | `NotaFlowsMensagensFiscaisTest::test_codigo_desconhecido_cai_na_generica` |

**Segurança e privilégio:** mensagens nunca incluem `detalhe` do provedor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| os 5 testes de `deErroDoProvedor` acima | mapeamento por `codigo()` | chamada estática com exceção real do `NotaFlowsProblema` | unitário | falha se o ramo for removido (cai em `provedor_indisponivel`/cru) |
| `FiscalTraducoesTest::test_codigos_novos_tem_traducao_em_todos_locales` | cada mensagem nova existe em todos os `Fiscal.json` | leitura dos JSON | filesystem | falha se um locale ficar sem a chave |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsConfiguracaoFiscalExceptionTest|NotaFlowsMensagensFiscaisTest|FiscalTraducoesTest'` → 0 falhas.

**Não fazer:**
- Não mapear todo 5xx para `sefaz_indisponivel` — só quando o `codigo()` do problema for esse; 502/503 sem o código seguem `provedor_indisponivel`.
- Não transformar 409 `certificado_nao_ativo` em sucesso ("já configurado") — aqui o certificado precisa estar ativo.

**Armadilhas:** P15, P10.

### T10.3 — `TestarCertificadoNotaFlowsAction`

**Objetivo:** o venue dispara o teste do certificado ativo e recebe `testado_em`/resultado, com auditoria e sem estado local novo.

**Depende de:** T10.1, T10.2, D1, D5, D6, D9.

**Contrato:**
- `App\Actions\NotaFlows\TestarCertificadoNotaFlowsAction::__construct(NotaFlowsConfiguracaoFiscalApi $api, NotaFlowsCredencialResolver $resolver)`.
- `execute(Venue $venue): array{aprovado: bool, disponivel: ?bool, codigo_status: ?int, testado_em: ?string, certificado_referencia: string}`.
- Fluxo: (1) lock `notaflows:fiscal:{venue}` (`block(5)`; falha → `NotaFlowsProvisionamentoException('Configuração fiscal já está em andamento.', 'fiscal_em_andamento')`); (2) `VenueFiscalSettings` do venue; `certificado_referencia` UUID válida, senão `NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_sem_referencia', 409)`; (3) `principalDoVenue`; (4) `testarCertificado`; (5) `aprovado = (disponivel === true && testado_em !== null)`; se não aprovado ⇒ `NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_nao_aprovado', 422)` e **sem** auditoria de sucesso; (6) auditoria `notaflows.fiscal.certificado_testado` + log `info`; (7) retorno. Erros do provedor via `deErroDoProvedor`. Lock liberado no `finally`.
- **Não grava** coluna local (D1).

**Comportamento por modo:**
- HTTP: roda na requisição; lock liberado no `finally`.
- Job/`sync`: N/A: não há job.
- CLI: mesmo caminho (smoke T10.8).
- Erro no meio: exceção do provedor ⇒ lock liberado, nenhuma auditoria de sucesso, log `warning` com `codigo`.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| vínculo inexistente/inoperante | exceção do resolver | — | `vinculo_inexistente`/`vinculo_em_estado_invalido` | `TestarCertificadoNotaFlowsActionTest::test_vinculo_inoperante` |
| sem `certificado_referencia` | recusa sem I/O | 409 | `certificado_sem_referencia` | `...::test_sem_certificado_local` |
| lock ocupado | recusa | 409 | `fiscal_em_andamento` | `...::test_lock_ocupado` |
| 200 `disponivel:false` | recusa | 422 | `certificado_nao_aprovado` | `...::test_disponivel_false_nao_e_sucesso` |
| 409/422/502/503 | códigos de T10.2 | idem | idem | `...::test_erros_do_provedor_mapeados` (data provider) |

**Segurança e privilégio:** só a Action chama; autorização é do controller (owner/general_manager, T10.6). Log sem corpo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `TestarCertificadoNotaFlowsActionTest::test_sucesso_retorna_testado_em_e_audita` | POST correto à referência local; auditoria gravada; nenhuma coluna alterada | Action + Fake | venue com settings/vínculo | falha se a auditoria faltar ou se alterar `VenueFiscalSettings` |
| `...::test_disponivel_false_nao_e_sucesso` | 200 com `disponivel:false` não aprova nem audita sucesso | idem | idem | falha se `aprovado` for derivado só do status HTTP |
| `...::test_erros_do_provedor_mapeados` | 409/422/502/503/401/403 → códigos estáveis | idem | idem | falha se o mapeamento sumir |
| `...::test_lock_liberado_apos_erro` | lock não vaza após exceção | idem | `Cache` | falha se o `finally` for removido |
| `...::test_nao_repete_automaticamente_em_503` | uma única requisição em 503 | Fake `requisicoes()` | idem | falha se houvesse retry automático |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=TestarCertificadoNotaFlowsActionTest` → 0 falhas, ≥ 9 testes (5 acima + 4 linhas da tabela de erros que não são o data provider).

**Não fazer:**
- Não persistir `testado_em` localmente (D1).
- Não tratar HTTP 200 como "testado" sem `disponivel===true` e `testado_em`.
- Não repetir automaticamente 502/503 dentro da Action — retry é manual (D5).

**Armadilhas:** P1 (lock tem `finally`), P5, P15.

### T10.4 — `AlternarAmbienteEmitenteNotaFlowsAction`

**Objetivo:** alternar `homologacao` ⇄ `producao` com gate local, confirmação, auditoria e avisos.

**Depende de:** T10.1, T10.2, T10.5, D2, D3, D4, D9.

**Contrato:**
- `App\Actions\NotaFlows\AlternarAmbienteEmitenteNotaFlowsAction::__construct(NotaFlowsConfiguracaoFiscalApi $api, NotaFlowsCredencialResolver $resolver, ConsultarSituacaoFiscalNotaFlowsAction $situacao)`.
- `execute(Venue $venue, AmbienteFiscal $ambiente, bool $confirmado): array{alterado: bool, ambiente: string, ambiente_anterior: ?string, gatilhos_automaticos: bool, notas_nao_enviadas: int}`.
- Fluxo: (1) lock (como T10.3); (2) `emitente_referencia` UUID em `VenueFiscalSettings`, senão `fiscal_emitente_ausente` (409); (3) `ConsultarSituacao` ao vivo: `indisponivel` ⇒ `provedor_indisponivel` (recusa); (4) se ambiente atual **já é** o pedido ⇒ retorna `alterado=false` sem PATCH e sem auditoria; (5) se `Producao`: `$confirmado` falso ⇒ `ambiente_confirmacao_ausente` (422) **antes** de qualquer PATCH; `producao.pendencias` (excluída `ambiente_homologacao`) não vazia ⇒ `producao_checklist_incompleto` (409, com a lista em `erros()`? **não** — sem detalhe no erro; a UI lê a situação); (6) PATCH; (7) valida `resposta.ambiente === $ambiente->value`, senão `resposta_invalida`; (8) auditoria `notaflows.fiscal.ambiente_alterado` (`before`: ambiente anterior; `after`: ambiente, `confirmado`); log `info`; (9) conta `notas_nao_enviadas` (`FiscalNote` do venue em `aguardando|enviando|falhou`) e `gatilhos_automaticos` (`nfce_gatilho_salao` ou `nfce_gatilho_delivery` = `GatilhoEmissao::Automatico`; confira o case real do enum). Lock liberado no `finally`.

**Comportamento por modo:**
- HTTP: idem T10.3.
- CLI: mesmo caminho; ator da auditoria `null`.
- Erro no meio: falha no PATCH ⇒ nada local gravado; falha após PATCH (auditoria) não desfaz o PATCH — `AuditLogger` já engole falha de escrita; log `warning` registra.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| `producao` sem `confirmado` | recusa sem PATCH | 422 | `ambiente_confirmacao_ausente` | `AlternarAmbienteEmitenteNotaFlowsActionTest::test_producao_exige_confirmacao` |
| certificado não testado | recusa sem PATCH | 409 | `producao_checklist_incompleto` | `...::test_producao_recusada_sem_certificado_testado` |
| sem CSC | idem | 409 | `producao_checklist_incompleto` | `...::test_producao_recusada_sem_csc` |
| certificado vencido | idem | 409 | `producao_checklist_incompleto` | `...::test_producao_recusada_com_certificado_vencido` |
| situação indisponível | recusa | 5xx/503 | `provedor_indisponivel` | `...::test_producao_recusada_quando_situacao_indisponivel` |
| já no ambiente pedido | no-op | — | — | `...::test_ja_no_ambiente_nao_chama_patch` |
| volta para `homologacao` com checklist incompleto | **permitida** | — | — | `...::test_volta_para_homologacao_nao_depende_do_checklist` |
| resposta com outro ambiente | recusa | 200 | `resposta_invalida` | `...::test_resposta_com_ambiente_divergente` |
| 403/422/5xx do PATCH | códigos de T10.2 | idem | idem | `...::test_erros_do_patch_mapeados` |
| lock ocupado | recusa | 409 | `fiscal_em_andamento` | `...::test_lock_ocupado` |

**Segurança e privilégio:** autorização no controller (T10.6). A Action **não** aceita string de ambiente — só o enum. A confirmação é parâmetro obrigatório, não default.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `...::test_ida_e_volta_completa` | testado + CSC + emitente ⇒ PATCH `producao`; depois PATCH `homologacao`; duas auditorias com before/after | Action + Fake (GET emitentes/certificados + PATCH) | venue completo | falha se o body do PATCH divergir ou a auditoria faltar |
| `...::test_producao_recusada_*` (3 testes acima) | gate local fail-closed sem enviar PATCH (`requisicoes()` sem PATCH) | idem | idem | falha se o gate D3 for removido |
| `...::test_avisos_gatilhos_e_notas_nao_enviadas` | contadores corretos (ruído: notas `autorizada` não contam; notas de **outro venue** não contam) | idem + `FiscalNote` factory | dois venues | falha se a contagem ignorar o escopo do venue |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=AlternarAmbienteEmitenteNotaFlowsActionTest` → 0 falhas, ≥ 12 testes.

**Não fazer:**
- Não confiar no ambiente "cacheado": sempre ler ao vivo antes de decidir.
- Não bloquear a volta para homologação por checklist — é a saída de segurança.
- Não gravar ambiente em `VenueFiscalSettings` (D1/D2: fonte da verdade é o provedor).
- Não enviar PATCH quando já está no ambiente pedido (evita auditoria falsa e chamadas inúteis).

**Armadilhas:** P1, P2 (gate × lock cooperam), P12, P14 (enum), P11 (gate D3 imposto por teste, não só doc).

### T10.5 — Checklist de produção em `ConsultarSituacaoFiscalNotaFlowsAction`

**Objetivo:** a situação passa a ler `testado_em`, tratar `producao` como ambiente válido e expor `producao.{pronto,pendencias}`.

**Depende de:** D1, D2.

**Contrato:**
- `certificado` ganha `testado_em: ?string` (do certificado ativo escolhido pela mesma regra atual; string não vazia ou `null`).
- `emitente.ambiente` válido = `homologacao|producao`; qualquer outro valor não nulo (ou nulo com emitente configurado) ⇒ `ambiente_inesperado`.
- `pendencias` (e `pronto`) no ambiente `producao` incluem `certificado_nao_testado` quando `testado_em` ausente.
- `producao`: `{pronto: bool, pendencias: list<string>}` calculado como em D2; `pronto === (pendencias === [])`; quando `indisponivel` ou `vinculo`, `producao.pronto=false` com a mesma pendência.
- Estado vazio (`resultadoVazio`) inclui `certificado.testado_em=null` e `producao={pronto:false, pendencias:[]}`.

**Comportamento por modo:** N/A: somente leitura, sem estado.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| leitura do provedor falha | `indisponivel=true`, `pronto=false`, `producao.pronto=false` | 200 | `indisponivel` (pendência) | `ConsultarSituacaoFiscalNotaFlowsActionTest::test_indisponivel_nunca_pronto_producao` |
| `testado_em` ausente em produção | `pronto=false`, pendência `certificado_nao_testado` | 200 | idem | `...::test_producao_sem_testado_em_nao_e_pronto` |
| ambiente `producao` + testado + CSC + série | `pronto=true`, `producao.pronto=true` | 200 | — | `...::test_producao_completa_e_pronta` |
| homologação completa, não testada | `pronto=true`, `producao.pronto=false` com `certificado_nao_testado` e `ambiente_homologacao` | 200 | — | `...::test_homologacao_pronta_mas_producao_pendente` |
| ambiente `staging` | `ambiente_inesperado` | 200 | idem | `...::test_ambiente_desconhecido_inesperado` |
| certificado ativo de outro CNPJ com `testado_em` | `testado_em` vem do certificado escolhido pela regra de CNPJ (não do primeiro qualquer) | 200 | — | `...::test_testado_em_do_certificado_do_cnpj_do_venue` |

**Segurança e privilégio:** sem alterações; continua somente leitura e sem segredo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| os 6 acima | matriz D2 | Action + Fake com dois certificados (ruído) | venue com CNPJ | falha se `testado_em` for ignorado ou vier do certificado errado |
| `...::test_fase3_ambiente_producao_deixou_de_ser_inesperado` (ajusta o antigo `test_ambiente_producao_bloqueia`) | regressão atualizada conscientemente | idem | idem | falha se produção continuasse "inesperada" |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=ConsultarSituacaoFiscalNotaFlowsActionTest` → 0 falhas.
- `vendor/bin/sail artisan test --compact --filter='NotaFlowsSmokeFiscalCommandTest|NotaFlowsSmokeEmissaoCommandTest'` → 0 falhas (consumidores de `pronto` intactos).

**Não fazer:**
- Não remover o teste antigo de produção — **reescrevê-lo** conforme D2 e registrar no progress file.
- Não calcular `producao.pronto` a partir de `pronto` (os significados diferem no ambiente atual).

**Armadilhas:** P6 (ruído com certificado de outro CNPJ), P24.

### T10.6 — Controller, FormRequest e rotas

**Objetivo:** expor as duas ações ao venue com papel `owner`/`general_manager`, validação e mensagens.

**Depende de:** T10.3, T10.4.

**Contrato:**
- `VenueFiscalController::testarCertificado(Request $request, TestarCertificadoNotaFlowsAction $action): RedirectResponse` e `::ambiente(AlternarAmbienteFiscalRequest $request, AlternarAmbienteEmitenteNotaFlowsAction $action): RedirectResponse`; reutilizam `falhar()`; sucesso: `back()->with('success', 'Fiscal certificate tested.')` e `'Fiscal environment updated.'`; `ambiente_aviso` em flash (`gatilhos_automaticos`, `notas_nao_enviadas`) quando `producao`.
- `App\Http\Requests\Settings\AlternarAmbienteFiscalRequest`: `ambiente` `required|in:homologacao,producao`; `confirmar` `required_if:ambiente,producao|accepted_if:ambiente,producao`; `authorize()` espelha o middleware (retorna `true`; o papel é garantido por `role:owner,general_manager` — teste prova).
- Rotas conforme seção 4, no grupo `settings.fiscal`, com `throttle:5,1`.
- `edit()` passa a enviar `situacao` estendida (T10.5); nenhum prop novo de ambiente (vem de `situacao.emitente.ambiente`).

**Comportamento por modo:**
- HTTP: Inertia redirect; erros em `errors.fiscal`, `errors.ambiente`, `errors.confirmar`.

**Erros e fail-closed:**
| Entrada | Resultado | HTTP | `codigo` | Teste |
|---|---|---|---|---|
| papel `waiter`/`manager` (não GM) | bloqueado pelo middleware | 403 | — | `VenueFiscalAtivacaoControllerTest::test_papeis_sem_permissao_recebem_403` (ambas as rotas, data provider de papéis) |
| módulo `fiscal_note` desativado | bloqueado pelo middleware | 403/redirect padrão | — | `...::test_modulo_desativado_bloqueia` |
| `ambiente=foo` | validação | 302 + `errors.ambiente` | `ambiente_invalido` (mensagem) | `...::test_ambiente_invalido` |
| `producao` sem `confirmar` | validação | 302 + `errors.confirmar` | — | `...::test_producao_sem_confirmar` |
| 503 do `testar` | mensagem `sefaz_indisponivel` | 302 + `errors.fiscal` | `sefaz_indisponivel` | `...::test_testar_503_mostra_mensagem_com_retry` |
| 11ª tentativa em 1 min | throttle | 429 | — | `...::test_throttle_testar` |

**Segurança e privilégio:** allow-list nominal de papéis (`owner`, `general_manager`) vem do middleware do grupo; **exclusões explícitas:** todos os demais papéis, inclusive `manager`. Sem mass assignment (nada grava em model). Nenhuma resposta contém referência de emitente/certificado além do que a página já mostra.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `VenueFiscalAtivacaoControllerTest::test_owner_testa_certificado` / `test_general_manager_alterna_ambiente` | fluxo HTTP feliz para os dois papéis | `actingAs` + `post/put` | Fake + venue completo | falha se a rota não existir |
| `...::test_papeis_sem_permissao_recebem_403` | nenhum efeito (`requisicoes()` vazio) para papéis sem permissão | HTTP | usuários com cada papel (ruído: um owner de **outro** venue) | falha se `role:` for removido do grupo |
| `...::test_edit_expoe_situacao_com_testado_em_e_producao` | props Inertia incluem `situacao.certificado.testado_em` e `situacao.producao` | `assertInertia` | idem | falha se o controller não repassar |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=VenueFiscalAtivacaoControllerTest` → 0 falhas, ≥ 9 testes.
- `vendor/bin/sail artisan route:list --name=settings.fiscal` → lista `settings.fiscal.certificado.testar` e `settings.fiscal.ambiente`.

**Não fazer:**
- Não criar rota fora do grupo `role:owner,general_manager`.
- Não aceitar `ambiente` sem `confirmar` quando `producao` só no front — validação no servidor.

**Armadilhas:** P6 (usuário owner mascara o teste de papel — usar papéis restritos), P12, P14.

### T10.7 — UI na `Fiscal.vue`

**Objetivo:** botão "Testar certificado", toggle de ambiente com confirmação, checklist de produção e pendências da plataforma.

**Depende de:** T10.6, D4, D10.

**Contrato:** (Vue, sem dependência nova)
- Seção "Production activation" em `resources/js/Pages/Settings/Fiscal.vue`: (a) estado do certificado (`testado_em` formatado ou "Not tested"), botão **Test certificate** (desabilitado sem certificado ativo ou durante `processing`; usa `useForm({})` + `post(route('settings.fiscal.certificado.testar'))`); (b) ambiente atual (badge); (c) checklist de produção (`situacao.producao.pendencias` mapeadas para rótulos traduzidos; `pendencia` crua nunca exibida); (d) controle de ambiente: para `producao`, diálogo/checkbox de confirmação com o aviso "each note uses the environment at the time of issuance; automatic triggers will emit real notes" e botão desabilitado enquanto `producao.pronto` for falso; para `homologacao`, volta sempre habilitada; (e) bloco informativo dos pré-requisitos da plataforma (D10); (f) erros em `errors.fiscal` (inclui mensagens `sefaz_*` com texto de "Try again" — o botão permanece habilitado após erro); (g) `ambiente_aviso` exibido após ir para produção.
- Textos via `useTranslate()` (`__()`), chaves em inglês; traduções adicionadas em todos os `resources/translations/{locale}/Fiscal.json`.
- Sem dado sensível no DOM; sem `v-html`.

**Comportamento por modo:** N/A: sem estado compartilhado fora do componente.

**Erros e fail-closed:**
| Situação | UI | Teste |
|---|---|---|
| `situacao.indisponivel` | botões de ativação desabilitados + aviso | `FiscalAtivacaoPageTest::test_indisponivel_desabilita_acoes` (asserção do HTML/props) + verificação visual no aceite manual |
| certificado sem `certificado_valido_ate` (não enviado) | "Test certificate" desabilitado | idem |
| produção pendente | botão "Switch to production" desabilitado, lista de pendências visível | idem |

**Segurança e privilégio:** a UI **não** é a proteção — T10.6 impõe papel/confirmação/checklist no servidor.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `FiscalTraducoesTest::test_chaves_da_ativacao_existem_em_todos_locales` | toda chave `__()` nova existe nos JSON | leitura de `Fiscal.vue` e JSON | filesystem | falha se uma chave faltar |
| `SettingsFiscalPageTest::test_pagina_renderiza_props_de_ativacao` | a página Inertia recebe os props e compila | `assertInertia` | Feature | falha se o componente deixar de existir |
| build | `vendor/bin/sail npm run build` conclui sem erro | build real | Vite | falha em erro de sintaxe/import |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='FiscalTraducoesTest|SettingsFiscalPageTest'` → 0 falhas.
- `vendor/bin/sail npm run build` → exit 0.
- `vendor/bin/sail npm run lint` (se existir script; senão `npx eslint resources/js/Pages/Settings/Fiscal.vue`) → 0 erros.

**Não fazer:**
- Não exibir `situacao.pendencias[]` cru (hoje a página já faz; para as pendências novas use rótulo traduzido).
- Não marcar os pré-requisitos da plataforma como "OK".
- Não fechar o diálogo de produção sem estado de erro visível quando o servidor recusar.

**Armadilhas:** P11 (a UI não impõe regra), P24.

### T10.8 — Motivos dos gates de produção nas notas

**Objetivo:** nota em `erro` por gate mostra tipo de pendência e mensagem amigável, mantendo o texto original do provedor.

**Depende de:** D7, D8.

**Contrato:**
- `App\Support\NotaFlows\MotivoGateProducao::classificar(?string $motivoProvedor): ?array{codigo: string, tipo: string, mensagem: string}` — busca case-insensitive dos tokens (D7); precedência quando houver mais de um: `producao_desabilitada` > `certificado_nao_testado` > `csrt_nao_configurado` > `municipio_nfse_nao_habilitado` > `FalhaAntesDoEnvio`; `tipo`: `plataforma` (`producao_desabilitada`, `csrt_nao_configurado`, `municipio_nfse_nao_habilitado`), `venue` (`certificado_nao_testado`), `pre_envio` (`FalhaAntesDoEnvio`); mensagens em inglês: "Production issuance is not enabled on the fiscal platform yet.", "Test the certificate in Settings > Fiscal before issuing in production.", "The platform has no production CSRT configured for this state.", "The municipality is not enabled in production on the fiscal platform.", "The fiscal platform failed before sending to SEFAZ. Nothing was sent; try again."; `null` para `null`/vazio/sem token.
- `FiscalNoteResource` ganha `gate_producao` (somente quando `estado === Erro` e `ambiente === 'producao'`; senão `null`).
- `FiscalNote/Index.vue`: exibe a mensagem traduzida do gate e, para `tipo=venue`, link para `settings.fiscal.edit`; o `Provider reason:` original continua exibido.
- Traduções em `FiscalNotes.json` (todos os locales).

**Comportamento por modo:** N/A: função pura + serialização.

**Erros e fail-closed:**
| Entrada | Resultado | Teste |
|---|---|---|
| `motivo_provedor` null/vazio | `gate_producao=null` | `MotivoGateProducaoTest::test_vazio_retorna_null` |
| texto sem token | `null` (sem classificação inventada) | `...::test_texto_livre_sem_token` |
| mais de um token | precedência definida | `...::test_precedencia` |
| nota `erro` em **homologação** com token | `null` (gate só vale em produção) | `FiscalNoteResourceTest::test_gate_so_em_producao` |
| nota `rejeitada` com token | `null` | `...::test_gate_so_em_estado_erro` |

**Segurança e privilégio:** só leitura; o texto original continua sujeito ao truncamento de 500 caracteres já existente; sem segredo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `MotivoGateProducaoTest` (5 gates + precedência + vazio + sem token) | classificação | chamada estática | unitário | falha se um token sair da lista |
| `FiscalNoteResourceTest::test_gate_producao_exposto_para_erro_em_producao` | resource serializa o gate pelo caminho da listagem (`NotasController@index`) | HTTP `GET fiscal-note` | venue com notas (ruído: nota `erro` em homologação com o mesmo texto) | falha se o resource classificar fora de `erro`+`producao` |
| `SincronizarFiscalNoteActionTest::test_motivo_de_gate_e_gravado_do_get` (ou equivalente existente) | o `motivo` do GET chega a `motivo_provedor` para estado `erro` | Action + Fake | idem | falha se o motivo for descartado |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter='MotivoGateProducaoTest|FiscalNoteResourceTest|FiscalNotesTraducoesTest'` → 0 falhas.

**Não fazer:**
- Não esconder o motivo original do provedor.
- Não classificar com regex frouxa (`/produc/`): apenas os tokens exatos.
- Não adicionar ação de "forçar emissão" — fail-closed, sem bypass (RD14/RD21).

**Armadilhas:** P11 (formato de `motivo` não contratual → registrado como risco/dívida, confirmado no smoke), P6 (ruído em homologação).

### T10.9 — Smoke `notaflows:smoke-ativacao` e runbook

**Objetivo:** prova real em homologação (testar + PATCH ida/volta) e documentação operacional por venue.

**Depende de:** T10.3, T10.4, D11.

**Contrato:**
- `App\Console\Commands\NotaFlowsSmokeAtivacaoCommand`, assinatura `notaflows:smoke-ativacao {venue : UUID do venue} {--testar : Executa o teste do certificado} {--ida-volta : Alterna para produção e volta para homologação} {--confirmo-chave-global-desligada : Confirma que FISCAL_PRODUCAO_HABILITADA está desligada na NotaFlows}`.
- Recusa (exit 1, `codigo` impresso, nada chamado): ambiente Laravel `production` (`ambiente_proibido`), UUID inválido (`venue_invalido`), venue/vínculo ausentes ou inoperantes, `--ida-volta` sem a confirmação (`confirmacao_ausente`), gatilhos automáticos ativos (`gatilho_automatico_ativo`), notas `aguardando|enviando|falhou` (`notas_pendentes_de_envio`), ou nenhuma das opções `--testar`/`--ida-volta`.
- Executa pelas mesmas Actions; `--ida-volta` roda `Alternar(producao, confirmado=true)` → confere por GET → `Alternar(homologacao)` no `finally` mesmo após falha; se a volta falhar, exit 2 com `codigo=restauracao_falhou` e instrução explícita de reverter à mão.
- Saída: apenas códigos/estado (`testado_em`, ambiente antes/depois), nunca corpo, referências sensíveis ou segredo.
- Runbook `docs/plans/notaflows/runbook-ativacao-producao.md` (criar): pré-requisitos da **plataforma** (chave global, CSRT por UF exigente PR/SC/PE/AL/MT/PB/TO, `infRespTec` NT 2018.005, município NFS-e), pré-requisitos do **venue** (emitente, série, CSC, certificado ativo e testado, catálogo fiscal), passo a passo na UI, o que fazer por motivo de gate (D8), como voltar a homologação, avisos (ida/volta sem carência; gatilhos automáticos), procedimento de smoke com a Cardinal e quem aciona o gate humano.

**Comportamento por modo:**
- CLI: define o contexto de venue via `ExecutarNoContextoDoVenue` e restaura o anterior no fim; `finally` restaura `homologacao`.
- Erro no meio: coberto acima.

**Erros e fail-closed:**
| Entrada | Resultado | Exit | `codigo` | Teste |
|---|---|---|---|---|
| ambiente Laravel `production` | recusa | 1 | `ambiente_proibido` | `NotaFlowsSmokeAtivacaoCommandTest::test_recusa_producao` |
| `--ida-volta` sem confirmação | recusa | 1 | `confirmacao_ausente` | `...::test_ida_volta_exige_confirmacao` |
| gatilho automático ativo | recusa | 1 | `gatilho_automatico_ativo` | `...::test_recusa_com_gatilho_automatico` |
| volta falha | exit 2 | 2 | `restauracao_falhou` | `...::test_falha_na_volta_sinaliza` |
| fluxo feliz | testar + ida/volta | 0 | — | `...::test_fluxo_completo_com_fake` |

**Segurança e privilégio:** comando só local/homologação; não imprime segredo.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| os 5 acima | guardas e restauração | `$this->artisan(...)` | Fake | falha se uma guarda for removida |
| `...::test_restaura_homologacao_apos_excecao_na_ida` | `finally` volta a `homologacao` quando algo lança após o PATCH de ida | `artisan` + Fake que falha no passo intermediário | idem | falha se o `finally` for removido |

**Aceite:**
- `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeAtivacaoCommandTest` → 0 falhas, ≥ 6 testes.
- **Gate humano (Sol):** `vendor/bin/sail artisan notaflows:smoke-ativacao <venue-cardinal> --testar` → exit 0 com `testado_em` presente; depois `--ida-volta --confirmo-chave-global-desligada` (somente com confirmação escrita da NotaFlows de que a chave global está desligada e gatilhos manuais) → exit 0 e ambiente final `homologacao`. Registrar resultado e o **formato real do `motivo`** de um gate (se observado) no progress file.
- `test -f docs/plans/notaflows/runbook-ativacao-producao.md` → exit 0 e `grep -c "FISCAL_PRODUCAO_HABILITADA" docs/plans/notaflows/runbook-ativacao-producao.md` → ≥ 1.

**Não fazer:**
- Não executar a ida para produção do smoke com a chave global potencialmente ligada.
- Não deixar o comando "virar" o venue para produção de forma persistente (a virada efetiva é humana, pela UI, depois do runbook).
- Não imprimir `testado_em`/referências em log de produção — só em saída do comando.

**Armadilhas:** P11, P21 (reprodutibilidade do smoke), P26 (dívidas com dono).

### T10.10 — Fechamento: documentação, QA e contrato

**Objetivo:** documentação e QA verdes; contrato/índice coerentes.

**Depende de:** T10.1–T10.9.

**Contrato:**
- Atualizar `docs/plans/notaflows/fase-3-configuracao-fiscal-api.md` §10 (D-1/D-2) com nota "absorvido parcialmente pela fase-10" — **somente ao implementar**, no progress file; este plano não altera a spec da fase-3.
- Progress file `fase-10-ativacao-producao-progress.md` registra: decisões D1–D11 cumpridas, desvios, resultado do smoke, formato real do `motivo`.
- `NotaFlowsSegredoPermitidoTest` revisado para incluir os novos arquivos (nenhum deles lida com PFX/senha/CSC; teste deve continuar verde).

**Comportamento por modo:** N/A: sem estado compartilhado.

**Erros e fail-closed:** N/A: tarefa de fechamento (sem entrada externa).

**Segurança e privilégio:** N/A: sem alteração de privilégios; o teste de segredo continua provando que PFX/senha/CSC não vazam.

**Testes obrigatórios:**
| Teste | O que prova | Caminho real | Ambiente | Controle negativo |
|---|---|---|---|---|
| `NotaFlowsSegredoPermitidoTest` (existente) | arquivos novos não manipulam segredo proibido | varredura de `app/` | filesystem | falha se um arquivo novo referenciar PFX/senha/CSC fora da allow-list |
| suíte NotaFlows completa | zero regressão das fases 1–9 | `artisan test` | PHPUnit | falha em qualquer regressão |

**Aceite:**
- `vendor/bin/sail artisan test --compact tests/Feature/NotaFlows` → 0 falhas.
- `vendor/bin/sail artisan test --compact` → 0 falhas (suíte completa).
- `vendor/bin/sail bin pint --dirty --format agent` → sem correções pendentes.
- `vendor/bin/sail npm run build` → exit 0.
- `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-10-ativacao-producao.md --nivel grande` → sem erros.

**Não fazer:**
- Não marcar checkboxes nem alterar o status do plano (só a revisão).
- Não editar migrations existentes (esta fase não cria migration).

**Armadilhas:** P25, P26.

## 7. Ordem de execução e dependências

```
T10.1 ──▶ T10.2 ──▶ T10.3 ─┐
   │                       ├─▶ T10.6 ──▶ T10.7 ─┐
   └────▶ T10.5 ──▶ T10.4 ─┘                    ├─▶ T10.10
T10.8 (independente; só D7/D8) ──────────────────┤
T10.3 + T10.4 ──▶ T10.9 (smoke/runbook) ─────────┘
```

Paralelizável: T10.8 com T10.1–T10.5; T10.9 (runbook) com T10.6–T10.7. O smoke real (gate humano) acontece após T10.9 e antes do fechamento.

## 8. Critérios de saída

- [x] `testarCertificado` e `atualizarAmbienteEmitente` chamam as rotas pinadas, sem `Idempotency-Key` e com PATCH restrito a `ambiente` — verificação: `vendor/bin/sail artisan test --compact --filter='NotaFlowsConfiguracaoFiscalApiTest|NotaFlowsContratoPinadoTest'` → 0 falhas.
- [x] 409/422/502/503 do `testar` mapeados para códigos estáveis com mensagens traduzidas em todos os locales — verificação: `vendor/bin/sail artisan test --compact --filter='NotaFlowsConfiguracaoFiscalExceptionTest|NotaFlowsMensagensFiscaisTest|FiscalTraducoesTest'` → 0 falhas.
- [x] `TestarCertificadoNotaFlowsActionTest` verde (200 com `disponivel:false` não é sucesso; sem retry automático; lock liberado; auditoria) — verificação: `vendor/bin/sail artisan test --compact --filter=TestarCertificadoNotaFlowsActionTest` → ≥ 9 testes, 0 falhas.
- [x] `AlternarAmbienteEmitenteNotaFlowsActionTest` verde (gate local, confirmação, volta livre, no-op, avisos) — verificação: `vendor/bin/sail artisan test --compact --filter=AlternarAmbienteEmitenteNotaFlowsActionTest` → ≥ 12 testes, 0 falhas.
- [x] Checklist de produção lê `testado_em` e `producao` é ambiente válido — verificação: `vendor/bin/sail artisan test --compact --filter=ConsultarSituacaoFiscalNotaFlowsActionTest` → 0 falhas; consumidores `pronto` intactos: `--filter='NotaFlowsSmokeFiscalCommandTest|NotaFlowsSmokeEmissaoCommandTest'` → 0 falhas.
- [x] Rotas só para `owner`/`general_manager`, com throttle e validação — verificação: `vendor/bin/sail artisan test --compact --filter=VenueFiscalAtivacaoControllerTest` → ≥ 9 testes, 0 falhas; `vendor/bin/sail artisan route:list --name=settings.fiscal` → lista as 2 rotas novas.
- [x] UI da `Fiscal.vue` compila, traduzida, com avisos e pendências da plataforma — verificação: `vendor/bin/sail artisan test --compact --filter='FiscalTraducoesTest|SettingsFiscalPageTest'` → 0 falhas e `vendor/bin/sail npm run build` → exit 0.
- [x] Motivos de gate classificados só para `erro` em `producao`, com texto original preservado — verificação: `vendor/bin/sail artisan test --compact --filter='MotivoGateProducaoTest|FiscalNoteResourceTest|FiscalNotesTraducoesTest'` → 0 falhas.
- [x] Smoke `notaflows:smoke-ativacao` e guardas testados; runbook criado — verificação: `vendor/bin/sail artisan test --compact --filter=NotaFlowsSmokeAtivacaoCommandTest` → ≥ 6 testes, 0 falhas; `test -f docs/plans/notaflows/runbook-ativacao-producao.md` → exit 0.
- [x] **Controle negativo:** remover o gate D3 (checklist local) ou a confirmação faz a suíte falhar — verificação: `AlternarAmbienteEmitenteNotaFlowsActionTest::test_producao_recusada_sem_certificado_testado` e `::test_producao_exige_confirmacao` falham com o gate removido (experimento registrado no progress file).
- [x] **Controle negativo de papel:** remover `role:owner,general_manager` do grupo faz `VenueFiscalAtivacaoControllerTest::test_papeis_sem_permissao_recebem_403` falhar (experimento registrado).
- [x] Smoke real em homologação (gate humano da Sol): `testar` com certificado ativo → `testado_em` presente; PATCH ida/volta termina em `homologacao` — **executado 2026-12-30** (venue Cardinal `01a29da1-30c8-7232-9e41-cd425a93927f`, driver real): `--testar` → exit 0, `testado_em: 2026-12-30T13:58:27+00:00`; `--ida-volta --confirmo-chave-global-desligada` → exit 0, `ambiente_anterior: homologacao` → `ambiente: producao` → `ambiente_final: homologacao` (sem nota emitida; confirmação NotaFlows de chave global desligada; gatilhos do venue em manual).
- [x] Suíte completa, formatação e build — verificação: `vendor/bin/sail artisan test --compact` → 0 falhas; `vendor/bin/sail bin pint --dirty --format agent` → sem pendências; `vendor/bin/sail npm run build` → exit 0.
- [x] Spec válida — verificação: `python3 ~/.opencode/skills/mercurio-detalha-plano/scripts/verificar_spec.py docs/plans/notaflows/fase-10-ativacao-producao.md --nivel grande` → sem erros.

**Definição de pronto:** todos os critérios acima marcados pela revisão com evidência; a virada efetiva de qualquer venue para produção é decisão humana fora desta fase.

## 9. Riscos e pontos de atenção

| Risco | Tratamento | Teste que o cobre |
|---|---|---|
| Formato do `motivo` dos gates não é contratual (pode ser texto livre sem o token) | classificação defensiva + texto original sempre exibido + confirmação no smoke + dívida registrada | `MotivoGateProducaoTest::test_texto_livre_sem_token` |
| `200` com `disponivel:false` tomado como sucesso | `aprovado` exige `disponivel===true` e `testado_em`; checklist lê o GET | `TestarCertificadoNotaFlowsActionTest::test_disponivel_false_nao_e_sucesso` |
| `testado_em` pode ser zerado pelo provedor ao substituir o certificado | leitura ao vivo (D1); sem espelho local | `ConsultarSituacaoFiscalNotaFlowsActionTest::test_producao_sem_testado_em_nao_e_pronto` |
| Notas reais emitidas por engano após virar produção (gatilho automático) | confirmação obrigatória + aviso de gatilhos automáticos + gate local + gates da plataforma | `AlternarAmbienteEmitenteNotaFlowsActionTest::test_producao_exige_confirmacao`, `::test_avisos_gatilhos_e_notas_nao_enviadas` |
| Ida e volta sem carência: nota no ambiente errado | aviso na UX + auditoria com before/after | `::test_ida_e_volta_completa` |
| Papel indevido troca o ambiente | middleware `role` + testes com papéis restritos | `VenueFiscalAtivacaoControllerTest::test_papeis_sem_permissao_recebem_403` |
| SEFAZ de homologação indisponível/ilegível | `sefaz_*` com retry manual, sem retry automático | `::test_nao_repete_automaticamente_em_503` |
| Smoke de ida/volta com a chave global ligada gera nota real | guardas D11 + confirmação escrita + gatilhos manuais | `NotaFlowsSmokeAtivacaoCommandTest::test_ida_volta_exige_confirmacao` |
| Mudança de semântica do checklist quebra consumidores | `pronto` inalterado em homologação; consumidores testados | filtros de T10.5 |
| 409 `certificado_nao_ativo` hoje chega cru à UI | mapeado em T10.2 | `...::test_mapeia_certificado_nao_ativo_409` |

## 10. Dívidas e pendências

| ID | Item | Dono/fase |
|---|---|---|
| D-1 | Edição dos **dados cadastrais** do emitente via `PATCH` (campos editáveis não pinados; só `ambiente` entra aqui) | fase futura — produto Neurabar; confirmar com a NotaFlows (herda fase-3 D-1) |
| D-2 | Substituir/revogar certificado e renovação (só `testar` entra aqui) | fase futura (herda fase-3 D-2); `certificado.vencendo` segue na fase-6 |
| D-3 | Confirmar com a NotaFlows o **formato do `motivo`** dos gates (código estável × texto) e pedir inclusão de 409/502/503 no YAML de `testar` | Sol/produto, no smoke T10.9 |
| D-4 | Ambiente do emitente não é cacheado nem exposto por webhook; mudança feita fora do Neurabar só é vista na próxima leitura | aceitável (leitura ao vivo); sem ação |
| D-5 | Pré-requisitos da plataforma não são verificáveis por API — apenas informados | externo: NotaFlows; mitigação: runbook |
| D-6 | A regra "classificar só tokens exatos" e "gate só em `erro`+`producao`" é imposta por teste (não só doc); se o provedor mudar o formato, a classificação silencia (degrada para o comportamento atual) | monitorar no smoke; fase futura se necessário |

## 11. Rastreabilidade e evidência

| Requisito | Tarefa | Artefato | Teste | Evidência |
|---|---|---|---|---|
| Chamar `testar` (credencial delegada, corpo `[]`, sem chave) | T10.1 | `NotaFlowsConfiguracaoFiscalApi::testarCertificado` | `NotaFlowsConfiguracaoFiscalApiTest::test_testar_certificado_envia_post_sem_chave` | `test_testar_certificado_envia_post_sem_chave` — `NotaFlowsConfiguracaoFiscalApiTest|NotaFlowsContratoPinadoTest` 32 passed |
| Chamar `PATCH ambiente` (somente `ambiente`) | T10.1 | `NotaFlowsConfiguracaoFiscalApi::atualizarAmbienteEmitente`, `AmbienteFiscal` | `...::test_patch_emitente_envia_somente_ambiente` | `test_patch_emitente_envia_somente_ambiente` — 32 passed |
| Rotas pinadas e sem chave de idempotência | T10.1 | `contracts/v1.yaml`, `NotaFlowsRotas` | `NotaFlowsContratoPinadoTest::test_rotas_testar_e_patch_emitente_pinadas` | `test_rotas_testar_e_patch_emitente_pinadas` — 32 passed |
| Validar principal/UUID antes de I/O | T10.1 | `NotaFlowsConfiguracaoFiscalApi` | `...::test_testar_certificado_exige_principal_delegado`, `::test_testar_certificado_valida_uuid` | `test_testar_certificado_exige_principal_delegado`, `_valida_uuid` — 32 passed |
| Mapear 409/422/502/503 | T10.2 | `NotaFlowsConfiguracaoFiscalException::deErroDoProvedor` | `NotaFlowsConfiguracaoFiscalExceptionTest::test_mapeia_*` | `NotaFlowsConfiguracaoFiscalExceptionTest::test_mapeia_*` — 12 passed |
| Mensagens estáveis e traduzidas | T10.2 | `NotaFlowsMensagensFiscais`, `Fiscal.json` (todos os locales) | `FiscalTraducoesTest::test_codigos_novos_tem_traducao_em_todos_locales` | `FiscalTraducoesTest::test_codigos_novos_tem_traducao_em_todos_locales` — 12 passed |
| Testar certificado (sem estado local, auditado) | T10.3 | `TestarCertificadoNotaFlowsAction` | `TestarCertificadoNotaFlowsActionTest::test_sucesso_retorna_testado_em_e_audita` | `test_sucesso_retorna_testado_em_e_audita` — 15 passed |
| `disponivel:false` não é sucesso | T10.3 | idem | `...::test_disponivel_false_nao_e_sucesso` | `test_disponivel_false_nao_e_sucesso` — 15 passed |
| Sem retry automático; lock liberado | T10.3 | idem | `...::test_nao_repete_automaticamente_em_503`, `::test_lock_liberado_apos_erro` | `test_nao_repete_automaticamente_em_503`, `test_lock_liberado_apos_erro` — 15 passed |
| Alternar ambiente ida e volta com auditoria | T10.4 | `AlternarAmbienteEmitenteNotaFlowsAction` | `AlternarAmbienteEmitenteNotaFlowsActionTest::test_ida_e_volta_completa` | `test_ida_e_volta_completa` — 15 passed |
| Gate local de produção (testado+CSC+vencimento) | T10.4 | idem | `::test_producao_recusada_sem_certificado_testado`, `::test_producao_recusada_sem_csc`, `::test_producao_recusada_com_certificado_vencido` | `test_producao_recusada_sem_certificado_testado`, `_sem_csc`, `_com_certificado_vencido` — 15 passed; experimento de remoção falha como esperado |
| Confirmação explícita para produção | T10.4/T10.6 | Action + `AlternarAmbienteFiscalRequest` | `::test_producao_exige_confirmacao`, `VenueFiscalAtivacaoControllerTest::test_producao_sem_confirmar` | `test_producao_exige_confirmacao` — 15 passed; `VenueFiscalAtivacaoControllerTest::test_producao_sem_confirmar` — 13 passed |
| Volta para homologação sempre permitida; no-op sem PATCH | T10.4 | idem | `::test_volta_para_homologacao_nao_depende_do_checklist`, `::test_ja_no_ambiente_nao_chama_patch` | `test_volta_para_homologacao_nao_depende_do_checklist`, `test_ja_no_ambiente_nao_chama_patch` — 15 passed |
| Avisos de gatilhos automáticos e notas não enviadas | T10.4 | idem | `::test_avisos_gatilhos_e_notas_nao_enviadas` | `test_avisos_gatilhos_e_notas_nao_enviadas` — 15 passed |
| Checklist lê `testado_em` e produção é ambiente válido | T10.5 | `ConsultarSituacaoFiscalNotaFlowsAction` | `ConsultarSituacaoFiscalNotaFlowsActionTest::test_producao_completa_e_pronta`, `::test_producao_sem_testado_em_nao_e_pronto`, `::test_homologacao_pronta_mas_producao_pendente` | `ConsultarSituacaoFiscalNotaFlowsActionTest` 15 passed; `NotaFlowsSmokeFiscalCommandTest|NotaFlowsSmokeEmissaoCommandTest` 11 passed |
| Papéis `owner`/`general_manager` apenas | T10.6 | rotas `settings.fiscal.certificado.testar`/`.ambiente` | `VenueFiscalAtivacaoControllerTest::test_papeis_sem_permissao_recebem_403` | `test_papeis_sem_permissao_recebem_403` — 13 passed; experimento de remoção de `role:` falha (302≠403) |
| Throttle e validação das rotas | T10.6 | `routes/web/operational.php`, `AlternarAmbienteFiscalRequest` | `...::test_throttle_testar`, `::test_ambiente_invalido` | `test_throttle_testar`, `test_ambiente_invalido` — 13 passed |
| UI: botão testar, toggle, checklist, pendências da plataforma | T10.7 | `Settings/Fiscal.vue`, `Fiscal.json` | `FiscalTraducoesTest::test_chaves_da_ativacao_existem_em_todos_locales`, `SettingsFiscalPageTest`, build | `FiscalTraducoesTest::test_chaves_da_ativacao_existem_em_todos_locales`, `SettingsFiscalPageTest` — 4 passed; build exit 0 |
| Motivos de gate classificados e exibidos | T10.8 | `MotivoGateProducao`, `FiscalNoteResource`, `FiscalNote/Index.vue`, `FiscalNotes.json` | `MotivoGateProducaoTest`, `FiscalNoteResourceTest::test_gate_producao_exposto_para_erro_em_producao` | `MotivoGateProducaoTest`, `FiscalNoteResourceTest::test_gate_producao_exposto_para_erro_em_producao` — 17 passed |
| Gate só em `erro` + `producao` | T10.8 | idem | `FiscalNoteResourceTest::test_gate_so_em_producao`, `::test_gate_so_em_estado_erro` | `test_gate_so_em_producao`, `test_gate_so_em_estado_erro` — 17 passed; experimento de remoção falha como esperado |
| Smoke guardado, ida/volta com restauração | T10.9 | `NotaFlowsSmokeAtivacaoCommand` | `NotaFlowsSmokeAtivacaoCommandTest` (6+) | `NotaFlowsSmokeAtivacaoCommandTest` — 7 passed |
| Runbook por venue (pré-requisitos da plataforma) | T10.9 | `docs/plans/notaflows/runbook-ativacao-producao.md` | `test -f` + `grep` do aceite | `test -f runbook-ativacao-producao.md` ok; `grep -c FISCAL_PRODUCAO_HABILITADA` = 3 |
| Smoke real em homologação (gate humano) | T10.9 | progress file | comandos do aceite T10.9 | executado 2026-12-30 (Sol): `--testar` exit 0 (`testado_em: 2026-12-30T13:58:27+00:00`); `--ida-volta --confirmo-chave-global-desligada` exit 0 (`ambiente_final: homologacao`) |
| Sem segredo nos arquivos novos; suíte/QA verdes | T10.10 | — | `NotaFlowsSegredoPermitidoTest`, suíte completa | `NotaFlowsSegredoPermitidoTest` (6 ações) verde; suíte NotaFlows 934 passed |
| Absorver dívidas fase-3 D-1/D-2 (parcial) | seção 1/10 | este plano | N/A: registro documental; remanescente em D-1/D-2 da seção 10 | nota em `fase-3-configuracao-fiscal-api.md` §10 (D-1/D-2); remanescente registrado |

## 12. Protocolo de revisão

1. `vendor/bin/sail artisan test --compact` verde, `vendor/bin/sail bin pint --dirty --format agent` sem pendências e `vendor/bin/sail npm run build` exit 0.
2. Cada linha da matriz de rastreabilidade tem artefato e teste existentes (nome conferido com `verificar_spec.py --testes`).
3. Experimentos de remoção das proteções críticas: gate local D3, confirmação de produção, `role:owner,general_manager` e a restrição "gate só em `erro`+`producao`" — a suíte precisa falhar em cada uma.
4. Cada célula da matriz de modos de execução tem teste pelo caminho real (HTTP e CLI).
5. Os critérios de saída são marcados somente com evidência (incluindo o resultado do smoke real); o status do plano muda só aqui, por `venus-revisa-plano`.
