<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\VerificarWebhooksNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Verificação diária: remoto desativado vira recriar, nunca reativa (T6.3, D3).
 *
 * Referência do plano: VerificarWebhooksNotaFlowsActionTest.
 */
class VerificarWebhooksNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
            'notaflows.retry_tentativas' => 1,
            'notaflows.webhook.base_url' => 'https://neurabar.test',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): VerificarWebhooksNotaFlowsAction
    {
        return $this->app->make(VerificarWebhooksNotaFlowsAction::class);
    }

    private function criarVinculo(string $segredo = 'SEGREDO-WEBHOOK-XYZ'): NotaFlowsOrganizacao
    {
        $venue = Venue::factory()->create(['active' => true]);

        return NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo($segredo)->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
        ]);
    }

    public function test_remoto_desativado_vira_recriar_e_nunca_reativa(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();

        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $vinculo->webhook_referencia,
                'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/'.$vinculo->id,
                'estado' => 'desativado',
            ]],
        ]));

        $resultado = $this->action()->execute();

        $this->assertSame(['verificados' => 1, 'recriados' => 1, 'despachados' => 1], $resultado);
        $atual = $vinculo->fresh();
        $this->assertSame(NotaFlowsWebhookEstado::Recriar, $atual->webhook_estado);
        $this->assertNotNull($atual->webhook_verificado_em);

        Queue::assertPushed(RegistrarWebhookNotaFlowsJob::class, fn ($job) => $job->vinculoId === $vinculo->id);

        foreach ($this->fake->requisicoes() as $requisicao) {
            $this->assertStringNotContainsString('reativar', $requisicao['caminho']);
        }

        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('GET', $this->fake->requisicoes()[0]['metodo']);
        $this->assertSame('/v1/webhooks', $this->fake->requisicoes()[0]['caminho']);
    }

    public function test_remoto_ativo_mantem_estado_e_atualiza_verificado_em(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();

        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $vinculo->webhook_referencia,
                'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/'.$vinculo->id,
                'estado' => 'ativo',
            ]],
        ]));

        $resultado = $this->action()->execute();

        $this->assertSame(1, $resultado['verificados']);
        $this->assertSame(0, $resultado['recriados']);
        $this->assertSame(0, $resultado['despachados']);
        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $vinculo->fresh()->webhook_estado);
        $this->assertNotNull($vinculo->fresh()->webhook_verificado_em);
        Queue::assertNotPushed(RegistrarWebhookNotaFlowsJob::class);
    }

    public function test_remoto_ausente_vira_recriar(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();

        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, ['dados' => []]));

        $resultado = $this->action()->execute();

        $this->assertSame(1, $resultado['recriados']);
        $this->assertSame(NotaFlowsWebhookEstado::Recriar, $vinculo->fresh()->webhook_estado);
        Queue::assertPushed(RegistrarWebhookNotaFlowsJob::class);
    }

    public function test_vinculos_sem_webhook_despacham_registro(): void
    {
        Queue::fake();
        $ausente = $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::Ausente);
        $falhou = $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::Falhou);
        $bloqueado = $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::BloqueadoAllowlist);
        $recriar = $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::Recriar);

        $resultado = $this->action()->execute();

        $this->assertSame(0, $resultado['verificados']);
        $this->assertSame(4, $resultado['despachados']);
        $this->assertSame([], $this->fake->requisicoes());

        foreach ([$ausente, $falhou, $bloqueado, $recriar] as $vinculo) {
            Queue::assertPushed(RegistrarWebhookNotaFlowsJob::class, fn ($job) => $job->vinculoId === $vinculo->id);
        }
    }

    public function test_erro_transitorio_nao_interrompe_os_demais(): void
    {
        Queue::fake();
        $comErro = $this->criarVinculo();
        $ok = $this->criarVinculo();

        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));
        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $ok->webhook_referencia,
                'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/'.$ok->id,
                'estado' => 'ativo',
            ]],
        ]));

        $resultado = $this->action()->execute();

        $this->assertSame(1, $resultado['verificados']);
        $this->assertNull($comErro->fresh()->webhook_verificado_em);
        $this->assertNotNull($ok->fresh()->webhook_verificado_em);
    }

    public function test_respeita_limite(): void
    {
        Queue::fake();
        $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::Ausente);
        $this->criarVinculoOvindoDe(NotaFlowsWebhookEstado::Ausente);

        $resultado = $this->action()->execute(1);

        $this->assertSame(1, $resultado['despachados']);
    }

    private function criarVinculoOvindoDe(NotaFlowsWebhookEstado $estado): NotaFlowsOrganizacao
    {
        $venue = Venue::factory()->create(['active' => true]);

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ]);

        $vinculo->forceFill(['webhook_estado' => $estado])->save();

        return $vinculo->refresh();
    }
}
