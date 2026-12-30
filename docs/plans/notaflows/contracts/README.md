# Contratos NotaFlows pinados

Contratos pinados: **v1.yaml 2.0.0** (integrador) e **v1-revendedor.yaml 2.1.0** (representante); `contract_version` em `config/notaflows.php` permanece **2.0.0** (User-Agent; decisão fase-9).

Arquivos obtidos de `https://api.nota-flows.com/docs/openapi/` em 2026-12-28:

| Arquivo | Versão | SHA-256 |
|---|---|---|
| `v1.yaml` (https://api.nota-flows.com/docs/openapi/v1.yaml) | 2.0.0 | `0c378b2ab173efa23d05c973aefb05a739cf4f5a0a95aa946f303c42736f274e` |
| `v1-revendedor.yaml` (https://api.nota-flows.com/docs/openapi/v1-revendedor.yaml) | 2.1.0 | `6fab16b9fe4b41946bc0e6e7139a27ec12d672332c541a799c12f5d47ff7672c` |

`v1-admin.yaml` não é consumido pelo Neurabar e não é pinado.
## Principais OAuth2 (client_credentials)
- **revendedor** — credencial da config (`NOTA_FLOWS_CLIENT_ID_REVENDEDOR` / `NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR`); provisiona, transfere e reconcilia organizações.
- **delegado** — credencial delegada de um venue (`NotaFlowsPrincipal::delegado()`); a fase-2 a persiste criptografada e a decripta para uso.

## Rotas da fase-2 (provisionamento)
- `POST /v1/organizacoes` (Idempotency-Key obrigatória), `POST /v1/organizacoes/{uuid}/credenciais` (Idempotency-Key obrigatória), `GET /v1/organizacoes/{uuid}/credenciais`, `POST /v1/organizacoes/{uuid}/credenciais/{clientId}/rotacao` (Idempotency-Key obrigatória), `DELETE /v1/organizacoes/{uuid}/vinculo`, `GET /v1/revendedor/organizacoes` (paginação `proximo_apos_id`/`apos_id`).
- Premissa (D-5): resposta de `POST .../credenciais` é `RespostaGenerica` (`{dados: object}`); `client_id`, `client_secret` e `segredo_disponivel` aceitos em `dados.*` ou raiz; confirmar no smoke.

## Rotas da fase-6 (webhooks, consulta e download)
- `POST /v1/webhooks` (Idempotency-Key; 201 com `segredo_assinatura` 1×; replay 200 sem segredo), `GET /v1/webhooks`, `POST /v1/webhooks/{ref}/desativar|testar` (nunca `reativar`); entrega HMAC `X-Notaflows-Assinatura: t=<unix>,v1=<hex>` sobre `t.'.'.corpo`, at-least-once, dedup por `referencia`.
- `GET /v1/nfce/{ref}` (fonte autoritativa) e `GET /v1/nfce/{ref}/xml|pdf` (200 binário `application/xml`/`application/pdf`; proxy segue até 2 redirects https sem repassar `Authorization`).
- Premissa P1 do corpo (a confirmar no smoke): JSON objeto com `referencia` em `referencia`/`dados.referencia` (UUID) e evento em `evento`/`tipo`/`event`; o corpo só dispara, o estado vem do GET. Como validar P1: `notaflows:smoke-webhook <venue> --registrar --testar` imprime `evento`, `referencia` e chaves (nunca valores) e falha com exit ≠ 0.

## Rotas da fase-7 (cancelamento)
- `POST /v1/nfce/{ref}/cancelamento` (`POST /v1/{tipo}/{referencia}/cancelamento`, `tipo` ∈ `nfe`/`nfce`; escopo `notas:emitir`; `Idempotency-Key` **obrigatória** `^[A-Za-z0-9._:-]{8,128}$`; corpo `CancelamentoRequest {justificativa 15–255 sem quebra de linha}`; `codigo_motivo` fora do MVP).
- Respostas do contrato: `200 RespostaGenerica {dados: object}` (inclusive replay com `Idempotent-Replay: true`), `401`, `403`, `422`, `429`, `500`; não há `202` nem `409` no YAML.
- Premissa P1 (D-7): o formato de `dados` e se o provedor devolve `cancelada` na hora não são especificados; 2xx significa só "pedido aceito" — a verdade vem do `GET /v1/nfce/{ref}` (polling/webhook).
- `409 nota_nao_cancelavel` vem só do guia (`/docs/guias/emissao-nfe` §Contingência; nota `em_contingencia` barrada localmente). Códigos reais de recusa do `422` (prazo, evento já registrado) são lacuna D-7: qualquer 4xx definitivo vira `cancelamento_recusado` com `motivo_codigo` sanitizado.
- Como validar em homologação: `notaflows:smoke-cancelamento <venue> <referencia> --confirmar` (só nota `ambiente=homologacao`, sem `--confirmar` sai com exit 2, imprime estados/status/chaves e nunca justificativa nem valores).

## Rotas da fase-9 (transferência)
- `POST /v1/transferencias` (Idempotency-Key obrigatória; corpo `{documento, escopos}` + `webhook_url` https quando habilitado; `segredo_assinatura` 1× no 202 gravado criptografado; replay sem segredo), `GET /v1/transferencias/{uuid}` (`estado`, `motivo_recusa`, `expira_em`, `criada_em`, `encerrada_em`), `GET /v1/transferencias` (filtros `estado`/`apos_id`).
- `Transferencia` usada: `uuid`, `estado` (solicitada/consentida/aprovada/recusada/expirada/cancelada/em_arbitragem/concluida), `documento`, `escopos`, `motivo_recusa`, `expira_em`, `criada_em`, `encerrada_em`; sem `organizacao_uuid`.
- `OrganizacaoDoRevendedor` usada: `uuid`, `documento` (nullable), `estado` (`ativa` para casar a org transferida).

## Como atualizar o contrato
1. Ler changelog e baixar os YAML de `/docs/openapi/`; conferir `info.version` de cada spec (integrador e representante podem divergir).
2. Atualizar `v1.yaml`, `v1-revendedor.yaml`, `SHA256SUMS` e este README (não editar YAML à mão); rodar `NotaFlowsContratoPinadoTest` e revisar `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA`, `NotaFlowsProblema` e `NotaFlowsClient`.
