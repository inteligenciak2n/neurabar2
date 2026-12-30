<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\DefinirCscNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Definição do CSC no emitente sem persistir o código (T3.6, D7).
 *
 * Referência do plano: DefinirCscNotaFlowsActionTest.
 */
class DefinirCscNotaFlowsActionTest extends TestCase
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
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): DefinirCscNotaFlowsAction
    {
        return $this->app->make(DefinirCscNotaFlowsAction::class);
    }

    private function criarVenue(array $atributos = []): Venue
    {
        return Venue::factory()->create(array_merge([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ], $atributos));
    }

    private function criarVinculoAtivo(Venue $venue, array $overrides = []): NotaFlowsOrganizacao
    {
        return NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ], $overrides));
    }

    private function criarSettings(Venue $venue, array $overrides = [], string $estado = 'completo'): VenueFiscalSettings
    {
        $factory = $estado === 'completo'
            ? VenueFiscalSettings::factory()->completo()
            : VenueFiscalSettings::factory()->semEmitente();

        return $factory->create(array_merge(['venue_id' => $venue->id], $overrides));
    }

    public function test_define_e_grava_so_id_e_data(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsResposta(204, []));

        $resultado = $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');

        $this->assertSame(['csc_configurado' => true], $resultado);

        $atualizado = $settings->fresh();
        $this->assertSame('123456', $atualizado->csc_id);
        $this->assertNotNull($atualizado->csc_configurado_em);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $requisicao = $requisicoes[0];
        $this->assertStringStartsWith('delegado:', $requisicao['principal']);
        $this->assertSame('PUT', $requisicao['metodo']);
        $this->assertSame("/v1/emitentes/{$referencia}/csc", $requisicao['caminho']);
        $this->assertSame(['id' => '123456', 'codigo' => 'CSC-CODIGO-XYZ'], $requisicao['corpo']);
        $this->assertNull($requisicao['chaveIdempotencia']);
        $this->assertFalse($requisicao['multipart']);

        $cru = DB::connection('operation_default_1')
            ->table('venue_fiscal_settings')
            ->where('venue_id', $venue->id)
            ->first();
        $this->assertStringNotContainsString('CSC-CODIGO-XYZ', (string) json_encode($cru));

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.csc_definido')->firstOrFail();
        $this->assertStringNotContainsString('CSC-CODIGO-XYZ', (string) json_encode([$auditoria->before, $auditoria->after]));
        $this->assertSame('123456', $auditoria->after['csc_id'] ?? null);
    }

    public function test_codigo_csc_nao_aparece_em_log_nem_audit(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsResposta(204, []));

        $this->action()->execute($venue, '123456', 'CSCSENTINELA');

        $logs = (string) json_encode(array_map(
            static fn ($registro) => [$registro->message, $registro->context],
            $handler->getRecords(),
        ));
        $this->assertStringNotContainsString('CSCSENTINELA', $logs);

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.csc_definido')->firstOrFail();
        $this->assertStringNotContainsString('CSCSENTINELA', (string) json_encode([$auditoria->before, $auditoria->after]));

        foreach (['saas', 'operation_default_1', 'operation_default_2'] as $conexao) {
            $tabelas = DB::connection($conexao)->select(
                "select tablename from pg_tables where schemaname = 'public'",
            );

            foreach ($tabelas as $tabela) {
                $linhas = DB::connection($conexao)->table($tabela->tablename)->get();
                $this->assertStringNotContainsString(
                    'CSCSENTINELA',
                    (string) json_encode($linhas),
                    "Código CSC encontrado em {$conexao}.{$tabela->tablename}.",
                );
            }
        }
    }

    public function test_put_nao_e_repetido_em_5xx(): void
    {
        Http::preventStrayRequests();

        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $requisicoesApi = [];

        Http::fake(function (Request $request) use (&$requisicoesApi) {
            if ($request->url() === 'https://api.nota-flows.com/oauth/token') {
                return Http::response([
                    'access_token' => 'token-delegado',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.nota-flows.com/api/')) {
                $requisicoesApi[] = $request;

                return Http::response([
                    'titulo' => 'Indisponível',
                    'status' => 503,
                    'codigo' => 'servico_indisponivel',
                ], 503, ['Content-Type' => 'application/problem+json']);
            }

            $this->fail('URL inesperada: '.$request->url());
        });

        $this->app->instance(NotaFlowsContract::class, $this->app->make(NotaFlowsClient::class));

        try {
            $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $this->assertCount(1, $requisicoesApi);
        $this->assertSame('PUT', $requisicoesApi[0]->method());
        $this->assertSame('https://api.nota-flows.com/api/v1/emitentes/'.$referencia.'/csc', $requisicoesApi[0]->url());
        $this->assertFalse($requisicoesApi[0]->hasHeader('Idempotency-Key'));
        $this->assertNull($settings->fresh()->csc_id);
        $this->assertNull($settings->fresh()->csc_configurado_em);
    }

    public function test_exige_emitente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue, [], 'semEmitente');

        try {
            $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_emitente_ausente', $e->codigo());
        }

        $venueSemSettings = $this->criarVenue();
        $this->criarVinculoAtivo($venueSemSettings);

        try {
            $this->action()->execute($venueSemSettings, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_emitente_ausente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_422_nao_grava(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: validação.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe',
            ['id' => ['ID inválido.'], 'codigo' => ['Código inválido.']],
        ));

        try {
            $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame(422, $e->status());
            $this->assertSame('validacao_falhou', $e->codigo());
            $this->assertSame(['id', 'codigo'], array_keys($e->erros()));
        }

        $this->assertNull($settings->fresh()->csc_id);
        $this->assertNull($settings->fresh()->csc_configurado_em);
    }

    public function test_404_emitente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsNaoEncontradoException(
            'NotaFlows 404 emitente_nao_encontrado: emitente.',
            404,
            'emitente_nao_encontrado',
            'emitente_nao_encontrado',
        ));

        try {
            $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('emitente_inconsistente', $e->codigo());
        }

        $this->assertSame($referencia, $settings->fresh()->emitente_referencia);
        $this->assertNull($settings->fresh()->csc_id);
        $this->assertNull($settings->fresh()->csc_configurado_em);
    }

    public function test_resposta_diferente_de_204(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsResposta(200, ['ok' => true]));

        try {
            $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $this->assertNull($settings->fresh()->csc_id);
    }

    public function test_lock_e_vinculo_inoperavel(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue, '123456', 'CSC-CODIGO-XYZ');
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('fiscal_em_andamento', $e->codigo());
            }
        } finally {
            $lock->release();
        }

        $venueSemVinculo = $this->criarVenue();
        $this->criarSettings($venueSemVinculo);

        try {
            $this->action()->execute($venueSemVinculo, '123456', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }
}
