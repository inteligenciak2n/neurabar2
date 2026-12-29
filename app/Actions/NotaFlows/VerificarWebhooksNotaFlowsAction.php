<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsWebhooksApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Verificação diária dos webhooks dos vínculos Ativo (T6.3, D3).
 *
 * Nunca reativa webhook remoto: ausente/desativado vira `recriar` e o job
 * recria com URL do próprio vínculo e nova Idempotency-Key.
 */
final class VerificarWebhooksNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsWebhooksApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{verificados: int, recriados: int, despachados: int}
     */
    public function execute(int $limite = 100): array
    {
        $limite = max(1, $limite);

        $vinculos = NotaFlowsOrganizacao::query()
            ->where('estado', NotaFlowsVinculoEstado::Ativo->value)
            ->orderByRaw('webhook_verificado_em asc nulls first')
            ->orderBy('id')
            ->limit($limite)
            ->get();

        $verificados = 0;
        $recriados = 0;
        $despachados = 0;

        foreach ($vinculos as $vinculo) {
            $lock = Cache::lock('notaflows:webhook:'.$vinculo->id, 60);

            if (! $lock->get()) {
                continue;
            }

            try {
                $atual = NotaFlowsOrganizacao::query()->find($vinculo->id);

                if ($atual === null || $atual->estado !== NotaFlowsVinculoEstado::Ativo) {
                    continue;
                }

                $estado = $atual->webhook_estado ?? NotaFlowsWebhookEstado::Ausente;

                if ($estado === NotaFlowsWebhookEstado::Ativo) {
                    $venue = Venue::query()->find($atual->venue_id);

                    if ($venue === null) {
                        continue;
                    }

                    try {
                        $principal = $this->resolver->principalDoVenue($venue);
                        $webhooks = $this->api->listar($principal);
                    } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                        Log::warning('notaflows.webhook.verificacao_falhou', [
                            'vinculo_id' => (string) $atual->id,
                            'codigo' => $e instanceof NotaFlowsException
                                ? ($e->codigo() ?? 'erro_desconhecido')
                                : $e->codigo(),
                        ]);

                        continue;
                    }

                    $verificados++;

                    $remotoAtivo = false;

                    foreach ($webhooks as $webhook) {
                        if ($webhook['referencia'] === $atual->webhook_referencia && $webhook['estado'] === 'ativo') {
                            $remotoAtivo = true;
                            break;
                        }
                    }

                    if (! $remotoAtivo) {
                        $atual->forceFill([
                            'webhook_estado' => NotaFlowsWebhookEstado::Recriar,
                            'webhook_verificado_em' => now(),
                        ])->save();
                        RegistrarWebhookNotaFlowsJob::dispatch((string) $atual->id);
                        $recriados++;
                        $despachados++;

                        continue;
                    }

                    $atual->forceFill(['webhook_verificado_em' => now()])->save();

                    continue;
                }

                if (in_array($estado, [
                    NotaFlowsWebhookEstado::Ausente,
                    NotaFlowsWebhookEstado::Recriar,
                    NotaFlowsWebhookEstado::Falhou,
                    NotaFlowsWebhookEstado::BloqueadoAllowlist,
                ], true)) {
                    RegistrarWebhookNotaFlowsJob::dispatch((string) $atual->id);
                    $despachados++;
                }
            } finally {
                $lock->release();
            }
        }

        return [
            'verificados' => $verificados,
            'recriados' => $recriados,
            'despachados' => $despachados,
        ];
    }
}
