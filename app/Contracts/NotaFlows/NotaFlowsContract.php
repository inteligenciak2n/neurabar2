<?php

namespace App\Contracts\NotaFlows;

use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;

interface NotaFlowsContract
{
    /**
     * GET /v1/status (público, sem autenticação).
     *
     * @return array<string, mixed>
     */
    public function status(): array;

    /**
     * GET /v1/revendedor/organizacoes com o principal revendedor.
     *
     * @return array<string, mixed>
     */
    public function listarOrganizacoesDoRevendedor(): array;

    /**
     * Envia uma requisição para a API /api/v1 sob o principal informado.
     *
     * @param  array<string, mixed>  $corpo
     * @param  array<string, mixed>  $consulta
     * @param  array<int, array{name: string, contents: mixed, filename?: string}>  $multipart
     */
    public function enviar(
        NotaFlowsPrincipal $principal,
        string $metodo,
        string $caminho,
        array $corpo = [],
        ?string $chaveIdempotencia = null,
        array $consulta = [],
        array $multipart = [],
    ): NotaFlowsResposta;
}
