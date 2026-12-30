<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\AmbienteFiscal;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Chamadas das rotas fiscais de configuração sob o principal delegado do venue
 * (fases 3 e 10).
 *
 * Estado zero em memória; valida formato localmente antes de qualquer I/O;
 * nunca inclui corpo, PFX, senha ou CSC em mensagem de exceção.
 */
final class NotaFlowsConfiguracaoFiscalApi
{
    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @param  array<string, mixed>  $corpo
     * @return array{referencia: string, ambiente: ?string, ativo: ?bool, csc_configurado: ?bool, series: list<array{modelo: int, serie: int, ativa: bool}>, replay: bool}
     */
    public function criarEmitente(NotaFlowsPrincipal $principal, string $chave, array $corpo): array
    {
        $this->validarPrincipal($principal);
        $this->validarChave($chave);

        $resposta = $this->cliente->enviar($principal, 'POST', '/v1/emitentes', $corpo, $chave);
        $recurso = $this->recurso($resposta);
        $referencia = $this->referencia($resposta, $recurso);

        $series = [];
        $seriesBrutas = $recurso['series'] ?? [];

        if (! is_array($seriesBrutas)) {
            throw $this->respostaInvalida($resposta, 'emitente com series inválidas.');
        }

        foreach ($seriesBrutas as $item) {
            if (! is_array($item)) {
                continue;
            }

            $series[] = [
                'modelo' => (int) ($item['modelo'] ?? 0),
                'serie' => (int) ($item['serie'] ?? 0),
                'ativa' => (bool) ($item['ativa'] ?? false),
            ];
        }

        $ativo = $recurso['ativo'] ?? null;
        $cscConfigurado = $recurso['csc_configurado'] ?? null;

        return [
            'referencia' => $referencia,
            'ambiente' => $this->textoOuNull($recurso, 'ambiente'),
            'ativo' => is_bool($ativo) ? $ativo : null,
            'csc_configurado' => is_bool($cscConfigurado) ? $cscConfigurado : null,
            'series' => $series,
            'replay' => $resposta->ehReplayIdempotente(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarEmitentes(NotaFlowsPrincipal $principal): array
    {
        $this->validarPrincipal($principal);

        return $this->listarDados(
            $this->cliente->enviar($principal, 'GET', '/v1/emitentes'),
            'listagem de emitentes',
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarSeries(NotaFlowsPrincipal $principal, string $emitenteReferencia): array
    {
        $this->validarPrincipal($principal);
        $this->validarUuid($emitenteReferencia, 'emitenteReferencia');

        return $this->listarDados(
            $this->cliente->enviar($principal, 'GET', sprintf('/v1/emitentes/%s/series', $emitenteReferencia)),
            'listagem de séries',
        );
    }

    /**
     * @return array{replay: bool}
     */
    public function criarSerie(
        NotaFlowsPrincipal $principal,
        string $emitenteReferencia,
        string $chave,
        int $modelo,
        int $serie,
        int $ultimoNumero,
    ): array {
        $this->validarPrincipal($principal);
        $this->validarUuid($emitenteReferencia, 'emitenteReferencia');
        $this->validarChave($chave);

        if ($modelo !== 65) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows modelo_nao_suportado: apenas o modelo 65 (NFC-e) é suportado nesta fase.',
                null,
                'modelo_nao_suportado',
                'modelo_nao_suportado',
            );
        }

        $resposta = $this->cliente->enviar(
            $principal,
            'POST',
            sprintf('/v1/emitentes/%s/series', $emitenteReferencia),
            [
                'modelo' => $modelo,
                'serie' => $serie,
                'ultimo_numero' => $ultimoNumero,
            ],
            $chave,
        );

        return ['replay' => $resposta->ehReplayIdempotente()];
    }

    /**
     * @return array{referencia: string, titular_cnpj: ?string, valido_ate: ?string, estado: ?string, replay: bool}
     */
    public function enviarCertificado(
        NotaFlowsPrincipal $principal,
        string $chave,
        string $conteudoPfx,
        string $senha,
    ): array {
        $this->validarPrincipal($principal);
        $this->validarChave($chave);

        $resposta = $this->cliente->enviar(
            $principal,
            'POST',
            '/v1/certificados',
            [],
            $chave,
            [],
            [
                ['name' => 'arquivo', 'contents' => $conteudoPfx, 'filename' => 'certificado.pfx'],
                ['name' => 'senha', 'contents' => $senha],
            ],
        );

        $recurso = $this->recurso($resposta);
        $referencia = $this->referencia($resposta, $recurso);

        return [
            'referencia' => $referencia,
            'titular_cnpj' => $this->textoOuNull($recurso, 'titular_cnpj'),
            'valido_ate' => $this->textoOuNull($recurso, 'valido_ate'),
            'estado' => $this->textoOuNull($recurso, 'estado'),
            'replay' => $resposta->ehReplayIdempotente(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarCertificados(NotaFlowsPrincipal $principal): array
    {
        $this->validarPrincipal($principal);

        return $this->listarDados(
            $this->cliente->enviar($principal, 'GET', '/v1/certificados'),
            'listagem de certificados',
        );
    }

    /**
     * Dispara o teste do certificado ativo contra a SEFAZ de homologação (T10.1).
     *
     * Sem `Idempotency-Key`: a rota não a exige e o cliente não repete
     * automaticamente (retry manual na UI, D5).
     *
     * @return array{disponivel: ?bool, codigo_status: ?int, testado_em: ?string}
     */
    public function testarCertificado(NotaFlowsPrincipal $principal, string $certificadoReferencia): array
    {
        $this->validarPrincipal($principal);
        $this->validarUuid($certificadoReferencia, 'certificadoReferencia');

        $resposta = $this->cliente->enviar(
            $principal,
            'POST',
            sprintf('/v1/certificados/%s/testar', $certificadoReferencia),
            [],
        );

        $json = $resposta->json();
        $dados = $json['dados'] ?? null;

        if (! is_array($dados)) {
            throw $this->respostaInvalida($resposta, 'teste de certificado sem dados.');
        }

        $disponivel = $dados['disponivel'] ?? null;
        $codigoStatus = $dados['codigo_status'] ?? null;

        return [
            'disponivel' => is_bool($disponivel) ? $disponivel : null,
            'codigo_status' => is_int($codigoStatus)
                ? $codigoStatus
                : (is_numeric($codigoStatus) ? (int) $codigoStatus : null),
            'testado_em' => $this->textoOuNull($dados, 'testado_em'),
        ];
    }

    /**
     * Alterna somente o campo `ambiente` do emitente (T10.1, allow-list de um campo).
     *
     * @return array{referencia: string, ambiente: ?string, ativo: ?bool, csc_configurado: ?bool}
     */
    public function atualizarAmbienteEmitente(
        NotaFlowsPrincipal $principal,
        string $emitenteReferencia,
        AmbienteFiscal $ambiente,
    ): array {
        $this->validarPrincipal($principal);
        $this->validarUuid($emitenteReferencia, 'emitenteReferencia');

        $resposta = $this->cliente->enviar(
            $principal,
            'PATCH',
            sprintf('/v1/emitentes/%s', $emitenteReferencia),
            ['ambiente' => $ambiente->value],
        );

        $recurso = $this->recurso($resposta);
        $referencia = $this->referencia($resposta, $recurso);

        if (strtolower($referencia) !== strtolower($emitenteReferencia)) {
            throw $this->respostaInvalida($resposta, 'PATCH emitente devolveu referência divergente.');
        }

        $ativo = $recurso['ativo'] ?? null;
        $cscConfigurado = $recurso['csc_configurado'] ?? null;

        return [
            'referencia' => $referencia,
            'ambiente' => $this->textoOuNull($recurso, 'ambiente'),
            'ativo' => is_bool($ativo) ? $ativo : null,
            'csc_configurado' => is_bool($cscConfigurado) ? $cscConfigurado : null,
        ];
    }

    public function definirCsc(
        NotaFlowsPrincipal $principal,
        string $emitenteReferencia,
        string $id,
        string $codigo,
    ): void {
        $this->validarPrincipal($principal);
        $this->validarUuid($emitenteReferencia, 'emitenteReferencia');

        $resposta = $this->cliente->enviar(
            $principal,
            'PUT',
            sprintf('/v1/emitentes/%s/csc', $emitenteReferencia),
            ['id' => $id, 'codigo' => $codigo],
        );

        if ($resposta->status() !== 204) {
            throw $this->respostaInvalida($resposta, 'PUT csc deve responder 204.');
        }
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
     */
    private function referencia(NotaFlowsResposta $resposta, array $recurso): string
    {
        $referencia = $recurso['referencia'] ?? null;

        if (! is_string($referencia) || ! Str::isUuid($referencia)) {
            throw $this->respostaInvalida($resposta, 'recurso sem referencia UUID válida.');
        }

        return $referencia;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listarDados(NotaFlowsResposta $resposta, string $contexto): array
    {
        $json = $resposta->json();
        $dados = $json['dados'] ?? null;

        if (! is_array($dados)) {
            throw $this->respostaInvalida($resposta, $contexto.' sem dados.');
        }

        return array_values(array_filter($dados, static fn ($item): bool => is_array($item)));
    }

    /**
     * @param  array<string, mixed>  $recurso
     */
    private function textoOuNull(array $recurso, string $campo): ?string
    {
        $valor = $recurso[$campo] ?? null;

        return is_string($valor) && trim($valor) !== '' ? $valor : null;
    }

    private function validarPrincipal(NotaFlowsPrincipal $principal): void
    {
        if ($principal->tipo() !== NotaFlowsPrincipalTipo::Delegado) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows principal_invalido: a configuração fiscal exige credencial delegada do venue.',
                null,
                'principal_invalido',
                'principal_invalido',
            );
        }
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

    private function validarChave(string $chave): void
    {
        if (preg_match(NotaFlowsValidadorRequisicao::FORMATO_CHAVE_IDEMPOTENCIA, $chave) !== 1) {
            throw new NotaFlowsRequisicaoInvalidaException(
                'NotaFlows chave_idempotencia_invalida: Idempotency-Key fora do formato ^[A-Za-z0-9._:-]{8,128}$.',
                null,
                'chave_idempotencia_invalida',
                'chave_idempotencia_invalida',
            );
        }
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
