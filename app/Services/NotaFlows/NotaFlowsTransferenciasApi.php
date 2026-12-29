<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Rotas de transferência de organização existente sob o principal revendedor (T9.3).
 *
 * O corpo do POST leva somente `documento` e `escopos` (D6/RD17: sem webhook_url);
 * `segredo_assinatura` da resposta é descartado e nunca retorna.
 */
final class NotaFlowsTransferenciasApi
{
    public const MAX_PAGINAS_LISTAGEM = 50;

    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @param  list<string>  $escopos
     * @return array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string, segredo_assinatura: ?string}
     */
    public function solicitar(string $chave, string $documento, array $escopos, ?string $webhookUrl = null): array
    {
        if (preg_match('/^\d{14}$/', $documento) !== 1) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows requisicao_invalida: documento deve ter 14 dígitos.',
                null,
                'requisicao_invalida',
                'requisicao_invalida',
            );
        }

        $corpo = [
            'documento' => $documento,
            'escopos' => array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos)),
        ];

        if ($webhookUrl !== null) {
            if (! str_starts_with($webhookUrl, 'https://')) {
                throw new NotaFlowsRequisicaoInvalidaException(
                    'NotaFlows webhook_url_invalida: webhook_url deve usar https.',
                    null,
                    'webhook_url_invalida',
                    'webhook_url_invalida',
                );
            }

            $corpo['webhook_url'] = $webhookUrl;
        }

        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/transferencias',
            $corpo,
            $chave,
        );

        $recurso = $this->recurso($resposta);
        $normalizada = $this->normalizarTransferencia($recurso, $resposta);
        $candidato = $resposta->json()['segredo_assinatura'] ?? $recurso['segredo_assinatura'] ?? null;
        $segredo = ($resposta->status() === 200 || $resposta->ehReplayIdempotente())
            ? null
            : (is_string($candidato) && trim($candidato) !== '' ? $candidato : null);
        $normalizada['segredo_assinatura'] = $segredo;

        return $normalizada;
    }

    /**
     * @return array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string}
     */
    public function consultar(string $transferenciaUuid): array
    {
        if (! Str::isUuid($transferenciaUuid)) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows requisicao_invalida: transferenciaUuid deve ser um UUID válido.',
                null,
                'requisicao_invalida',
                'requisicao_invalida',
            );
        }

        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            sprintf('/v1/transferencias/%s', $transferenciaUuid),
        );

        return $this->normalizarTransferencia($this->recurso($resposta), $resposta);
    }

    /**
     * @return list<array{uuid: string, estado: string, documento: ?string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string}>
     */
    public function listar(string $estado): array
    {
        $resultado = [];
        $consulta = ['estado' => $estado];

        for ($pagina = 1; $pagina <= self::MAX_PAGINAS_LISTAGEM; $pagina++) {
            $resposta = $this->cliente->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/transferencias',
                [],
                null,
                $consulta,
            );

            $json = $resposta->json();
            $dados = $json['dados'] ?? null;

            if (! is_array($dados)) {
                throw $this->respostaInvalida($resposta, 'listagem de transferências sem dados.');
            }

            foreach ($dados as $item) {
                if (! is_array($item)) {
                    throw $this->respostaInvalida($resposta, 'item de transferência inválido.');
                }

                $resultado[] = $this->normalizarTransferencia($item, $resposta, true);
            }

            $proximo = $json['proximo_apos_id'] ?? null;

            if ($proximo === null) {
                return $resultado;
            }

            $consulta['apos_id'] = $proximo;
        }

        throw new NotaFlowsProtocoloException(
            'NotaFlows resposta_invalida: paginação de transferências excedeu o limite de 50 páginas.',
            null,
            'resposta_invalida',
            'resposta_invalida',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function recurso(NotaFlowsResposta $resposta): array
    {
        $json = $resposta->json();
        $dados = $json['dados'] ?? null;

        return is_array($dados) ? $dados : $json;
    }

    /**
     * @param  array<string, mixed>  $recurso
     * @return array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string, documento?: ?string}
     */
    private function normalizarTransferencia(array $recurso, NotaFlowsResposta $resposta, bool $incluirDocumento = false): array
    {
        $uuid = $recurso['uuid'] ?? null;
        $estado = $recurso['estado'] ?? null;

        if (! is_string($uuid) || ! Str::isUuid($uuid) || ! is_string($estado) || trim($estado) === '') {
            throw $this->respostaInvalida($resposta, 'transferência sem uuid/estado válidos.');
        }

        $normalizada = [
            'uuid' => $uuid,
            'estado' => $estado,
            'motivo_recusa' => $this->textoOuNull($recurso, 'motivo_recusa'),
            'expira_em' => $this->textoOuNull($recurso, 'expira_em'),
            'criada_em' => $this->textoOuNull($recurso, 'criada_em'),
            'encerrada_em' => $this->textoOuNull($recurso, 'encerrada_em'),
        ];

        if ($incluirDocumento) {
            $normalizada['documento'] = $this->textoOuNull($recurso, 'documento');
        }

        return $normalizada;
    }

    /**
     * @param  array<string, mixed>  $recurso
     */
    private function textoOuNull(array $recurso, string $campo): ?string
    {
        $valor = $recurso[$campo] ?? null;

        return is_string($valor) && trim($valor) !== '' ? $valor : null;
    }

    private function respostaInvalida(NotaFlowsResposta $resposta, string $motivo): NotaFlowsProtocoloException
    {
        return new NotaFlowsProtocoloException(
            'NotaFlows resposta_invalida: '.$motivo,
            $resposta->status(),
            'resposta_invalida',
            'resposta_invalida',
        );
    }
}
