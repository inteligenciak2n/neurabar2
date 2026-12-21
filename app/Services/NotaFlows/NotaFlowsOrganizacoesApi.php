<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Chamadas do revendedor para as 6 rotas do provisionamento (T2.3).
 *
 * Estado zero em memória; todas as requisições usam o principal revendedor.
 * Valores que entram no caminho são validados como UUID antes do envio (P14).
 */
final class NotaFlowsOrganizacoesApi
{
    public const MAX_PAGINAS_LISTAGEM = 50;

    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @param  array<string, mixed>  $corpo
     * @return array{uuid: string, estado: string}
     */
    public function provisionar(string $chave, array $corpo): array
    {
        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/organizacoes',
            $corpo,
            $chave,
        );

        // O provedor devolve o recurso na raiz no 201 e envelopado em `dados` no replay 200.
        $uuid = $this->valor($resposta, 'uuid');
        $estado = $this->valor($resposta, 'estado');

        if (! is_string($uuid) || ! Str::isUuid($uuid) || ! is_string($estado) || trim($estado) === '') {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_invalida: resposta de provisionamento sem uuid/estado válidos.',
                $resposta->status(),
                'resposta_invalida',
                'resposta_invalida',
            );
        }

        return ['uuid' => $uuid, 'estado' => $estado];
    }

    /**
     * @param  list<string>  $escopos
     * @return array{client_id: ?string, client_secret: ?string, segredo_disponivel: bool}
     */
    public function criarCredencial(string $organizacaoUuid, string $chave, string $nome, array $escopos): array
    {
        $this->validarUuid($organizacaoUuid, 'organizacaoUuid');

        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            sprintf('/v1/organizacoes/%s/credenciais', $organizacaoUuid),
            [
                'nome' => $nome,
                'escopos' => array_values($escopos),
            ],
            $chave,
        );

        $clientId = $this->textoOuNull($resposta, 'client_id');
        $clientSecret = $this->textoOuNull($resposta, 'client_secret');
        $flag = $this->valor($resposta, 'segredo_disponivel');
        $disponivel = ! $resposta->ehReplayIdempotente() && $flag !== false && $clientSecret !== null;

        return [
            'client_id' => $clientId,
            'client_secret' => $disponivel ? $clientSecret : null,
            'segredo_disponivel' => $disponivel,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarCredenciais(string $organizacaoUuid): array
    {
        $this->validarUuid($organizacaoUuid, 'organizacaoUuid');

        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            sprintf('/v1/organizacoes/%s/credenciais', $organizacaoUuid),
        );

        $json = $resposta->json();
        $dados = $json['dados'] ?? null;

        if (! is_array($dados)) {
            throw $this->respostaInvalida($resposta, 'listagem de credenciais sem dados.');
        }

        return array_values(array_filter($dados, static fn ($item): bool => is_array($item)));
    }

    /**
     * @return array{client_secret: ?string, segredo_disponivel: bool}
     */
    public function rotacionarCredencial(string $organizacaoUuid, string $clientId, string $chave): array
    {
        $this->validarUuid($organizacaoUuid, 'organizacaoUuid');
        $this->validarUuid($clientId, 'clientId');

        $resposta = $this->cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            sprintf('/v1/organizacoes/%s/credenciais/%s/rotacao', $organizacaoUuid, $clientId),
            [],
            $chave,
        );

        $clientSecret = $this->textoOuNull($resposta, 'client_secret');
        $flag = $this->valor($resposta, 'segredo_disponivel');
        $disponivel = ! $resposta->ehReplayIdempotente() && $flag !== false && $clientSecret !== null;

        return [
            'client_secret' => $disponivel ? $clientSecret : null,
            'segredo_disponivel' => $disponivel,
        ];
    }

    public function encerrarVinculo(string $organizacaoUuid): void
    {
        $this->validarUuid($organizacaoUuid, 'organizacaoUuid');

        try {
            $this->cliente->enviar(
                NotaFlowsPrincipal::revendedor(),
                'DELETE',
                sprintf('/v1/organizacoes/%s/vinculo', $organizacaoUuid),
            );
        } catch (NotaFlowsNaoEncontradoException $e) {
            if ($e->codigo() === 'organizacao_nao_autorizada') {
                return;
            }

            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarOrganizacoes(): array
    {
        $resultado = [];
        $consulta = [];

        for ($pagina = 1; $pagina <= self::MAX_PAGINAS_LISTAGEM; $pagina++) {
            $resposta = $this->cliente->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/revendedor/organizacoes',
                [],
                null,
                $consulta,
            );

            $json = $resposta->json();
            $dados = $json['dados'] ?? null;

            if (! is_array($dados)) {
                throw $this->respostaInvalida($resposta, 'listagem de organizações sem dados.');
            }

            foreach ($dados as $item) {
                if (is_array($item)) {
                    $resultado[] = $item;
                }
            }

            $proximo = $json['proximo_apos_id'] ?? null;

            if ($proximo === null) {
                return $resultado;
            }

            $consulta = ['apos_id' => $proximo];
        }

        throw new NotaFlowsProtocoloException(
            'NotaFlows resposta_invalida: paginação de organizações excedeu o limite de 50 páginas.',
            null,
            'resposta_invalida',
            'resposta_invalida',
        );
    }

    private function validarUuid(string $valor, string $campo): void
    {
        if (! Str::isUuid($valor)) {
            throw new NotaFlowsRequisicaoInvalidaException(
                sprintf('NotaFlows requisicao_invalida: %s deve ser um UUID válido.', $campo),
                null,
                'requisicao_invalida',
                'requisicao_invalida',
            );
        }
    }

    private function valor(NotaFlowsResposta $resposta, string $campo): mixed
    {
        $json = $resposta->json();

        if (is_array($json['dados'] ?? null) && array_key_exists($campo, $json['dados'])) {
            return $json['dados'][$campo];
        }

        return $json[$campo] ?? null;
    }

    private function textoOuNull(NotaFlowsResposta $resposta, string $campo): ?string
    {
        $valor = $this->valor($resposta, $campo);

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
