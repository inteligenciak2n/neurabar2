<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Chamada tipada `POST /v1/nfce/{referencia}/cancelamento` (T7.1, D1, D2, D6).
 *
 * Sem estado em memória; não repetir aqui (retry é do cliente HTTP e da
 * repetição do operador com a mesma chave). Não lê campos do corpo da
 * resposta (P1): o estado autoritativo vem do `GET`.
 */
final class NotaFlowsCancelamentoApi
{
    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @return array{replay: bool}
     */
    public function cancelar(
        NotaFlowsPrincipal $principal,
        string $referencia,
        string $justificativa,
        string $chaveIdempotencia,
    ): array {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);
        $justificativa = $this->validarJustificativa($justificativa);
        $this->validarChave($chaveIdempotencia);

        $resposta = $this->cliente->enviar(
            $principal,
            'POST',
            sprintf('/v1/nfce/%s/cancelamento', $referencia),
            ['justificativa' => $justificativa],
            $chaveIdempotencia,
        );

        return ['replay' => $resposta->ehReplayIdempotente()];
    }

    private function validarPrincipal(NotaFlowsPrincipal $principal): void
    {
        if ($principal->tipo() !== NotaFlowsPrincipalTipo::Delegado) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows principal_invalido: o cancelamento exige credencial delegada do venue.',
                null,
                'principal_invalido',
                'principal_invalido',
            );
        }
    }

    private function validarReferencia(string $referencia): void
    {
        if (! Str::isUuid($referencia)) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows requisicao_invalida: referencia deve ser um UUID válido.',
                null,
                'requisicao_invalida',
                'requisicao_invalida',
            );
        }
    }

    private function validarJustificativa(string $justificativa): string
    {
        $justificativa = trim($justificativa);
        $tamanho = mb_strlen($justificativa);

        if ($tamanho < 15 || $tamanho > 255 || preg_match('/[\r\n]/', $justificativa) === 1) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows validacao_falhou: justificativa fora do contrato.',
                null,
                'validacao_falhou',
                'validacao_falhou',
            );
        }

        return $justificativa;
    }

    private function validarChave(string $chaveIdempotencia): void
    {
        if (trim($chaveIdempotencia) === '') {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows chave_idempotencia_ausente: a rota exige Idempotency-Key.',
                null,
                'chave_idempotencia_ausente',
                'chave_idempotencia_ausente',
            );
        }

        if (preg_match(NotaFlowsValidadorRequisicao::FORMATO_CHAVE_IDEMPOTENCIA, $chaveIdempotencia) !== 1) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows chave_idempotencia_invalida: Idempotency-Key fora do formato.',
                null,
                'chave_idempotencia_invalida',
                'chave_idempotencia_invalida',
            );
        }
    }
}
