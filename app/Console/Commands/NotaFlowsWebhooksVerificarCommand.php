<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\VerificarWebhooksNotaFlowsAction;
use Illuminate\Console\Command;

/**
 * Verificação diária dos webhooks dos vínculos (T6.3, D3).
 */
class NotaFlowsWebhooksVerificarCommand extends Command
{
    protected $signature = 'notaflows:webhooks:verificar {--limite=100 : Máximo de vínculos verificados}';

    protected $description = 'Verifica os webhooks dos vínculos Ativo e enfileira recriação quando ausentes.';

    public function handle(VerificarWebhooksNotaFlowsAction $action): int
    {
        $limiteBruto = $this->option('limite');
        $limite = is_numeric($limiteBruto) ? (int) $limiteBruto : 100;

        $resultado = $action->execute($limite > 0 ? $limite : 100);

        $this->line(sprintf(
            'verificados: %d, recriados: %d, despachados: %d',
            $resultado['verificados'],
            $resultado['recriados'],
            $resultado['despachados'],
        ));

        return self::SUCCESS;
    }
}
