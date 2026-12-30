<?php

namespace App\Services\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use Illuminate\Http\Client\Response;

/**
 * Converte uma resposta HTTP de erro do provedor em exceção tipada.
 *
 * Corpo fora do formato application/problem+json vira `codigo = resposta_invalida`
 * (exceto 401/429, que têm código padrão próprio). O corpo bruto nunca entra na
 * mensagem da exceção; `detalhe` é truncado a 500 caracteres.
 */
final class NotaFlowsProblema
{
    public const DETALHE_MAX = 500;

    public static function deResposta(Response $resposta): NotaFlowsException
    {
        $status = $resposta->status();
        $json = self::decodificarJson($resposta);

        $codigo = self::textoOuNull($json, 'codigo');
        $titulo = self::textoOuNull($json, 'titulo');
        $detalhe = self::textoOuNull($json, 'detalhe');

        if ($detalhe !== null && mb_strlen($detalhe) > self::DETALHE_MAX) {
            $detalhe = mb_substr($detalhe, 0, self::DETALHE_MAX);
        }

        $erros = is_array($json['erros'] ?? null) ? $json['erros'] : [];
        $retryAfter = self::retryAfter($resposta);

        $codigo ??= match ($status) {
            401 => 'nao_autenticado',
            429 => 'limite_requisicoes',
            default => 'resposta_invalida',
        };

        $mensagem = sprintf('NotaFlows %d %s: %s', $status, $codigo, $titulo ?? '');
        $argumentos = [$mensagem, $status, $codigo, $titulo, $detalhe, $erros, $retryAfter];

        return match (true) {
            $status === 400, $status === 422 => new NotaFlowsValidacaoException(...$argumentos),
            $status === 401 => new NotaFlowsAutenticacaoException(...$argumentos),
            $status === 403 => new NotaFlowsAcessoNegadoException(...$argumentos),
            $status === 404 => new NotaFlowsNaoEncontradoException(...$argumentos),
            $status === 409 => new NotaFlowsConflitoException(...$argumentos),
            $status === 429 => new NotaFlowsLimiteException(...$argumentos),
            $status >= 500 && $status <= 599 => new NotaFlowsServidorException(...$argumentos),
            default => new NotaFlowsException(...$argumentos),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodificarJson(Response $resposta): array
    {
        $corpo = trim($resposta->body());

        if ($corpo === '') {
            return [];
        }

        $decodificado = json_decode($corpo, true);

        return is_array($decodificado) ? $decodificado : [];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private static function textoOuNull(array $json, string $campo): ?string
    {
        $valor = $json[$campo] ?? null;

        return is_string($valor) && $valor !== '' ? $valor : null;
    }

    private static function retryAfter(Response $resposta): ?int
    {
        $valor = $resposta->header('Retry-After');

        if (is_array($valor)) {
            $valor = $valor[0] ?? null;
        }

        if (! is_string($valor)) {
            return null;
        }

        $valor = trim($valor);

        return preg_match('/^\d+$/', $valor) === 1 ? (int) $valor : null;
    }
}
