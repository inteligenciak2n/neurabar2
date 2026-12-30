# Runbook — Ativação de produção fiscal por venue (fase-10)

Manual operacional para levar um venue de `homologacao` para `producao` com segurança
(fail-closed, sem bypass). A virada efetiva de qualquer venue é **decisão humana** (gate
da Sol/produto), não automatizável.

## 1. Pré-requisitos da plataforma (NotaFlows — externos, não verificáveis por API)

Estes itens são **informados pela NotaFlows** e exibidos na UI como texto informativo
(nunca como "OK"). A plataforma precisa confirmá-los por escrito antes da virada:

- **Chave global de produção** `FISCAL_PRODUCAO_HABILITADA` ligada na NotaFlows (controlada
  pela plataforma; o Neurabar não a altera). Se estiver desligada, notas em `producao`
  falham com `producao_desabilitada`.
- **CSRT por UF exigente**: configurado para **PR, SC, PE, AL, MT, PB, TO** (demais UFs não
  exigem). Ausente ⇒ `csrt_nao_configurado`.
- **Responsável técnico** (`infRespTec`, NT 2018.005) preenchido na organização do venue.
- **Município NFS-e** habilitado em produção na plataforma quando aplicável (n/a para
  NFC-e; mantido aqui apenas como referência de pré-requisito da plataforma).

## 2. Pré-requisitos do venue (admin `owner`/`general_manager`, RD21)

Na página **Settings > Fiscal** do Neurabar:

- Emitente cadastrado (com série NFC-e ativa) e CSC configurado.
- Certificado A1 ativo, dentro da validade e **testado** (`testado_em` presente no GET de
  certificados). O teste grava `testado_em` na NotaFlows; o Neurabar não persiste o dado
  localmente (lido ao vivo).
- Catálogo fiscal sem pendências do venue.
- Gatilhos de NFC-e (salão/delivery) preferencialmente em `manual` durante a ativação;
  se estiverem em `automatico`, a UI avisa no momento da troca e cada nota emitida em
  `producao` será real.
- Nenhuma nota em `aguardando`, `enviando` ou `falhou` no venue (o smoke `--ida-volta`
  recusa; confira antes de virar).

## 3. Passo a passo na UI

1. **Settings > Fiscal → Production activation**.
2. Clique em **Test certificate** (usa `POST /v1/certificados/{ref}/testar`). O resultado
   `200` com `disponivel: true` e `testado_em` aparece como **Tested at**; se a SEFAZ de
   homologação falhar (`sefaz_indisponivel`/`sefaz_resposta_ilegivel`) ou não aprovar
   (`certificado_nao_aprovado`), a mensagem pede tentar novamente — **retry é manual**
   (sem retry automático; botão permanece habilitado).
3. Confira o **Production checklist** (`producao.pendencias`): emitente, série NFC-e,
   CSC, certificado ativo/não vencido, certificado testado e ambiente fora de homologação.
   O botão **Switch to production** só habilita com o checklist vazio e a confirmação
   marcada.
4. Marque a confirmação ("I understand each note uses the environment at the time of
   issuance; automatic triggers will emit real notes") e clique em **Switch to production**
   (`PUT /settings/fiscal/ambiente` com `ambiente=producao`, `confirmar=true`).
5. A UI mostra o aviso de gatilhos automáticos e notas não enviadas do venue (aviso, não
   bloqueio). O troco é auditado (`notaflows.fiscal.ambiente_alterado`, before/after).
6. Divulgue os **Platform prerequisites** exibidos no bloco informativo; eles continuam
   pendências informadas da plataforma.

## 4. O que fazer por motivo de gate (D8)

Notas em `erro` com `ambiente=producao` mostram o motivo classificado no painel
(**Fiscal Notes**), mantendo o **Provider reason** original visível:

| Motivo (token no `motivo_provedor`) | Tipo | Ação |
|---|---|---|
| `certificado_nao_testado` | venue | Testar o certificado em Settings > Fiscal (botão **Test certificate**) e reenviar/reemitir conforme o estado |
| `producao_desabilitada` | plataforma | Pedir à NotaFlows para ligar `FISCAL_PRODUCAO_HABILITADA`; nada no Neurabar resolve |
| `csrt_nao_configurado` | plataforma | Pedir à NotaFlows para configurar o CSRT da UF exigente (PR, SC, PE, AL, MT, PB, TO) |
| `municipio_nfse_nao_habilitado` | plataforma | Pedir à NotaFlows para habilitar o município em produção (NFS-e) |
| `FalhaAntesDoEnvio` | pré-envio | Nada foi enviado à SEFAZ; tentar novamente (reenvio conforme o estado da nota) ou contatar suporte |

Sem token reconhecido ⇒ nenhuma classificação inventada (o texto original continua
exibido). Reenvio/reemissão seguem as regras de estado das fases 5/6; não há ação de
"forçar emissão" (fail-closed, RD14/RD21).

## 5. Voltar para homologação

- **Settings > Fiscal → Switch to homologation** (`PUT /settings/fiscal/ambiente` com
  `ambiente=homologacao`). A volta **nunca é bloqueada** pelo checklist — é a saída de
  segurança. Não há carência: cada nota carrega o ambiente do instante da solicitação no
  provedor.
- Confirme na UI o badge **Homologation** e, se quiser, `npm run smoke`: use
  `notaflows:smoke-emissao` (exige emitente em `homologacao`; recusa se ainda estiver em
  `producao`).

## 6. Avisos

- **Ida e volta sem carência**: notas solicitadas antes da troca usam o ambiente de
  então; notas solicitadas depois usam o novo ambiente. O aviso da UI e a auditoria
  before/after cobrem o risco operacional.
- **Gatilhos automáticos**: com gatilho em `automatico`, a emissão é disparada no
  fechamento/pagamento; em produção isso gera notas reais. Prefira `manual` na ativação
  e reative depois de validar o primeiro documento.
- **`testado_em` pode ser zerado** pela NotaFlows ao substituir o certificado; o checklist
  reflete a verdade do provedor (lido ao vivo, sem espelho local).

## 7. Procedimento de smoke com a Cardinal (gate humano da Sol)

Pré-condição obrigatória: **confirmação escrita da NotaFlows** de que
`FISCAL_PRODUCAO_HABILITADA` está desligada e de que os gatilhos do venue estão manuais.
Sem essa confirmação, **não** execute `--ida-volta`. Quem aciona o gate humano é a
Sol/produto (responsável humano), após revisar esta evidência; o comando nunca roda em
ambiente `production` do Laravel.

1. Teste do certificado (homologação, seguro):

   ```bash
   vendor/bin/sail artisan notaflows:smoke-ativacao <venue-cardinal> --testar
   ```

   Esperado: exit 0, saída com `testar: ok` e `testado_em: <ISO-8601>`.

2. Ida e volta (somente com a confirmação escrita da chave global desligada):

   ```bash
   vendor/bin/sail artisan notaflows:smoke-ativacao <venue-cardinal> --ida-volta --confirmo-chave-global-desligada
   ```

   Esperado: exit 0, `ambiente_anterior: homologacao`, `ambiente: producao`,
   `ambiente_final: homologacao`. O comando usa as mesmas Actions da UI, restaura
   `homologacao` no `finally` e confirma por GET; se a volta falhar, sai com exit 2 e
   `codigo: restauracao_falhou` com instrução para voltar manualmente em Settings > Fiscal.

3. Guardas do comando (recusa com exit 1 e `codigo` impresso, sem chamar o provedor):
   `ambiente_proibido` (Laravel `production`), `venue_invalido`, `vinculo_inexistente`,
   `vinculo_em_estado_invalido`, `opcao_ausente`, `confirmacao_ausente`,
   `gatilho_automatico_ativo`, `notas_pendentes_de_envio`.

4. Saída sem segredo: apenas códigos/estado (`testado_em`, ambiente antes/depois); nunca
   corpo de resposta, referências de emitente/certificado ou segredo.

5. A virada efetiva do venue (persistir `producao`) é feita depois, **manualmente** pela
   UI, pelo admin do venue — nunca pelo smoke.
