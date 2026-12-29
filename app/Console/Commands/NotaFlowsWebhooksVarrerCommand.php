<?php

namespace App\Console\Commands;

use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\NotaFlowsWebhookEvento;
use Illuminate\Console\Command;

/**
 * Varredor de entregas `recebido` antigas sem tentativa (T6.6, D13).
 */
class NotaFlowsWebhooksVarrerCommand extends Command
{
    protected $signature = 'notaflows:webhooks:varrer';

    protected $description = 'Redespacha eventos de webhook recebidos há mais de 120 s sem processamento.';

    public function handle(): int
    {
        $eventos = NotaFlowsWebhookEvento::query()
            ->where('status', NotaFlowsWebhookEventoStatus::Recebido->value)
            ->where('recebido_em', '<', now()->subSeconds(120))
            ->where('tentativas', 0)
            ->orderBy('recebido_em')
            ->limit(100)
            ->get();

        foreach ($eventos as $evento) {
            ProcessarWebhookNotaFlowsJob::dispatch((string) $evento->id);
        }

        $this->line($eventos->count().' eventos redespachados');

        return self::SUCCESS;
    }
}
