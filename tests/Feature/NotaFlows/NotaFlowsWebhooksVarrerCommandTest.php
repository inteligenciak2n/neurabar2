<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\NotaFlowsWebhookEvento;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Varredor de eventos recebidos sem processamento (T6.6, D13).
 *
 * Referência do plano: NotaFlowsWebhooksVarrerCommandTest.
 */
class NotaFlowsWebhooksVarrerCommandTest extends TestCase
{
    use RefreshAllDatabases;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarEvento(array $overrides = []): NotaFlowsWebhookEvento
    {
        $evento = new NotaFlowsWebhookEvento;
        $evento->forceFill(array_merge([
            'origem_tipo' => 'vinculo',
            'origem_id' => (string) Str::uuid(),
            'evento' => 'nota.autorizada',
            'referencia' => (string) Str::uuid(),
            'dedup_hash' => hash('sha256', (string) Str::uuid()),
            'status' => NotaFlowsWebhookEventoStatus::Recebido,
            'tentativas' => 0,
            'recebido_em' => now()->subMinutes(5),
        ], $overrides));
        $evento->save();

        return $evento->refresh();
    }

    public function test_reprocessa_recebido_antigo(): void
    {
        Queue::fake();

        $antigo = $this->criarEvento(['recebido_em' => now()->subSeconds(121)]);
        $recente = $this->criarEvento(['recebido_em' => now()->subSeconds(60)]);
        $jaTentado = $this->criarEvento(['recebido_em' => now()->subMinutes(10), 'tentativas' => 1]);
        $falhou = $this->criarEvento([
            'recebido_em' => now()->subMinutes(10),
            'status' => NotaFlowsWebhookEventoStatus::Falhou,
        ]);

        $exit = Artisan::call('notaflows:webhooks:varrer');

        $this->assertSame(0, $exit);

        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, 1);
        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, fn ($job) => $job->eventoId === (string) $antigo->id);
        Queue::assertNotPushed(ProcessarWebhookNotaFlowsJob::class, fn ($job) => in_array($job->eventoId, [
            (string) $recente->id,
            (string) $jaTentado->id,
            (string) $falhou->id,
        ], true));
    }
}
