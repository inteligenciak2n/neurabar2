<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsWebhookEstado;
use App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Comando de verificação dos webhooks (T6.3, D3).
 *
 * Referência do plano: NotaFlowsWebhooksVerificarCommandTest.
 */
class NotaFlowsWebhooksVerificarCommandTest extends TestCase
{
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.webhook.base_url' => 'https://neurabar.test',
        ]);

        $this->app->instance(NotaFlowsContract::class, new FakeNotaFlowsClient);
    }

    public function test_comando_respeita_limite(): void
    {
        foreach ([1, 2] as $indice) {
            $venue = Venue::factory()->create(['active' => true]);
            $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create([
                'venue_id' => $venue->id,
                'organizacao_uuid' => (string) Str::uuid(),
                'credencial_client_id' => (string) Str::uuid(),
                'credencial_secret' => 'SEGREDO-'.$indice,
            ]);
            $vinculo->forceFill(['webhook_estado' => NotaFlowsWebhookEstado::Ausente])->save();
        }

        $exit = Artisan::call('notaflows:webhooks:verificar', ['--limite' => 1]);

        $this->assertSame(0, $exit);
        Queue::assertPushed(RegistrarWebhookNotaFlowsJob::class, 1);
    }
}
