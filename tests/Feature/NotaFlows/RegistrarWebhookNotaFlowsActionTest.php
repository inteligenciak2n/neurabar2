<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\RegistrarWebhookNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Registro idempotente e recuperação por recriação do webhook (T6.3, D1-D4).
 *
 * Referência do plano: RegistrarWebhookNotaFlowsActionTest.
 */
class RegistrarWebhookNotaFlowsActionTest extends TestCase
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
            'notaflows.webhook.eventos' => [
                'nota.autorizada',
                'nota.rejeitada',
                'nota.denegada',
                'nota.cancelada',
                'nota.erro',
                'nota.em_contingencia',
                'certificado.vencendo',
            ],
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): RegistrarWebhookNotaFlowsAction
    {
        return $this->app->make(RegistrarWebhookNotaFlowsAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarVinculo(array $overrides = []): NotaFlowsOrganizacao
    {
        $venue = Venue::factory()->create(['active' => true]);

        return NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ], $overrides));
    }

    private function urlVinculo(NotaFlowsOrganizacao $vinculo): string
    {
        return 'https://neurabar.test/api/notaflows/webhooks/vinculos/'.$vinculo->id;
    }

    public function test_registra_201_grava_segredo_criptografado_e_ativo(): void
    {
        $vinculo = $this->criarVinculo();
        $referencia = (string) Str::uuid();
        $segredo = 'SEGREDO-ASSINATURA-WEBHOOK-XYZ';

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referencia, 'url' => $this->urlVinculo($vinculo), 'estado' => 'ativo'],
            'segredo_assinatura' => $segredo,
        ]));

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $resultado->webhook_estado);
        $this->assertSame($referencia, $resultado->webhook_referencia);
        $this->assertSame($segredo, $resultado->webhook_segredo);
        $this->assertNotNull($resultado->webhook_registrado_em);
        $this->assertNull($resultado->webhook_ultimo_erro_codigo);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->value('webhook_segredo');
        $this->assertIsString($cru);
        $this->assertNotSame($segredo, $cru);
        $this->assertSame($segredo, Crypt::decryptString($cru));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/webhooks', $requisicoes[0]['caminho']);
        $this->assertSame('neurabar:webhook:'.$vinculo->id.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame($this->urlVinculo($vinculo), $requisicoes[0]['corpo']['url']);
        $this->assertSame(config('notaflows.webhook.eventos'), $requisicoes[0]['corpo']['eventos']);

        $auditoria = AuditLog::query()->where('action', 'notaflows.webhook_registrado')->firstOrFail();
        $this->assertEquals([
            'webhook_referencia' => $referencia,
            'webhook_tentativa' => 1,
            'webhook_estado' => 'ativo',
        ], $auditoria->after);
        $this->assertStringNotContainsString($segredo, (string) json_encode($auditoria->toArray()));
        $this->assertStringNotContainsString($this->urlVinculo($vinculo), (string) json_encode($auditoria->toArray()));
    }

    public function test_base_url_ausente_falha_sem_chamar_provedor(): void
    {
        config(['notaflows.webhook.base_url' => null]);
        $vinculo = $this->criarVinculo();

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Falhou, $resultado->webhook_estado);
        $this->assertSame('webhook_base_url_ausente', $resultado->webhook_ultimo_erro_codigo);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_vinculo_nao_operavel_nao_registra(): void
    {
        $venue = Venue::factory()->create();
        $vinculo = NotaFlowsOrganizacao::factory()->suspenso()->create([
            'venue_id' => $venue->id,
        ]);

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Ausente, $resultado->webhook_estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_allowlist_bloqueia_e_sinaliza(): void
    {
        $vinculo = $this->criarVinculo();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsValidacaoException(
            'NotaFlows 422 webhook_dominio_nao_permitido.',
            422,
            'webhook_dominio_nao_permitido',
            'Domínio não permitido',
        ));

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::BloqueadoAllowlist, $resultado->webhook_estado);
        $this->assertSame('webhook_dominio_nao_permitido', $resultado->webhook_ultimo_erro_codigo);
        $this->assertNull($resultado->webhook_segredo);
    }

    public function test_replay_sem_segredo_recria_com_nova_chave(): void
    {
        $vinculo = $this->criarVinculo();
        $referenciaReplay = (string) Str::uuid();
        $referenciaNova = (string) Str::uuid();
        $segredoNovo = 'SEGREDO-NOVO-RECRIADO-XYZ';

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(
            200,
            [
                'dados' => ['referencia' => $referenciaReplay, 'estado' => 'ativo'],
                'segredo_disponivel' => false,
            ],
            ['Idempotent-Replay' => 'true'],
        ));
        $this->fake->responder('POST', '/v1/webhooks/'.$referenciaReplay.'/desativar', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referenciaNova, 'estado' => 'ativo'],
            'segredo_assinatura' => $segredoNovo,
        ]));

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $resultado->webhook_estado);
        $this->assertSame($referenciaNova, $resultado->webhook_referencia);
        $this->assertSame($segredoNovo, $resultado->webhook_segredo);
        $this->assertSame(2, $resultado->webhook_tentativa);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);
        $this->assertSame('neurabar:webhook:'.$vinculo->id.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('/v1/webhooks/'.$referenciaReplay.'/desativar', $requisicoes[1]['caminho']);
        $this->assertSame('/v1/webhooks', $requisicoes[2]['caminho']);
        $this->assertSame('neurabar:webhook:'.$vinculo->id.':2', $requisicoes[2]['chaveIdempotencia']);
    }

    public function test_webhook_ja_existe_desativa_e_recria(): void
    {
        $vinculo = $this->criarVinculo();
        $referenciaAntiga = (string) Str::uuid();
        $referenciaNova = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsConflitoException(
            'NotaFlows 409 webhook_ja_existe.',
            409,
            'webhook_ja_existe',
            'Webhook já existe',
        ));
        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $referenciaAntiga,
                'url' => $this->urlVinculo($vinculo),
                'estado' => 'ativo',
            ]],
        ]));
        $this->fake->responder('POST', '/v1/webhooks/'.$referenciaAntiga.'/desativar', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referenciaNova, 'estado' => 'ativo'],
            'segredo_assinatura' => 'SEGREDO-RECRIADO-XYZ',
        ]));

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $resultado->webhook_estado);
        $this->assertSame($referenciaNova, $resultado->webhook_referencia);
        $this->assertSame(2, $resultado->webhook_tentativa);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertSame('/v1/webhooks', $requisicoes[0]['caminho']);
        $this->assertSame('/v1/webhooks', $requisicoes[1]['caminho']);
        $this->assertSame('GET', $requisicoes[1]['metodo']);
        $this->assertSame('/v1/webhooks/'.$referenciaAntiga.'/desativar', $requisicoes[2]['caminho']);
        $this->assertSame('neurabar:webhook:'.$vinculo->id.':2', $requisicoes[3]['chaveIdempotencia']);
    }

    public function test_sem_escopo_marca_falhou(): void
    {
        $vinculo = $this->criarVinculo();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 vinculo_sem_escopo.',
            403,
            'vinculo_sem_escopo',
            'Sem escopo',
        ));

        $resultado = $this->action()->execute($vinculo);

        $this->assertSame(NotaFlowsWebhookEstado::Falhou, $resultado->webhook_estado);
        $this->assertSame('vinculo_sem_escopo', $resultado->webhook_ultimo_erro_codigo);
    }

    public function test_erro_transitorio_mantem_estado_e_relanca(): void
    {
        $vinculo = $this->criarVinculo();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($vinculo);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $atual = $vinculo->fresh();
        $this->assertSame(NotaFlowsWebhookEstado::Ausente, $atual->webhook_estado);
        $this->assertNull($atual->webhook_segredo);
        $this->assertNull($atual->webhook_ultimo_erro_codigo);
    }

    public function test_lock_ocupado_nao_registra_duas_vezes(): void
    {
        $vinculo = $this->criarVinculo();
        $lock = Cache::lock('notaflows:webhook:'.$vinculo->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->action()->execute($vinculo);
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(NotaFlowsWebhookEstado::Ausente, $vinculo->fresh()->webhook_estado);
    }

    public function test_replay_com_segredo_local_mantem_ativo(): void
    {
        $vinculo = $this->criarVinculo();
        $referencia = (string) Str::uuid();

        $vinculo->forceFill(['webhook_segredo' => 'SEGREDO-LOCAL-XYZ'])->save();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(
            200,
            ['dados' => ['referencia' => $referencia, 'estado' => 'ativo'], 'segredo_disponivel' => false],
            ['Idempotent-Replay' => 'true'],
        ));

        $resultado = $this->action()->execute($vinculo->fresh());

        $this->assertSame(NotaFlowsWebhookEstado::Ativo, $resultado->webhook_estado);
        $this->assertSame($referencia, $resultado->webhook_referencia);
        $this->assertSame('SEGREDO-LOCAL-XYZ', $resultado->webhook_segredo);
        $this->assertCount(1, $this->fake->requisicoes());
    }
}
