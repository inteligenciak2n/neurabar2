<?php

namespace App\Support;

/**
 * Mensagens estáveis em inglês da configuração fiscal (D10, T3.8).
 *
 * O código é estável; a tradução para pt/es acontece no Vue (`Fiscal.json`).
 */
final class NotaFlowsMensagensFiscais
{
    public const MENSAGEM_GENERICA = 'Fiscal configuration failed. Please try again.';

    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'fiscal_incompleto',
        'venue_sem_cnpj_valido',
        'emitente_inconsistente',
        'serie_inconsistente',
        'fiscal_emitente_ausente',
        'fiscal_emitente_ja_cadastrado',
        'certificado_cnpj_divergente',
        'certificado_inconsistente',
        'certificado_nao_ativo',
        'credencial_sem_permissao',
        'credencial_invalida',
        'provedor_indisponivel_para_o_venue',
        'provedor_indisponivel',
        'operacao_em_andamento',
        'fiscal_em_andamento',
        'fiscal_vinculo_nao_operacional',
        'vinculo_inexistente',
        'vinculo_em_estado_invalido',
        'validacao_falhou',
        'resposta_invalida',
        'principal_invalido',
        'modelo_nao_suportado',
        'emitente_ja_cadastrado',
        'certificado_ja_ativo',
        'serie_ja_existe',
        'chave_idempotencia_reutilizada',
        'chave_idempotencia_invalida',
        'chave_idempotencia_ausente',
        'requisicao_invalida',
        'escopo_insuficiente',
        'requer_usuario',
        'emissao_bloqueada_por_inadimplencia',
        'revendedor_suspenso',
        'revendedor_encerrado',
        'limite_requisicoes',
        'nao_autenticado',
        'conexao',
        'servico_indisponivel',
        'erro_interno',
        'sefaz_indisponivel',
        'sefaz_resposta_ilegivel',
        'certificado_nao_aprovado',
        'certificado_sem_referencia',
        'producao_checklist_incompleto',
        'ambiente_invalido',
        'ambiente_confirmacao_ausente',
    ];

    /**
     * @var array<string, string>
     */
    private const MENSAGENS = [
        'fiscal_incompleto' => 'Fill in the fiscal details before continuing.',
        'venue_sem_cnpj_valido' => 'The venue CNPJ is missing or invalid.',
        'emitente_inconsistente' => 'The issuer could not be confirmed with NotaFlows. Please contact support.',
        'serie_inconsistente' => 'The NFC-e series could not be confirmed with NotaFlows. Please contact support.',
        'fiscal_emitente_ausente' => 'Register the issuer before continuing.',
        'fiscal_emitente_ja_cadastrado' => 'The issuer is already registered and cannot be changed.',
        'certificado_cnpj_divergente' => 'The active certificate belongs to a different CNPJ than the venue.',
        'certificado_inconsistente' => 'The certificate could not be confirmed with NotaFlows. Please contact support.',
        'certificado_nao_ativo' => 'The certificate is not active.',
        'credencial_sem_permissao' => 'The fiscal credential does not have the required permission.',
        'credencial_invalida' => 'The fiscal credential is invalid. Please contact support.',
        'provedor_indisponivel_para_o_venue' => 'The fiscal provider is unavailable for this venue.',
        'provedor_indisponivel' => 'The fiscal provider is unavailable. Please try again later.',
        'operacao_em_andamento' => 'Another fiscal operation is in progress. Please try again shortly.',
        'fiscal_em_andamento' => 'Another fiscal operation is in progress. Please try again shortly.',
        'fiscal_vinculo_nao_operacional' => 'The fiscal link is not operational. Please contact support.',
        'vinculo_inexistente' => 'The fiscal link is not operational. Please contact support.',
        'vinculo_em_estado_invalido' => 'The fiscal link is not operational. Please contact support.',
        'validacao_falhou' => 'The fiscal data was rejected. Please review the fields and try again.',
        'resposta_invalida' => 'The fiscal provider returned an unexpected response. Please try again.',
        'principal_invalido' => 'The fiscal credential cannot configure this venue.',
        'modelo_nao_suportado' => 'Only the NFC-e model is supported.',
        'emitente_ja_cadastrado' => 'The issuer is already registered.',
        'certificado_ja_ativo' => 'The certificate is already active.',
        'serie_ja_existe' => 'The NFC-e series already exists.',
        'chave_idempotencia_reutilizada' => 'A conflicting fiscal request was detected. Please try again.',
        'chave_idempotencia_invalida' => 'The fiscal request key is invalid.',
        'chave_idempotencia_ausente' => 'The fiscal request key is missing.',
        'requisicao_invalida' => 'The fiscal request is invalid.',
        'escopo_insuficiente' => 'The fiscal credential does not have the required permission.',
        'requer_usuario' => 'This action requires a venue user.',
        'emissao_bloqueada_por_inadimplencia' => 'The fiscal provider is unavailable for this venue.',
        'revendedor_suspenso' => 'The fiscal provider is unavailable for this venue.',
        'revendedor_encerrado' => 'The fiscal provider is unavailable for this venue.',
        'limite_requisicoes' => 'The fiscal provider is unavailable. Please try again later.',
        'nao_autenticado' => 'The fiscal credential is invalid. Please contact support.',
        'conexao' => 'The fiscal provider is unavailable. Please try again later.',
        'servico_indisponivel' => 'The fiscal provider is unavailable. Please try again later.',
        'erro_interno' => 'The fiscal provider is unavailable. Please try again later.',
        'sefaz_indisponivel' => 'The SEFAZ test service is unavailable. Please try again later.',
        'sefaz_resposta_ilegivel' => 'SEFAZ returned an unreadable response. Please try again.',
        'certificado_nao_aprovado' => 'The certificate test was not approved by SEFAZ. Please try again.',
        'certificado_sem_referencia' => 'Send the certificate before testing it.',
        'producao_checklist_incompleto' => 'Complete the production checklist before switching environments.',
        'ambiente_invalido' => 'The environment is invalid.',
        'ambiente_confirmacao_ausente' => 'Confirm the environment change to continue.',
    ];

    public static function paraCodigo(string $codigo): string
    {
        return self::MENSAGENS[$codigo] ?? self::MENSAGEM_GENERICA;
    }
}
