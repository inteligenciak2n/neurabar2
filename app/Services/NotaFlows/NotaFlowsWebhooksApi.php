<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Rotas de webhook do vínculo (`/v1/webhooks`) sob a credencial delegada (T6.1, D3).
 *
 * Sem estado em memória; o segredo de assinatura devolvido no 201 nunca entra
 * em log, exceção ou serialização — só retorna ao chamador no array de saída.
 */
final class NotaFlowsWebhooksApi
{
    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @param  list<string>  $eventos
     * @return array{referencia: string, estado: string, segredo: ?string, replay: bool}
     */
    public function criar(NotaFlowsPrincipal $principal, string $chave, string $url, array $eventos): array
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

        $resposta = $this->cliente->enviar(
            $principal,
            'POST',
            '/v1/webhooks',
            [
                'url' => $url,
                'eventos' => array_values(array_map(static fn ($evento): string => (string) $evento, $eventos)),
            ],
            $chave,
        );

        $json = $resposta->json();
        $recurso = $this->recurso($json);
        $replay = $resposta->status() === 200 || $resposta->ehReplayIdempotente();

        $referencia = $recurso['referencia'] ?? $json['referencia'] ?? null;

        if (! is_string($referencia) || ! Str::isUuid($referencia)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_sem_referencia: resposta 2xx sem referência UUID válida.',
                $resposta->status(),
                'resposta_sem_referencia',
                'resposta_sem_referencia',
            );
        }

        $segredo = null;

        if (! $replay) {
            $candidato = $json['segredo_assinatura'] ?? $recurso['segredo_assinatura'] ?? null;
            $segredo = is_string($candidato) && $candidato !== '' ? $candidato : null;
        }

        $estado = $recurso['estado'] ?? $json['estado'] ?? null;
        $estado = is_string($estado) && trim($estado) !== '' ? $estado : 'ativo';

        return [
            'referencia' => $referencia,
            'estado' => $estado,
            'segredo' => $segredo,
            'replay' => $replay,
        ];
    }

    /**
     * @return list<array{referencia: string, url: string, estado: string}>
     */
    public function listar(NotaFlowsPrincipal $principal): array
    {
        $this->validarPrincipal($principal);

        $resposta = $this->cliente->enviar($principal, 'GET', '/v1/webhooks');
        $json = $resposta->json();
        $dados = $json['dados'] ?? null;

        if (! is_array($dados)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_invalida: listagem de webhooks sem dados.',
                $resposta->status(),
                'resposta_invalida',
                'resposta_invalida',
            );
        }

        $resultado = [];

        foreach ($dados as $item) {
            if (! is_array($item)) {
                continue;
            }

            $referencia = $item['referencia'] ?? null;

            if (! is_string($referencia) || ! Str::isUuid($referencia)) {
                continue;
            }

            $resultado[] = [
                'referencia' => $referencia,
                'url' => is_string($item['url'] ?? null) ? $item['url'] : '',
                'estado' => is_string($item['estado'] ?? null) ? $item['estado'] : '',
            ];
        }

        return $resultado;
    }

    public function desativar(NotaFlowsPrincipal $principal, string $referencia): void
    {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);

        try {
            $this->cliente->enviar($principal, 'POST', sprintf('/v1/webhooks/%s/desativar', $referencia));
        } catch (NotaFlowsNaoEncontradoException|NotaFlowsConflitoException) {
            // Já inexistente/desativado: idempotente para o chamador.
        }
    }

    public function testar(NotaFlowsPrincipal $principal, string $referencia): void
    {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);

        $this->cliente->enviar($principal, 'POST', sprintf('/v1/webhooks/%s/testar', $referencia));
    }

    private function validarPrincipal(NotaFlowsPrincipal $principal): void
    {
        if ($principal->tipo() !== NotaFlowsPrincipalTipo::Delegado) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows principal_invalido: a rota exige credencial delegada do venue.',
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

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function recurso(array $json): array
    {
        $dados = $json['dados'] ?? null;

        return is_array($dados) ? $dados : $json;
    }
}
