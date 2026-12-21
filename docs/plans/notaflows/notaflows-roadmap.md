# Integração Neurabar ↔ NotaFlows — Roadmap

> Roadmap macro gerado por `jupiter-cria-plano`. Detalhamento de cada fase: `mercurio-detalha-plano`.
> Data: 2026-12-17 · **revisado 2026-12-21** (docs públicas revalidadas). Contratos NotaFlows: **2.0.0** — `v1.yaml` (integrador), `v1-revendedor.yaml` (representante), `v1-admin.yaml` (admin interno); prefixo `/api/v1` mantido. Fontes: `/docs/changelog`, `/docs/guias/revendedores`, `/docs/guias/emissao-nfe`, `/docs/openapi/v1-revendedor.yaml`.

## 1. Objetivo, visão e resultado esperado

Permitir que cada venue (tenant) do Neurabar emita **NFC-e (modelo 65)** para seus pedidos de salão e delivery, usando a NotaFlows como provedora fiscal (armazenamento, autorização SEFAZ, certificados), com o Neurabar atuando como **revendedor multi-tenant**: provisiona uma organização NotaFlows por venue, **configura-a ponta a ponta via API** (emitente, certificado A1, série/CSC, webhook) e monitora o ciclo de vida de cada nota.

**Resultado esperado:** ao fechar uma comanda (ou por ação manual, conforme configuração do venue), a NFC-e é emitida automaticamente e o operador acompanha autorização, rejeição e cancelamento dentro do Neurabar — com status em tempo real via webhook — e baixa XML/PDF.

## 2. Problema, usuários, jornadas e métricas

**Problema:** venues de bar/restaurante precisam emitir NFC-e por exigência fiscal, mas não têm integração; hoje não existe nenhum dado fiscal no produto (nem CNPJ/IE estruturado por venue — `tax_id` é campo genérico, `database/migrations/saas/2026_05_22_184239_create_venues_table.php:18`).

**Usuários:**
- Operador do venue (emite, acompanha, cancela notas no pedido/comanda)
- Administrador do venue (configura dados fiscais, certificado A1, série, gatilhos por canal — tudo dentro do Neurabar)
- Neurabar (revendedora): provisiona organizações, acompanha consumo e repasse

**Jornada principal:** admin configura fiscal do venue no Neurabar (emitente + certificado A1 + CSC via API) → primeiro pedido fechado → NFC-e emitida automaticamente → **webhook atualiza status em tempo real** (polling reconcilia perdas) → nota autorizada com XML/PDF baixáveis → (quando preciso) cancelamento.

**Métricas de sucesso (MLP):** % de pedidos elegíveis com NFC-e emitida sem intervenção manual; tempo médio pedido-fechado → nota autorizada; taxa de rejeição SEFAZ; zero perda de emissão por erro transiente (idempotência/replay); zero perda de evento de status (webhook + reconciliação).

## 3. Escopo do MLP e fora de escopo

**MLP (fases 1–7):** conectividade OAuth2, provisionamento ponta a ponta de organizações por venue (org + credencial delegada + emitente + certificado A1 + série/CSC + webhook via API), catálogo fiscal, emissão de NFC-e com gatilhos por canal, sincronização de status por webhook com download de XML/PDF, cancelamento de NFC-e. Ambiente alvo: **homologação**.

**Fora do MLP (fases futuras):** NFe modelo 55 B2B (`fase-8` futura), carta de correção e inutilização, contingência offline/svc (contrato 1.8.0 já documentado — entra junto com produção), cobrança atacado/repasse (`fase-8`), produção fiscal (depende de habilitação da NotaFlows + certificado testado por venue).

**Não será feito:** emissão NFS-e municipal; cadastros `/clientes` e `/produtos` da NotaFlows (emissão envia itens e destinatário inline — RD15); gestão avançada de certificados no Neurabar (renovação/emissão do A1 — Neurabar apenas envia o PFX e sinaliza vencimento via webhook `certificado.vencendo`).

## 4. Estado atual e evidências

| Fato | Evidência |
|---|---|
| Multi-tenant: `Venue` (saas) + conexão operacional por tenant (`HasOperationalConnection`, `TenantConnectionResolver`, `SetVenueContext`) | `app/Models/Tenant/Venue.php`, `app/Services/TenantConnectionResolver.php:31-75`, `app/Http/Middleware/SetVenueContext.php:23-48` |
| Módulo `FiscalNote` já existe no catálogo com página scaffold vazia | `app/Enums/ModuleCode.php:16,25,42`, `resources/js/Pages/FiscalNote/Index.vue`, `routes/web/operational.php:181` |
| Sem campos fiscais (IE, CRT, IBGE, regime) em nenhum modelo/migration | busca em `app/` + `database/migrations/` |
| Pedido não tem totais nem "pago": comanda fecha via `CloseAttendanceAction`/`RegisterPaymentAction` (grand_total − paid ≤ 0.01) | `app/Actions/Orders/CloseAttendanceAction.php:29-34`, `app/Actions/Payment/RegisterPaymentAction.php:281-297` |
| `Payment`/`PaymentItem` guardam totais, formas e troco; `PaymentMethod` enum: cash, credit_card, debit_card, pix, other, table_credit (sem tPag SEFAZ) | `app/Models/Payment/Payment.php:22-53`, `app/Enums/PaymentMethod.php:7-12` |
| Produtos sem NCM/unidade/SKU; `OrderItem` sem snapshot fiscal | `app/Models/Menu/Product.php:22-34`, `app/Models/Orders/OrderItem.php:23-33` |
| Padrão de integração: Contract + Real + Fake, binding em `register()`, config em `config/services.php` | `app/Contracts/Subscription/PaymentGatewayContract.php`, `app/Providers/AppServiceProvider.php:40-49,61-111` |
| Webhooks públicos existentes com token por header; job+retry com `GatewayWebhookEvent` | `routes/api.php:54-57`, `app/Http/Controllers/Api/PaymentWebhookController.php:50-65`, `app/Jobs/Subscription/ProcessGatewayWebhookJob.php:30-98` |
| NotaFlows: OAuth2 client_credentials OK (escopos `organizacoes:provisionar`, `notas:emitir`, `notas:consultar`); token 900 s; `GET /v1/revendedor/organizacoes` → 200 vazio | verificação manual 2026-12-17 |
| **2.0.0 (2026-12-18): quebra de contrato** — `Idempotency-Key` **obrigatória** nas 7 rotas de criação de configuração (`certificados`, `certificados/{ref}/substituir`, `emitentes`, `emitentes/{ref}/series`, `clientes`, `produtos`, `webhooks`); sem header → `400 chave_idempotencia_ausente`; formato `^[A-Za-z0-9._:-]{8,128}$`; replay → `200` + `Idempotent-Replay: true`; mesmo corpo exigido (`409 chave_idempotencia_reutilizada`) | `/docs/changelog` §2.0.0, `/docs/guias/revendedores` §Idempotência |
| **Fluxo M2M ponta a ponta (2026-12-18):** credencial delegada emitida pelo revendedor **configura** a organização (emitente, certificado A1, séries/CSC, clientes, produtos, webhooks) via gate `configurador`; novos escopos concedíveis `organizacoes:gerir` e `webhooks:gerir`; roteiro oficial: *provisionar → credencial delegada → emitente → certificado → cliente/produto → webhook → emissão*; credencial do revendedor **não** configura (`403 requer_usuario`) | `/docs/changelog` 2026-12-18, `/docs/guias/revendedores` §Configurar |
| **Rotação de segredo pelo representante (2026-12-19):** `POST /v1/organizacoes/{uuid}/credenciais/{clientId}/rotacao` mantém a credencial delegada e devolve o secret só na execução original; replay → `segredo_disponivel: false`; `GET /v1/organizacoes/{uuid}/credenciais` lista metadados (nunca segredo) | `/docs/changelog` 2026-12-19, `/docs/openapi/v1-revendedor.yaml` |
| Auditoria do representante `GET /v1/organizacoes/{uuid}/auditoria` (opt-in da plataforma, default off; eventos do próprio canal) | `/docs/changelog` 2026-12-19 |
| Suspensão/encerramento do revendedor revalidados por request (`403 revendedor_suspenso`/`revendedor_encerrado`) — derruba credenciais delegadas em cascata e é revertida ao reativar | `/docs/changelog` 2026-12-18 |
| Webhooks: assinatura HMAC-SHA256, entrega at-least-once, segredo aparece 1× (replay não reexibe; perdeu → desativa e cria outro); eventos `nota.*` e `certificado.vencendo`; allowlist de domínio por org (opt-in da plataforma) reconferida no envio | `/docs/guias/webhooks`, `/docs/changelog` 1.8.0/2026-12-18 |
| Emissão NFCe: `presenca` inclui `entrega`; PIX é `forma=17`; troco > 0 exige pagamento em dinheiro (`422 troco_sem_pagamento_dinheiro`); destinatário opcional (consumidor não identificado); tributação resolvida pelo motor RTC (modo delegado default no CRT 3); downloads de XML/PDF por **URL assinada** de curta duração | `/docs/guias/emissao-nfe` §NFCe/Pagamentos/Consulta |
| Contingência (1.8.0): NFCe `offline` nasce `em_contingencia` (não-terminal) e **recusa cancelamento** até autorizar (`409 nota_nao_cancelavel`) | `/docs/guias/emissao-nfe` §Contingência |
| Cobrança atacado (2026-12-14): faturas com `vencimento_em`/`saldo_em_aberto`, `GET /v1/cobranca/atacado/dividas` (bloqueio derivado), `PATCH /v1/cobranca/atacado/teto` (por org) e `/teto-agregado`; emissão → `403 emissao_bloqueada_por_inadimplencia` | `/docs/changelog` 2026-12-14, `/docs/openapi/v1-revendedor.yaml` |
| Escopo `documentacao:ler` (MCP) existe no catálogo e é concedível à credencial **delegada**; a credencial revendedor atual não o tem (403 em 2026-12-17) — solicitar à NotaFlows é opcional | `/docs/openapi/v1-revendedor.yaml` securitySchemes, verificação manual 2026-12-17 |

## 5. Requisitos e regras consolidados

**Funcionais**
1. 1 organização NotaFlows por venue, provisionada sob a credencial revendedor (`POST /v1/organizacoes`, `Idempotency-Key` por venue, `usuario_inicial` como proprietário da org).
2. Credencial delegada por organização (`POST /v1/organizacoes/{uuid}/credenciais`, secret aparece 1×) — armazenada criptografada; rotação via `POST .../{clientId}/rotacao` como caminho de recuperação.
3. Emissão de NFC-e (`POST /v1/nfce`) com `Idempotency-Key` por (venue, pedido, tentativa); processamento assíncrono (202 → `pendente`).
4. Gatilho de emissão configurável por venue, com opções separadas por canal (salão / delivery): automático ao fechar comanda, ou manual.
5. Sincronização de status até estado terminal (autorizada/rejeitada/denegada/cancelada/erro, com `em_contingencia` não-terminal), **webhook primário (HMAC, at-least-once, processamento idempotente) + polling de reconciliação**, com download de XML e PDF (URL assinada).
6. Cancelamento de NFC-e (`POST /v1/nfce/{referencia}/cancelamento`); nota `em_contingencia` não é cancelável até autorizar.
7. Configuração fiscal ponta a ponta via API: emitente (`POST /v1/emitentes` — `Idempotency-Key` obrigatória desde 2.0.0), certificado A1 (`POST /v1/certificados`, multipart `arquivo`/`senha`), série e CSC por emitente; PFX e senha nunca persistidos nem logados no Neurabar.
8. Catálogo fiscal: NCM, unidade, CFOP e tributação por produto com defaults por venue; snapshot no item na hora da emissão; tributação delegada ao motor RTC (CRT 3) com matriz fechada na spec.
9. Falhas fail-closed: 403 `emissao_bloqueada_por_inadimplencia`/`teto_de_consumo_atingido` e `revendedor_suspenso`/`revendedor_encerrado` bloqueiam emissão e sinalizam o venue; 401/5xx → retry com backoff; nunca emitir duplicado (idempotência do provedor + replay tolerado).
10. Ambiente: emitentes nascem em **homologação**; produção exige habilitação na NotaFlows + certificado testado pelo venue.

**Não funcionais:** segredos por venue (credencial delegada + segredo de webhook) criptografados em repouso; PFX/senha de certificado em trânsito sem persistência; auditoria de ações fiscais (`AuditLog` existente); observabilidade de emissões (log por nota) e de entregas de webhook; testes com `Http::fake` seguindo o padrão do projeto.

## 6. Decisões (RD)

| ID | Decisão | Estado |
|---|---|---|
| RD1 | Modelo **revendedor multi-tenant**: 1 organização NotaFlows por venue, credencial revendedor única no Neurabar | confirmada |
| RD2 | OAuth2 client_credentials; token cacheado em Redis com TTL < 900 s (já validado: token de 15 min) | confirmada |
| RD3 | MVP emite **somente NFC-e (modelo 65)**; NFe modelo 55 fica para fase futura | confirmada |
| RD4 | Gatilho de emissão **configurável por venue, por canal** (automático/manual) | confirmada |
| RD5 | **Certificado A1 enviado via API M2M** (`certificados:gerir` na credencial delegada): o admin do venue faz upload do PFX pelo Neurabar — sem idas ao painel NotaFlows. PFX/senha não persistidos; vencimento sinalizado via webhook `certificado.vencendo` | confirmada (revisada 2026-12-21) |
| RD6 | MVP cobre emissão, status, XML/PDF e **cancelamento**; CCe, inutilização e NFe fora | confirmada |
| RD7 | Sincronização de status: **webhook primário** — o Neurabar registra o webhook de cada org via credencial delegada (`webhooks:gerir`, agora concedível; indisponível até 2026-12-18) — com **polling de reconciliação** como fallback para eventos perdidos | confirmada (revisada 2026-12-21) |
| RD8 | **Homologação primeiro**; go-live em produção é gate operacional externo (NotaFlows + certificados testados) | confirmada |
| RD9 | **Cobrança atacado entra no roadmap** como fase pós-MLP (consumo, faturas, dívidas, teto, repasse) | confirmada |
| RD10 | Credenciais delegadas e segredos de webhook por venue armazenados com criptografia Laravel (`Crypt`); perda de segredo resolvida por rotação (credencial) ou recriação (webhook) | proposta |
| RD11 | `FiscalNote` (conexão operacional do venue) rastreia referência/tipo/estado/ambiente e vínculos com pedido; mapeamento venue↔organização NotaFlows na conexão `saas` | proposta |
| RD12 | Mapeamento `PaymentMethod` → `tPag` SEFAZ: cash=01, credit_card=03, debit_card=04, **pix=17 (confirmado pela doc pública)**; table_credit a definir (99?) — fechar na spec da fase de emissão | aberta (parcial) |
| RD13 | `Idempotency-Key` = `{venue}:{pedido}:{tentativa}` (compatível com `^[A-Za-z0-9._:-]{8,128}$`); reemissão após rejeição usa nova chave (replay 200 com `Idempotent-Replay: true` tolerado) | proposta |
| RD14 | Bloqueios da NotaFlows (inadimplência/teto) viram estado visível no painel do venue, sem tentativa de bypass | confirmada |
| RD15 | Cadastros NotaFlows `/clientes` e `/produtos` **fora do MLP**: emissão envia itens e destinatário inline (NFCe sem destinatário é válida); cadastros ficam como fase futura, se o painel/checklist exigir | proposta (nova) |
| RD16 | Vínculo provisionado com `organizacoes:provisionar` + os 5 escopos do MLP — `notas:emitir`, `notas:consultar`, `certificados:gerir`, `organizacoes:gerir`, `webhooks:gerir` — limitado aos `escopos_maximos` do revendedor; credencial delegada restrita aos 5 escopos concedíveis do MLP (sem `organizacoes:provisionar`); `cobranca:consultar` entra na fase-8 (evidência: diagnóstico NotaFlows e API — `422 escopo_nao_permitido` na credencial) | confirmada |

## 7. Arquitetura em nível macro

- **Camada de conectividade:** `NotaFlowsClient` (HTTP) + `NotaFlowsTokenManager` (cache Redis) sob contrato `NotaFlowsContract` com `Fake` para local/testing — espelha o padrão `PaymentGatewayContract`. **Dois principals:** credencial revendedor (provisionar, reconciliar, cobrança) e credencial delegada por venue (configurar + operar), cada um com cache de token próprio.
- **Config:** `config/notaflows.php` (base_url, client_id, client_secret revendedor) — já existe; adicionar timeouts/retry e versão de contrato pinada (2.0.0).
- **Saas (conexão `saas`):** tabela de vínculo `venues ↔ organizações NotaFlows` (uuid, credencial delegada criptografada, segredo de webhook criptografado, status do provisionamento).
- **Operacional (conexão do venue):** campos fiscais do venue, catálogo fiscal por produto, `FiscalNote` (estado, referência, ambiente, links XML/PDF), configuração de gatilho por canal.
- **Jobs:** emissão (database queue, idempotente), polling de reconciliação por venue com notas não-terminais (fallback do webhook), job de processamento de webhook (padrão `ProcessGatewayWebhookJob`), comandos de reconciliação de organizações e de rotação de segredo.
- **Webhook receptor:** endpoint público único com verificação HMAC por organização, tolerância at-least-once (dedup por event id) e dispatch para job por venue.
- **UI:** aba fiscal em `Settings` do venue (dados fiscais, upload do A1, CSC, gatilhos por canal) + ações de nota no pedido/comanda; página `FiscalNote` scaffold existente vira o painel de notas.

## 8. Fases

### fase-1 — Conectividade NotaFlows (OAuth2 + cliente HTTP)
- **Objetivo/valor:** cliente testado e versionado que autentica e fala com a API NotaFlows; habilita todas as fases seguintes.
- **Entrega macro:** contrato + driver real + fake, token manager com cache (revendedor e por-venue), tratamento de erros do provedor (problem+json), testes com `Http::fake`, specs **2.0.0** (`v1.yaml` + `v1-revendedor.yaml`) pinadas.
- **Critério de conclusão:** suite verde provando autenticação, cache de token, replay idempotente e mapeamento de erros; smoke real contra `/v1/status` e `GET /v1/revendedor/organizacoes`.
- **Dependências:** — (nenhuma)
- **Não entra:** regras de negócio de provisionamento/emissão.
- **Riscos:** contrato muda rápido (2.0.0 publicada como quebra sem transição) — mitigado por pinagem + testes de contrato + acompanhar changelog.

### fase-2 — Provisionamento ponta a ponta (organização + credencial delegada)
- **Objetivo/valor:** cada venue com organização NotaFlows própria e credencial delegada operacional completa (escopos do MLP — RD16).
- **Entrega macro:** modelo de vínculo saas, action idempotente de provisionamento (`POST /v1/organizacoes` com `escopos` do vínculo + `usuario_inicial` + credencial delegada), rotação de segredo (`POST .../credenciais/{clientId}/rotacao`), listagem (`GET .../credenciais`), encerramento de vínculo (`DELETE .../vinculo`), comando de reconciliação com `GET /v1/revendedor/organizacoes`, status no painel admin.
- **Critério de conclusão:** provisionar venue em homologação via comando/UI e ver a organização listada na API do revendedor; replay idempotente sem duplicar; rotação de segredo refletida e operante.
- **Dependências:** fase-1
- **Não entra:** emitente/certificado/CSC (fase-3), cobrança (fase-8).
- **Riscos:** secret delegado só aparece 1× (rotação do representante é o caminho de recuperação); `revendedor_suspenso`/`revendedor_encerrado` derrubam delegados em cascata (sinalizar e monitorar); `escopos_maximos`/`limite_organizacoes` do revendedor são premissas externas da NotaFlows.

### fase-3 — Configuração fiscal via API (emitente, certificado A1, série/CSC)
- **Objetivo/valor:** venue fiscalmente habilitado em homologação **sem sair do Neurabar**: emitente + certificado A1 ativo (+ série e CSC), tudo via credencial delegada.
- **Entrega macro:** campos fiscais por venue (IE, CRT, código IBGE, série), formulário em Settings, upload do PFX (multipart `arquivo`/`senha`, sem persistência), actions `POST /v1/emitentes`, `POST /v1/certificados`, série e CSC — todos com `Idempotency-Key` (obrigatória desde 2.0.0) e tratamento dos 409 naturais (`emitente_ja_cadastrado`, `certificado_ja_ativo`) como "já configurado".
- **Critério de conclusão:** emitente e certificado ativo criados pela UI do Neurabar em homologação e consultáveis via API; validações de negócio e replays cobertos por teste.
- **Dependências:** fase-2
- **Não entra:** produção; renovação automática de certificado (vencimento é sinalizado via webhook na fase-6).
- **Riscos:** PFX/senha transitam pelo Neurabar (decisão RD5) — nunca logar/persistir; retry com mesma chave exige mesmo corpo — tratar `certificado_ja_ativo` como sucesso quando a intenção original é incerta; dados fiscais inválidos (422) — UX de erro; ausência de código IBGE hoje exige cadastro novo no venue.

### fase-4 — Catálogo fiscal de produtos
- **Objetivo/valor:** produtos com NCM/unidade/CFOP/tributação para emissão válida na SEFAZ.
- **Entrega macro:** campos fiscais em `Product`, defaults por venue, snapshot fiscal no `OrderItem` na emissão, UI de edição; tributação delegada ao motor RTC do NotaFlows (default no CRT 3) com matriz por produto fechada na spec.
- **Critério de conclusão:** catálogo com dados fiscais alimenta payload de emissão em teste de ponta a ponta (fake).
- **Dependências:** fase-2
- **Não entra:** cadastros `/produtos` e `/clientes` da NotaFlows (RD15); cálculo tributário complexo.
- **Riscos:** produtos sem NCM → emissão bloqueada (fail-closed com sinalização).

### fase-5 — Emissão de NFC-e
- **Objetivo/valor:** pedido fechado vira NFC-e pendente na NotaFlows sem intervenção (ou por ação manual, por canal).
- **Entrega macro:** mapper pedido→`EmissaoRequest` (itens, pagamentos tPag, troco, `presenca` por canal: salão=presencial, delivery=entrega), configuração de gatilho por canal, job idempotente, entidade `FiscalNote`, action manual de emissão.
- **Critério de conclusão:** em homologação, pedido de teste emitido de ponta a ponta via UI/job com nota `pendente` consultável; replay não duplica; falhas de rede não perdem emissão.
- **Dependências:** fase-1, fase-3, fase-4
- **Não entra:** status/consulta (fase-6), cancelamento (fase-7), contingência offline (entra com produção; contrato 1.8.0 já documentado).
- **Riscos:** RD12 (table_credit) precisa ser fechada; troco > 0 exige pagamento em dinheiro (tPag 01) — validar no mapper; 403 de inadimplência/teto/suspensão deve virar estado visível (RD14).

### fase-6 — Sincronização por webhook (status, XML, PDF)
- **Objetivo/valor:** operador vê a nota autorizada/rejeitada em tempo real e baixa documentos dentro do Neurabar.
- **Entrega macro:** registro do webhook por org via credencial delegada (`POST /v1/webhooks` — `Idempotency-Key` obrigatória, segredo HMAC aparece 1× e é guardado criptografado), receptor público com validação HMAC por org e dedup at-least-once (padrão `GatewayWebhookEvent`), eventos `nota.autorizada`/`rejeitada`/`denegada`/`erro`/`em_contingencia`/`certificado.vencendo`, polling de reconciliação para não-terminais, estados da `FiscalNote`, download de XML/PDF (URL assinada), sinalização no pedido, retry/backoff.
- **Critério de conclusão:** nota real em homologação chega a estado terminal via webhook no Neurabar com XML/PDF baixáveis; evento perdido (webhook desligado) recuperado pelo polling; rejeição SEFAZ visível ao operador.
- **Dependências:** fase-2 (credencial com `webhooks:gerir`), fase-5
- **Não entra:** cancelamento (fase-7).
- **Riscos:** segredo de webhook perdido → desativar e recriar (rota de recuperação no painel); allowlist de domínio do webhook (opt-in da plataforma NotaFlows) pode bloquear o host do Neurabar — validar cedo; polling respeita `throttle:publico` (60/min por IP) — agendar por venue com backoff.

### fase-7 — Cancelamento de NFC-e
- **Objetivo/valor:** cancelar nota autorizada dentro do prazo SEFAZ a partir do pedido.
- **Entrega macro:** action `POST /v1/nfce/{referencia}/cancelamento`, justificativa, estados de cancelamento, restrições por estado da nota (inclui `em_contingencia` não cancelável — 409).
- **Critério de conclusão:** cancelamento real em homologação refletido no painel; erros (fora de prazo/estado inválido) tratados.
- **Dependências:** fase-6
- **Não entra:** CCe, inutilização, cancelamento de NFe.
- **Riscos:** prazo SEFAZ de cancelamento (geralmente 30 min) — UX de aviso.

### fase-8 — Cobrança atacado (repasse e teto)
- **Objetivo/valor:** Neurabar acompanha consumo e repassa custo NotaFlows aos venues com bloqueio por teto.
- **Entrega macro:** consumo/faturas (`vencimento_em`, `saldo_em_aberto`), dívidas (`GET /v1/cobranca/atacado/dividas`), teto por org (`PATCH .../atacado/teto`) e teto agregado (`.../teto-agregado`), definição de teto por venue, integração com assinatura/billing existente (`app/Services/Billing`), escopo `cobranca:atacado` na credencial revendedor.
- **Critério de conclusão:** consumo real de um venue em homologação visível no admin Neurabar; teto configurável bloqueia emissão no venue (403 mapeado).
- **Dependências:** fase-2
- **Não entra:** checkout/cartão do revendedor (fora do escopo inicial; NotaFlows cobra por fora).
- **Riscos:** contrato de faturamento de atacado pode mudar; alinhar repasse com o modelo comercial do Neurabar.

## 9. Sequência, paralelismo, caminho crítico e gates

```
fase-1 ──▶ fase-2 ──▶ fase-3 ──▶ fase-5 ──▶ fase-6 ──▶ fase-7   (caminho crítico)
                 │              │
                 ├──▶ fase-4 ───┘
                 └──▶ fase-8 (paralela após fase-2; pós-MLP)
```

- **Caminho crítico:** 1→2→3→5→6→7.
- **Paralelismo real:** fase-4 com fase-3 (ambas após fase-2); fase-8 independente de 3–7.
- **Gates:** G1 após fase-1 (cliente estável, specs 2.0.0 pinadas); G2 após fase-5 (primeira NFC-e pendente real em homologação); G3 após fase-7 (MLP completo em homologação — decisão humana de seguir para produção, RD8).
- **MLP:** fases 1–7; **pós-MLP:** fase-8 (+ NFe/CCe/inutilização/contingência em fases futuras).

## 10. Riscos, mitigação, premissas e pendências

| Risco | Impacto | Mitigação |
|---|---|---|
| Contrato NotaFlows evolui rápido (2.0.0 publicada como quebra sem transição) | integração quebra a qualquer momento | pinar versão, testes de contrato, acompanhar changelog a cada release |
| PFX/senha do A1 transitam pelo Neurabar (RD5) | material criptográfico do cliente exposto a incidente | nunca persistir/logar; upload em trânsito direto; auditoria do fluxo |
| Segredo de webhook perdido (aparece 1×) | status para de chegar em tempo real | guardar criptografado; polling de reconciliação cobre a lacuna; recriar webhook por comando |
| `revendedor_suspenso`/`revendedor_encerrado` derruba credenciais delegadas | todos os venues param de emitir | monitorar/sinalizar; manter contato com a NotaFlows para reativação |
| Allowlist de domínio de webhook (opt-in da plataforma NotaFlows) | entregas de webhook bloqueadas | validar o host público do Neurabar com a NotaFlows desde a fase-6 |
| Secret delegado perdido (aparece 1×) | venue sem emissão | criptografia + rotação (`/credenciais/{clientId}/rotacao`) em comando de recuperação |
| `documentacao:ler` ausente na credencial revendedor | MCP indisponível para o revendedor | usar specs públicos pinados; escopo agora é concedível à credencial delegada (solicitar é opcional) |
| Produção fiscal é gate externo | atraso no go-live | homologação completa no MLP; runbook de ativação por venue |
| Dados fiscais incompletos por venue/produto | emissão bloqueada | fail-closed com sinalização clara (nunca emitir com dados errados) |

**Premissas:** credencial revendedor mantém escopos `organizacoes:provisionar` (+ `cobranca:atacado` para a fase-8); `escopos_maximos` do revendedor inclui os 5 escopos do MLP (RD16); `limite_organizacoes` comporta a base de venues; token 900 s permanece; homologação aceita emitentes de teste sem certificado testado (produção exige).

**Pendências externas:** nenhuma bloqueante para o MLP — RD7 (webhooks) resolvida em 2026-12-18; alinhar com a NotaFlows apenas a allowlist de domínio (fase-6) e os escopos da credencial revendedor (RD16).

## 11. Índice de fases

| Fase | Nome | Spec | Status |
|---|---|---|---|
| fase-1 | Conectividade NotaFlows (OAuth2 + cliente HTTP) | [fase-1-conectividade-notaflows.md](fase-1-conectividade-notaflows.md) | Implementada |
| fase-2 | Provisionamento ponta a ponta (organização + credencial delegada) | [fase-2-provisionamento-ponta-a-ponta.md](fase-2-provisionamento-ponta-a-ponta.md) | Implementada |
| fase-3 | Configuração fiscal via API (emitente, certificado A1, CSC) | [fase-3-configuracao-fiscal-api.md](fase-3-configuracao-fiscal-api.md) | Implementada |
| fase-4 | Catálogo fiscal de produtos | - | Sem spec |
| fase-5 | Emissão de NFC-e | - | Sem spec |
| fase-6 | Sincronização por webhook (status, XML, PDF) | - | Sem spec |
| fase-7 | Cancelamento de NFC-e | - | Sem spec |
| fase-8 | Cobrança atacado (repasse e teto) | - | Sem spec |

## 12. Próximo passo

Detalhar a primeira fase elegível (`fase-1 — Conectividade NotaFlows`) com `mercurio-detalha-plano`, que fecha contratos (versão 2.0.0 pinada), matriz de testes e aceite por comando.
