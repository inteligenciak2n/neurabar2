<?php

namespace App\Console\Commands;

use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Services\NotaFlows\NotaFlowsClient;
use Illuminate\Console\Command;

/**
 * Smoke manual da conectividade real com a NotaFlows (gate G1).
 *
 * Usa sempre o driver real (ignora `notaflows.driver`) e credenciais apenas
 * da config (nunca por argumento/CLI). Não roda na suíte nem em CI.
 */
class NotaFlowsSmokeCommand extends Command
{
    protected $signature = 'notaflows:smoke';

    protected $description = 'Smoke real da API NotaFlows: GET /v1/status e GET /v1/revendedor/organizacoes.';

    public function handle(): int
    {
        if (blank(config('notaflows.client_id')) || blank(config('notaflows.client_secret'))) {
            return $this->falhar(new NotaFlowsConfiguracaoException(
                'NotaFlows nao_configurado: defina NOTA_FLOWS_CLIENT_ID_REVENDEDOR e NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR.',
                null,
                'nao_configurado',
                'nao_configurado',
            ));
        }

        try {
            $cliente = $this->laravel->make(NotaFlowsClient::class);

            $status = $cliente->status();
            $valorStatus = is_scalar($status['status'] ?? null) ? (string) $status['status'] : 'desconhecido';

            $organizacoes = $cliente->listarOrganizacoesDoRevendedor();
            $lista = array_key_exists('dados', $organizacoes) ? $organizacoes['dados'] : $organizacoes;
            $contagem = is_array($lista) ? count($lista) : 0;

            $this->line('status: '.$valorStatus);
            $this->line('organizacoes: '.$contagem);

            return self::SUCCESS;
        } catch (NotaFlowsException $e) {
            return $this->falhar($e);
        }
    }

    private function falhar(NotaFlowsException $e): int
    {
        // Mensagens das exceções NotaFlows nunca contêm corpo, token ou secret.
        $this->line($e->getMessage());
        $this->line('status: '.($e->status() ?? '-'));
        $this->line('codigo: '.($e->codigo() ?? '-'));
        $this->line('titulo: '.($e->titulo() ?? '-'));

        return self::FAILURE;
    }
}
