<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\EncerrarVinculoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Encerramento do vínculo NotaFlows e descarte da credencial local (T2.6, D10).
 *
 * Referência do plano: EncerrarVinculoNotaFlowsActionTest.
 */
class EncerrarVinculoNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private const TOKEN_URL = 'https://api.nota-flows.com/oauth/token';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => self::TOKEN_URL,
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): EncerrarVinculoNotaFlowsAction
    {
        return $this->app->make(EncerrarVinculoNotaFlowsAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: Venue, 1: NotaFlowsOrganizacao}
     */
    private function criarVinculoAtivo(string $segredo = 'SEGREDO-ENCERRAR-XYZ', array $overrides = []): array
    {
        $venue = Venue::factory()->create();

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => $segredo,
        ], $overrides));

        return [$venue, $vinculo];
    }

    private function caminhoVinculo(NotaFlowsOrganizacao $vinculo): string
    {
        return "/v1/organizacoes/{$vinculo->organizacao_uuid}/vinculo";
    }

    public function test_encerrar_limpa_webhook_local(): void
    {
        $segredoWebhook = 'SEGREDO-WEBHOOK-LIMPAR-XYZ';
        $venue = Venue::factory()->create();
        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo($segredoWebhook)->create([
            'venue_id' => $venue->id,
            'proxima_sincronizacao_em' => now()->addMinute(),
        ]);

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $resultado = $this->action()->execute($venue);

        $this->assertNull($resultado->webhook_segredo);
        $this->assertNull($resultado->webhook_referencia);
        $this->assertSame('ausente', $resultado->webhook_estado->value);
        $this->assertNull($resultado->proxima_sincronizacao_em);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertNull($cru->webhook_segredo);
        $this->assertNull($cru->webhook_referencia);
        $this->assertSame('ausente', $cru->webhook_estado);
        $this->assertNull($cru->proxima_sincronizacao_em);
    }

    public function test_encerrar_apaga_credencial_e_marca_encerrado(): void
    {
        $segredo = 'SEGREDO-ENCERRAR-APAGAR-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredo);

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $resultado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $resultado->estado);
        $this->assertNotNull($resultado->encerrado_em);
        $this->assertNull($resultado->credencial_client_id);
        $this->assertNull($resultado->credencial_secret);
        $this->assertNull($resultado->rotacao_chave);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertSame('encerrado', $cru->estado);
        $this->assertNull($cru->credencial_secret);
        $this->assertNull($cru->credencial_client_id);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('DELETE', $requisicoes[0]['metodo']);
        $this->assertSame($this->caminhoVinculo($vinculo), $requisicoes[0]['caminho']);

        $auditoria = AuditLog::query()->where('action', 'notaflows.vinculo.encerrado')->first();
        $this->assertNotNull($auditoria);
        $this->assertEqualsCanonicalizing(
            ['estado', 'organizacao_uuid', 'credencial_client_id'],
            array_keys($auditoria->after),
        );
        $this->assertCount(3, $auditoria->after);
        $this->assertSame('encerrado', $auditoria->after['estado']);
        $this->assertStringNotContainsString($segredo, (string) json_encode($auditoria->after));
    }

    public function test_encerrar_e_idempotente(): void
    {
        [$venue, $vinculo] = $this->criarVinculoAtivo();

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $primeiro = $this->action()->execute($venue);
        $segundo = $this->action()->execute($venue);

        $this->assertSame($primeiro->id, $segundo->id);
        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $segundo->estado);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_encerrar_invalida_token_em_cache(): void
    {
        Http::preventStrayRequests();

        $segredo = 'SEGREDO-ENCERRAR-CACHE-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredo);

        Http::fake(function (Request $request) {
            if ($request->url() !== self::TOKEN_URL) {
                $this->fail('URL inesperada: '.$request->url());
            }

            return Http::response([
                'access_token' => 'token-para-encerrar',
                'token_type' => 'Bearer',
                'expires_in' => 900,
            ], 200);
        });

        $tokens = $this->app->make(NotaFlowsTokenManager::class);
        $principal = NotaFlowsPrincipal::delegado(
            (string) $vinculo->credencial_client_id,
            $segredo,
            $vinculo->escopos,
        );

        $this->assertSame('token-para-encerrar', $tokens->token($principal));
        $this->assertSame('token-para-encerrar', Cache::store('array')->get($principal->chaveCache()));

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $this->action()->execute($venue);

        $this->assertNull(Cache::store('array')->get($principal->chaveCache()));
    }

    public function test_resolver_recusa_apos_encerrar(): void
    {
        [$venue, $vinculo] = $this->criarVinculoAtivo();

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $this->action()->execute($venue);

        try {
            $this->app->make(NotaFlowsCredencialResolver::class)->principalDoVenue($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }
    }

    public function test_sem_organizacao_falha_fechado(): void
    {
        $venueSemVinculo = Venue::factory()->create();

        try {
            $this->action()->execute($venueSemVinculo);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $venuePendente = Venue::factory()->create();
        NotaFlowsOrganizacao::factory()->pendente()->create(['venue_id' => $venuePendente->id]);

        try {
            $this->action()->execute($venuePendente);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_falha_do_provedor_preserva_credencial(): void
    {
        $segredo = 'SEGREDO-PRESERVAR-FALHA-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredo);

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: Indisponível.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame('servico_indisponivel', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame($segredo, $linha->credencial_secret);
        $this->assertSame($vinculo->credencial_client_id, $linha->credencial_client_id);
        $this->assertSame('servico_indisponivel', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->encerrado_em);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->value('credencial_secret');
        $this->assertSame($segredo, Crypt::decryptString($cru));
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertNull(AuditLog::query()->where('action', 'notaflows.vinculo.encerrado')->first());
    }

    public function test_404_nao_autorizada_e_idempotente(): void
    {
        [$venue, $vinculo] = $this->criarVinculoAtivo();

        $this->fake->responder(
            'DELETE',
            $this->caminhoVinculo($vinculo),
            new NotaFlowsNaoEncontradoException(
                'NotaFlows 404 organizacao_nao_autorizada: Organização sem vínculo.',
                404,
                'organizacao_nao_autorizada',
                'Organização sem vínculo.',
            ),
        );

        $resultado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $resultado->estado);
        $this->assertNull($resultado->credencial_secret);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertSame('encerrado', $cru->estado);
        $this->assertNull($cru->credencial_secret);
        $this->assertNull($cru->credencial_client_id);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_encerrar_organizacao_criada_apaga_vinculo(): void
    {
        $venue = Venue::factory()->create();
        $vinculo = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create(['venue_id' => $venue->id]);

        $this->fake->responder('DELETE', $this->caminhoVinculo($vinculo), new NotaFlowsResposta(204, []));

        $resultado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $resultado->estado);
        $this->assertNull($resultado->credencial_secret);
        $this->assertCount(1, $this->fake->requisicoes());
    }
}
