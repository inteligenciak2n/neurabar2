<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsWebhookEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Jobs\NotaFlows\RegistrarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Job de registro de webhook: despacho pós-lock do vínculo e failed() sem segredo (T6.3).
 *
 * Referência do plano: RegistrarWebhookNotaFlowsJobTest.
 */
class RegistrarWebhookNotaFlowsJobTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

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

    public function test_provisionar_despacha_registro_apos_liberar_lock(): void
    {
        Queue::fake();

        $venue = Venue::factory()->create([
            'name' => 'Bar Webhook',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Dono Webhook',
            'email' => 'owner-'.Str::lower(Str::random(8)).'@example.com',
        ]);
        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'uuid' => $organizacaoUuid,
            'estado' => 'ativa',
        ]));
        $this->fake->responder('POST', '/v1/organizacoes/'.$organizacaoUuid.'/credenciais', new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => 'SEGREDO-CRED-XYZ'],
        ]));

        $vinculo = $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class)->execute($venue);

        $this->assertSame('ativo', $vinculo->estado->value);
        Queue::assertPushed(RegistrarWebhookNotaFlowsJob::class, 1);

        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $this->assertTrue($lock->get(), 'Lock do vínculo deveria estar livre após o despacho.');
        $lock->release();
    }

    public function test_failed_marca_falhou_sem_vazar_segredo(): void
    {
        $segredo = 'SEGREDO-WEBHOOK-NAO-VAZA-XYZ';

        $venue = Venue::factory()->create();
        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo($segredo)->create([
            'venue_id' => $venue->id,
        ]);

        Log::spy();

        $job = new RegistrarWebhookNotaFlowsJob((string) $vinculo->id);
        $job->failed(new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        $atual = $vinculo->fresh();
        $this->assertSame(NotaFlowsWebhookEstado::Falhou, $atual->webhook_estado);
        $this->assertSame('servico_indisponivel', $atual->webhook_ultimo_erro_codigo);
        $this->assertSame($segredo, $atual->webhook_segredo);

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $mensagem, array $contexto) use ($segredo): bool {
                $this->assertSame('notaflows.webhook.registro_falhou', $mensagem);
                $this->assertStringNotContainsString($segredo, (string) json_encode($contexto));
                $this->assertSame('servico_indisponivel', $contexto['codigo'] ?? null);

                return true;
            })
            ->once();
    }
}
