<?php

namespace App\Jobs\NotaFlows;

use App\Actions\NotaFlows\RegistrarWebhookNotaFlowsAction;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job de registro/recriação do webhook do vínculo (T6.3, D3).
 */
class RegistrarWebhookNotaFlowsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $vinculoId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900, 1800];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('webhook:'.$this->vinculoId))->releaseAfter(60)->expireAfter(300),
        ];
    }

    public function handle(RegistrarWebhookNotaFlowsAction $action): void
    {
        $vinculo = NotaFlowsOrganizacao::query()->find($this->vinculoId);

        if ($vinculo === null) {
            return;
        }

        $action->execute($vinculo);
    }

    public function failed(Throwable $exception): void
    {
        $vinculo = NotaFlowsOrganizacao::query()->find($this->vinculoId);

        $codigo = 'erro_desconhecido';

        if ($exception instanceof NotaFlowsException) {
            $codigo = $exception->codigo() ?? 'erro_desconhecido';
        } elseif ($exception instanceof NotaFlowsProvisionamentoException) {
            $codigo = $exception->codigo();
        }

        if ($vinculo !== null) {
            $vinculo->forceFill([
                'webhook_estado' => NotaFlowsWebhookEstado::Falhou,
                'webhook_ultimo_erro_codigo' => mb_substr($codigo, 0, 64),
            ])->save();
        }

        Log::error('notaflows.webhook.registro_falhou', [
            'vinculo_id' => $this->vinculoId,
            'codigo' => $codigo,
        ]);
    }
}
