# Contratos NotaFlows pinados

Versão pinada: **2.0.0** (`contract_version` em `config/notaflows.php`).

Arquivos obtidos de `https://api.nota-flows.com/docs/openapi/` em 2026-12-21:

| Arquivo | Origem | SHA-256 |
|---|---|---|
| `v1.yaml` | https://api.nota-flows.com/docs/openapi/v1.yaml | `0c378b2ab173efa23d05c973aefb05a739cf4f5a0a95aa946f303c42736f274e` |
| `v1-revendedor.yaml` | https://api.nota-flows.com/docs/openapi/v1-revendedor.yaml | `f9fa9072a04b9a5e4d79029f09b8aeef07afad05a8ef87e8ee9f511629769a64` |

`v1-admin.yaml` não é consumido pelo Neurabar e não é pinado.

## Principais OAuth2 (client_credentials)

- **revendedor** — credencial da config (`NOTA_FLOWS_CLIENT_ID_REVENDEDOR` / `NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR`); provisiona e reconcilia organizações.
- **delegado** — credencial delegada de um venue, fornecida por chamada (`NotaFlowsPrincipal::delegado()`); a fase-2 a persiste criptografada e a decripta para uso.

## Rotas da fase-2 (provisionamento)

- `POST /v1/organizacoes` (Idempotency-Key obrigatória)
- `POST /v1/organizacoes/{uuid}/credenciais` (Idempotency-Key obrigatória)
- `GET /v1/organizacoes/{uuid}/credenciais`
- `POST /v1/organizacoes/{uuid}/credenciais/{clientId}/rotacao` (Idempotency-Key obrigatória)
- `DELETE /v1/organizacoes/{uuid}/vinculo`
- `GET /v1/revendedor/organizacoes` (paginação `proximo_apos_id`/`apos_id`, a confirmar no smoke)

Premissa (D-5): a resposta de `POST .../credenciais` é `RespostaGenerica` (`{dados: object}`); `client_id`, `client_secret` e `segredo_disponivel` são aceitos em `dados.*` ou na raiz; os nomes reais dos campos serão confirmados no smoke de homologação.

## Como atualizar o contrato

1. Ler o changelog em `https://api.nota-flows.com/docs/changelog` e baixar os dois YAML de `https://api.nota-flows.com/docs/openapi/`.
2. Conferir `info.version` dos dois specs e comparar com a versão pinada.
3. Atualizar `v1.yaml`, `v1-revendedor.yaml`, gerar `SHA256SUMS` (`sha256sum v1.yaml v1-revendedor.yaml > SHA256SUMS`), atualizar `contract_version` em `config/notaflows.php` e este README.
4. Rodar `vendor/bin/sail artisan test --compact --filter=NotaFlowsContratoPinadoTest`.
5. Revisar `NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA`, `NotaFlowsProblema` e `NotaFlowsClient` contra as mudanças do spec.
