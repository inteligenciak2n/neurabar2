<?php

namespace App\Exceptions\NotaFlows;

/**
 * Erros de domínio da configuração fiscal do venue (T3.4–T3.8).
 *
 * O código é estável para a UI (`NotaFlowsMensagensFiscais`) e o mapeamento
 * dos erros do provedor para códigos fiscais acontece em `deErroDoProvedor()`.
 */
final class NotaFlowsConfiguracaoFiscalException extends NotaFlowsException
{
    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'fiscal_incompleto',
        'venue_sem_cnpj_valido',
        'emitente_inconsistente',
        'serie_inconsistente',
        'fiscal_emitente_ausente',
        'certificado_cnpj_divergente',
        'certificado_inconsistente',
        'certificado_nao_ativo',
        'credencial_sem_permissao',
        'credencial_invalida',
        'provedor_indisponivel_para_o_venue',
        'provedor_indisponivel',
        'operacao_em_andamento',
    ];

    public static function porCodigo(string $codigo, ?int $status = null, ?int $retryAfter = null): self
    {
        return new self(
            sprintf('NotaFlows fiscal %s: falha de configuração fiscal.', $codigo),
            $status,
            $codigo,
            $codigo,
            null,
            [],
            $retryAfter,
        );
    }

    /**
     * Mapeia erros do provedor para os códigos estáveis da UI (D10).
     *
     * Validação (400/422) é propagada intacta para preservar `erros()` por campo;
     * conflitos além de `operacao_em_andamento` também seguem o tipo original.
     */
    public static function deErroDoProvedor(NotaFlowsException $e): NotaFlowsException
    {
        if ($e instanceof self) {
            return $e;
        }

        if ($e instanceof NotaFlowsValidacaoException) {
            return $e;
        }

        if ($e instanceof NotaFlowsAutenticacaoException) {
            return self::porCodigo('credencial_invalida', 401);
        }

        if ($e instanceof NotaFlowsAcessoNegadoException) {
            $codigo = $e->codigo() ?? '';

            if ($codigo !== '' && (
                str_starts_with($codigo, 'emissao_bloqueada')
                || in_array($codigo, ['revendedor_suspenso', 'revendedor_encerrado'], true)
            )) {
                return self::porCodigo('provedor_indisponivel_para_o_venue', 403);
            }

            return self::porCodigo('credencial_sem_permissao', 403);
        }

        if ($e instanceof NotaFlowsLimiteException
            || $e instanceof NotaFlowsServidorException
            || $e instanceof NotaFlowsConexaoException) {
            return self::porCodigo('provedor_indisponivel', $e->status(), $e->retryAfter());
        }

        if ($e instanceof NotaFlowsConflitoException && $e->codigo() === 'operacao_em_andamento') {
            return self::porCodigo('operacao_em_andamento', 409, $e->retryAfter());
        }

        return $e;
    }
}
