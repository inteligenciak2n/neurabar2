<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Chamada tipada `POST /v1/nfce` sob o principal delegado do venue (T5.4, D3, D10).
 *
 * Sem estado em memória; não repete a chamada (retry é do cliente e do job).
 */
final class NotaFlowsEmissaoApi
{
    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{referencia: string, status: string, ambiente: ?string, replay: bool}
     */
    public function emitirNfce(NotaFlowsPrincipal $principal, string $chave, array $payload): array
    {
        $this->validarPrincipal($principal);

        if (trim($chave) === '') {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows chave_idempotencia_ausente: a rota exige Idempotency-Key.',
                null,
                'chave_idempotencia_ausente',
                'chave_idempotencia_ausente',
            );
        }

        $resposta = $this->cliente->enviar($principal, 'POST', '/v1/nfce', $payload, $chave);

        $json = $resposta->json();
        $dados = $json['dados'] ?? null;
        $recurso = is_array($dados) ? $dados : $json;

        $referencia = $recurso['referencia'] ?? null;

        if (! is_string($referencia) || ! Str::isUuid($referencia)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_sem_referencia: resposta 2xx sem referência UUID válida.',
                $resposta->status(),
                'resposta_sem_referencia',
                'resposta_sem_referencia',
            );
        }

        $status = $recurso['estado'] ?? $recurso['status'] ?? null;
        $status = is_string($status) && trim($status) !== '' ? $status : 'pendente';

        $ambiente = $recurso['ambiente'] ?? null;
        $ambiente = is_string($ambiente) && trim($ambiente) !== '' ? $ambiente : null;

        return [
            'referencia' => $referencia,
            'status' => $status,
            'ambiente' => $ambiente,
            'replay' => $resposta->ehReplayIdempotente(),
        ];
    }

    private function validarPrincipal(NotaFlowsPrincipal $principal): void
    {
        if ($principal->tipo() !== NotaFlowsPrincipalTipo::Delegado) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows principal_invalido: a emissão exige credencial delegada do venue.',
                null,
                'principal_invalido',
                'principal_invalido',
            );
        }
    }
}
