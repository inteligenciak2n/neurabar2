<?php

namespace App\Services\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use Illuminate\Support\Str;

/**
 * Consulta autoritativa e download de XML/PDF de NFC-e (T6.1, D5, D6).
 *
 * Sem estado em memória; a verdade do estado vem sempre de `GET /v1/nfce/{ref}`.
 */
final class NotaFlowsNotasApi
{
    public function __construct(private readonly NotaFlowsContract $cliente) {}

    /**
     * @return array{referencia: string, estado: string, ambiente: ?string, chave_acesso: ?string, numero: ?int, protocolo: ?string, codigo_status: ?int, motivo: ?string, autorizada_em: ?string, cancelada_em: ?string, documento_xml: bool, documento_pdf: bool}
     */
    public function consultar(NotaFlowsPrincipal $principal, string $referencia): array
    {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);

        $resposta = $this->cliente->enviar(
            $principal,
            'GET',
            sprintf('/v1/nfce/%s', $referencia),
        );

        $json = $resposta->json();
        $recurso = $this->recurso($json);

        $referenciaRetorno = $recurso['referencia'] ?? $json['referencia'] ?? null;

        if (! is_string($referenciaRetorno) || strtolower($referenciaRetorno) !== strtolower($referencia)) {
            throw new NotaFlowsProtocoloException(
                'NotaFlows referencia_divergente: resposta de consulta trouxe outra referência.',
                $resposta->status(),
                'referencia_divergente',
                'referencia_divergente',
            );
        }

        $estado = $recurso['estado'] ?? null;

        if (! is_string($estado) || trim($estado) === '') {
            throw new NotaFlowsProtocoloException(
                'NotaFlows resposta_sem_estado: resposta de consulta sem estado.',
                $resposta->status(),
                'resposta_sem_estado',
                'resposta_sem_estado',
            );
        }

        $documentos = $recurso['documentos'] ?? null;
        $documentos = is_array($documentos) ? $documentos : [];

        return [
            'referencia' => $referenciaRetorno,
            'estado' => $estado,
            'ambiente' => $this->textoOuNull($recurso, 'ambiente'),
            'chave_acesso' => $this->textoOuNull($recurso, 'chave_acesso'),
            'numero' => $this->inteiroOuNull($recurso, 'numero'),
            'protocolo' => $this->textoOuNull($recurso, 'protocolo'),
            'codigo_status' => $this->inteiroOuNull($recurso, 'codigo_status'),
            'motivo' => $this->textoOuNull($recurso, 'motivo'),
            'autorizada_em' => $this->textoOuNull($recurso, 'autorizada_em'),
            'cancelada_em' => $this->textoOuNull($recurso, 'cancelada_em'),
            'documento_xml' => ($documentos['xml'] ?? false) === true,
            'documento_pdf' => ($documentos['pdf'] ?? false) === true,
        ];
    }

    public function baixarXml(NotaFlowsPrincipal $principal, string $referencia): NotaFlowsArquivo
    {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);

        return $this->cliente->baixar(
            $principal,
            sprintf('/v1/nfce/%s/xml', $referencia),
            ['application/xml', 'text/xml'],
            (int) config('notaflows.documentos.max_bytes', 5242880),
        );
    }

    public function baixarPdf(NotaFlowsPrincipal $principal, string $referencia): NotaFlowsArquivo
    {
        $this->validarPrincipal($principal);
        $this->validarReferencia($referencia);

        return $this->cliente->baixar(
            $principal,
            sprintf('/v1/nfce/%s/pdf', $referencia),
            ['application/pdf'],
            (int) config('notaflows.documentos.max_bytes', 5242880),
        );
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

    /**
     * @param  array<string, mixed>  $recurso
     */
    private function textoOuNull(array $recurso, string $campo): ?string
    {
        $valor = $recurso[$campo] ?? null;

        return is_string($valor) && trim($valor) !== '' ? $valor : null;
    }

    /**
     * @param  array<string, mixed>  $recurso
     */
    private function inteiroOuNull(array $recurso, string $campo): ?int
    {
        $valor = $recurso[$campo] ?? null;

        if (is_int($valor)) {
            return $valor;
        }

        if (is_numeric($valor)) {
            return (int) $valor;
        }

        return null;
    }
}
