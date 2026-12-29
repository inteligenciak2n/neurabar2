<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use RuntimeException;

/**
 * Driver fake do contrato NotaFlows para local/testing.
 *
 * Estado só nas propriedades da instância (o binding é `bind`, não singleton).
 * Aplica as mesmas validações locais do real via NotaFlowsValidadorRequisicao;
 * nunca devolve sucesso sem resposta programada; simula replay idempotente.
 */
final class FakeNotaFlowsClient implements NotaFlowsContract
{
    /**
     * @var array<string, list<NotaFlowsResposta|NotaFlowsException>>
     */
    private array $respostas = [];

    /**
     * @var list<array{principal: string, metodo: string, caminho: string, corpo: array<string, mixed>, chaveIdempotencia: ?string, consulta: array<string, mixed>, multipart: bool}>
     */
    private array $requisicoes = [];

    /**
     * @var array<string, array{corpo: array<string, mixed>, resposta: NotaFlowsResposta}>
     */
    private array $idempotencia = [];

    /**
     * @var array<string, list<NotaFlowsArquivo|NotaFlowsException>>
     */
    private array $arquivos = [];

    /**
     * Últimas partes multipart recebidas (fora de `requisicoes()` para nunca
     * expor conteúdo sensível em serialização de rastreio).
     *
     * @var list<array{name: string, contents: mixed, filename?: string}>
     */
    private array $multipartRecebido = [];

    public function responder(string $metodo, string $caminho, NotaFlowsResposta|NotaFlowsException $resultado): self
    {
        $this->respostas[$this->chaveResposta($metodo, $caminho)][] = $resultado;

        return $this;
    }

    public function responderArquivo(string $caminho, NotaFlowsArquivo|NotaFlowsException $resultado): self
    {
        $this->arquivos[$caminho][] = $resultado;

        return $this;
    }

    public function baixar(
        NotaFlowsPrincipal $principal,
        string $caminho,
        array $tiposAceitos,
        int $maxBytes,
    ): NotaFlowsArquivo {
        NotaFlowsValidadorRequisicao::validar('GET', $caminho);

        $this->registrarRequisicao($principal->rotulo(), 'GET', $caminho, [], null, [], false);

        $resultado = ! empty($this->arquivos[$caminho])
            ? array_shift($this->arquivos[$caminho])
            : null;

        if ($resultado === null) {
            throw new NotaFlowsException(
                sprintf('FakeNotaFlows: nenhum arquivo programado para GET %s.', $caminho),
                null,
                'fake_sem_resposta',
                'fake_sem_resposta',
            );
        }

        if ($resultado instanceof NotaFlowsException) {
            throw $resultado;
        }

        $tipos = array_values(array_map(
            static fn ($tipo): string => strtolower(trim((string) $tipo)),
            $tiposAceitos,
        ));
        $contentType = strtolower(trim(explode(';', $resultado->contentType)[0] ?? ''));

        if ($tipos !== [] && ! in_array($contentType, $tipos, true)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows documento_resposta_invalida: Content-Type inesperado.',
                200,
                'documento_resposta_invalida',
                'documento_resposta_invalida',
            );
        }

        if (strlen($resultado->conteudo) > $maxBytes) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows documento_resposta_invalida: documento excede o limite de tamanho.',
                200,
                'documento_resposta_invalida',
                'documento_resposta_invalida',
            );
        }

        return new NotaFlowsArquivo($resultado->conteudo, $contentType);
    }

    public function status(): array
    {
        return $this->entregaComPadrao('GET', '/v1/status', ['status' => 'operacional']);
    }

    public function listarOrganizacoesDoRevendedor(): array
    {
        return $this->entregaComPadrao(
            'GET',
            '/v1/revendedor/organizacoes',
            ['dados' => []],
            NotaFlowsPrincipal::revendedor(),
        );
    }

    public function enviar(
        NotaFlowsPrincipal $principal,
        string $metodo,
        string $caminho,
        array $corpo = [],
        ?string $chaveIdempotencia = null,
        array $consulta = [],
        array $multipart = [],
    ): NotaFlowsResposta {
        NotaFlowsValidadorRequisicao::validar($metodo, $caminho, $corpo, $chaveIdempotencia, $multipart);

        $metodo = strtoupper($metodo);

        if ($multipart !== []) {
            $this->multipartRecebido = $multipart;
        }

        $this->registrarRequisicao(
            $principal->rotulo(),
            $metodo,
            $caminho,
            $corpo,
            $chaveIdempotencia,
            $consulta,
            $multipart !== [],
        );

        $chaveIdempotenciaInterna = $chaveIdempotencia === null
            ? null
            : $principal->chaveCache().'|'.$chaveIdempotencia;

        if ($chaveIdempotenciaInterna !== null && isset($this->idempotencia[$chaveIdempotenciaInterna])) {
            $gravada = $this->idempotencia[$chaveIdempotenciaInterna];

            if ($gravada['corpo'] != $corpo) {
                throw new NotaFlowsConflitoException(
                    'NotaFlows 409 chave_idempotencia_reutilizada: mesma Idempotency-Key com corpo diferente.',
                    409,
                    'chave_idempotencia_reutilizada',
                    'chave_idempotencia_reutilizada',
                );
            }

            return new NotaFlowsResposta(
                $gravada['resposta']->status(),
                $gravada['resposta']->json(),
                array_merge($gravada['resposta']->cabecalhos(), ['Idempotent-Replay' => 'true']),
            );
        }

        $chaveResposta = $this->chaveResposta($metodo, $caminho);
        $resultado = ! empty($this->respostas[$chaveResposta])
            ? array_shift($this->respostas[$chaveResposta])
            : null;

        if ($resultado === null) {
            throw new NotaFlowsException(
                sprintf('FakeNotaFlows: nenhuma resposta programada para %s %s.', $metodo, $caminho),
                null,
                'fake_sem_resposta',
                'fake_sem_resposta',
            );
        }

        if ($resultado instanceof NotaFlowsException) {
            throw $resultado;
        }

        if ($chaveIdempotenciaInterna !== null) {
            $this->idempotencia[$chaveIdempotenciaInterna] = [
                'corpo' => $corpo,
                'resposta' => $resultado,
            ];
        }

        return $resultado;
    }

    /**
     * @return list<array{principal: string, metodo: string, caminho: string, corpo: array<string, mixed>, chaveIdempotencia: ?string, consulta: array<string, mixed>, multipart: bool}>
     */
    public function requisicoes(): array
    {
        return $this->requisicoes;
    }

    /**
     * @return list<array{name: string, contents: mixed, filename?: string}>
     */
    public function multipartRecebido(): array
    {
        return $this->multipartRecebido;
    }

    public function afirmarEnviado(string $metodo, string $caminho): void
    {
        $metodo = strtoupper($metodo);

        foreach ($this->requisicoes as $requisicao) {
            if ($requisicao['metodo'] === $metodo && $requisicao['caminho'] === $caminho) {
                return;
            }
        }

        throw new RuntimeException(sprintf(
            'FakeNotaFlows: nenhuma requisição registrada para %s %s.',
            $metodo,
            $caminho,
        ));
    }

    /**
     * @param  array<string, mixed>  $padrao
     * @return array<string, mixed>
     */
    private function entregaComPadrao(
        string $metodo,
        string $caminho,
        array $padrao,
        ?NotaFlowsPrincipal $principal = null,
    ): array {
        $this->registrarRequisicao($principal?->rotulo() ?? 'publico', $metodo, $caminho, [], null, [], false);

        $chaveResposta = $this->chaveResposta($metodo, $caminho);
        $resultado = ! empty($this->respostas[$chaveResposta])
            ? array_shift($this->respostas[$chaveResposta])
            : null;

        if ($resultado === null) {
            return $padrao;
        }

        if ($resultado instanceof NotaFlowsException) {
            throw $resultado;
        }

        return $resultado->json();
    }

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<string, mixed>  $consulta
     */
    private function registrarRequisicao(
        string $principal,
        string $metodo,
        string $caminho,
        array $corpo,
        ?string $chaveIdempotencia,
        array $consulta,
        bool $multipart,
    ): void {
        $this->requisicoes[] = [
            'principal' => $principal,
            'metodo' => strtoupper($metodo),
            'caminho' => $caminho,
            'corpo' => $corpo,
            'chaveIdempotencia' => $chaveIdempotencia,
            'consulta' => $consulta,
            'multipart' => $multipart,
        ];
    }

    private function chaveResposta(string $metodo, string $caminho): string
    {
        return strtoupper($metodo).' '.$caminho;
    }
}
