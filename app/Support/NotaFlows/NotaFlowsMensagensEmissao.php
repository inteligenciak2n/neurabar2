<?php

namespace App\Support\NotaFlows;

/**
 * Mensagens estáveis em inglês da emissão de NFC-e (D14, T5.5).
 *
 * A tradução para pt/es acontece no Vue (`FiscalNotes.json`).
 */
final class NotaFlowsMensagensEmissao
{
    public const MENSAGEM_GENERICA = 'NFC-e issuance failed. Please try again.';

    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'comanda_nao_fechada',
        'pagamento_nao_liquidado',
        'venue_fiscal_incompleto',
        'comanda_sem_itens',
        'catalogo_fiscal_incompleto',
        'pagamento_consolidado',
        'totais_inconsistentes',
        'item_sem_valor',
        'pagamento_excede_total',
        'pagamento_insuficiente',
        'troco_sem_pagamento_dinheiro',
        'forma_pagamento_sem_tpag',
        'vinculo_indisponivel',
        'payload_adulterado',
        'acesso_negado',
        'emissao_bloqueada_por_inadimplencia',
        'teto_de_consumo_atingido',
        'revendedor_suspenso',
        'revendedor_encerrado',
        'requer_usuario',
        'vinculo_sem_escopo',
        'chave_idempotencia_reutilizada',
        'chave_idempotencia_invalida',
        'chave_idempotencia_ausente',
        'validacao_falhou',
        'emissao_esgotada',
        'resposta_sem_referencia',
        'resposta_invalida',
        'nao_autenticado',
        'requisicao_invalida',
        'principal_invalido',
        'limite_requisicoes',
        'conexao',
        'servico_indisponivel',
        'erro_interno',
        'nota_em_andamento',
        'estado_nao_permite_reenvio',
        'estado_nao_permite_reemissao',
        'nota_ja_existe_no_provedor',
        'modulo_indisponivel',
        'documento_indisponivel',
        'documento_resposta_invalida',
        'documento_temporariamente_indisponivel',
        'sincronizacao_nao_permitida',
        'provedor_indisponivel',
        'nota_nao_cancelavel',
        'nota_ja_cancelada',
        'cancelamento_em_andamento',
        'cancelamento_recusado',
        'documento_consumidor_invalido',
        'documento_nao_editavel',
    ];

    /**
     * @var array<string, string>
     */
    private const MENSAGENS = [
        'comanda_nao_fechada' => 'The order has not been closed yet.',
        'pagamento_nao_liquidado' => 'The payment has not been settled yet.',
        'venue_fiscal_incompleto' => 'Fiscal settings are incomplete for this venue.',
        'comanda_sem_itens' => 'The order has no items to issue.',
        'catalogo_fiscal_incompleto' => 'Some items have incomplete fiscal data.',
        'pagamento_consolidado' => 'Table payments covering multiple orders cannot be issued in one NFC-e.',
        'totais_inconsistentes' => 'The order totals do not match the payment totals.',
        'item_sem_valor' => 'An item has no taxable value to issue.',
        'pagamento_excede_total' => 'The payment amount exceeds the order total.',
        'pagamento_insuficiente' => 'The payment amount is less than the order total.',
        'troco_sem_pagamento_dinheiro' => 'Cash change requires a cash payment.',
        'forma_pagamento_sem_tpag' => 'The payment method could not be mapped to a fiscal payment type.',
        'vinculo_indisponivel' => 'The fiscal link is not available for this venue.',
        'payload_adulterado' => 'The stored fiscal payload failed its integrity check.',
        'acesso_negado' => 'The fiscal provider denied this issuance.',
        'emissao_bloqueada_por_inadimplencia' => 'Issuance is blocked by the fiscal provider due to an open invoice.',
        'teto_de_consumo_atingido' => 'Issuance is blocked by the fiscal provider consumption limit.',
        'revendedor_suspenso' => 'Issuance is blocked because the provider reseller is suspended.',
        'revendedor_encerrado' => 'Issuance is blocked because the provider reseller is closed.',
        'requer_usuario' => 'This action requires a venue user.',
        'vinculo_sem_escopo' => 'The fiscal link does not have the required permission.',
        'chave_idempotencia_reutilizada' => 'A conflicting fiscal request was detected.',
        'chave_idempotencia_invalida' => 'The fiscal request key is invalid.',
        'chave_idempotencia_ausente' => 'The fiscal request key is missing.',
        'validacao_falhou' => 'The fiscal provider rejected the issuance data.',
        'emissao_esgotada' => 'NFC-e issuance failed after retries.',
        'resposta_sem_referencia' => 'The fiscal provider returned an unexpected response.',
        'resposta_invalida' => 'The fiscal provider returned an unexpected response.',
        'nao_autenticado' => 'The fiscal credential is invalid. Please contact support.',
        'requisicao_invalida' => 'The fiscal request is invalid.',
        'principal_invalido' => 'The fiscal credential cannot issue for this venue.',
        'limite_requisicoes' => 'The fiscal provider is rate limiting requests. Please try again later.',
        'conexao' => 'The fiscal provider is unavailable. Please try again later.',
        'servico_indisponivel' => 'The fiscal provider is unavailable. Please try again later.',
        'erro_interno' => 'The fiscal provider returned an internal error. Please try again later.',
        'nota_em_andamento' => 'An NFC-e is already being issued for this order.',
        'estado_nao_permite_reenvio' => 'This NFC-e cannot be resent in its current state.',
        'estado_nao_permite_reemissao' => 'This NFC-e cannot be reissued in its current state.',
        'nota_ja_existe_no_provedor' => 'An NFC-e already exists for this order at the fiscal provider.',
        'modulo_indisponivel' => 'The fiscal note module is not active for this venue.',
        'documento_indisponivel' => 'The NFC-e document is not available.',
        'documento_resposta_invalida' => 'The fiscal provider returned an unexpected document.',
        'documento_temporariamente_indisponivel' => 'The document is temporarily unavailable. Please try again later.',
        'sincronizacao_nao_permitida' => 'This NFC-e cannot be synchronized in its current state.',
        'provedor_indisponivel' => 'The fiscal provider is unavailable. Please try again later.',
        'nota_nao_cancelavel' => 'This NFC-e cannot be cancelled in its current state.',
        'nota_ja_cancelada' => 'This NFC-e is already cancelled.',
        'cancelamento_em_andamento' => 'A cancellation is already in progress for this NFC-e.',
        'cancelamento_recusado' => 'The fiscal provider refused the cancellation.',
        'documento_consumidor_invalido' => 'The customer tax id on this order is invalid. Correct it and reissue.',
        'documento_nao_editavel' => 'The customer tax id can only be changed on a rejected note.',
    ];

    public static function paraCodigo(string $codigo): string
    {
        return self::MENSAGENS[$codigo] ?? self::MENSAGEM_GENERICA;
    }
}
