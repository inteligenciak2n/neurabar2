<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Comando notaflows:smoke (driver real, credenciais apenas via config).
 *
 * Referência do plano: Tests\Feature\NotaFlows\NotaFlowsSmokeCommandTest.
 */
class NotaFlowsSmokeCommandTest extends TestCase
{
    private const SECRET = 'segredo-smoke-xyz';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        config([
            'notaflows.driver' => 'fake',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-smoke',
            'notaflows.client_secret' => self::SECRET,
            'notaflows.cache_store' => 'array',
            'notaflows.retry_tentativas' => 3,
            'notaflows.retry_base_ms' => 200,
            'notaflows.retry_max_ms' => 5000,
            'notaflows.token_margem_segundos' => 60,
        ]);
    }

    private function fakeProvedor(bool $organizacoesSuspensas = false): void
    {
        Http::fake(function (Request $request) use ($organizacoesSuspensas) {
            if ($request->url() === 'https://api.nota-flows.com/oauth/token') {
                return Http::response([
                    'access_token' => 'token-smoke-xyz',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            if ($request->url() === 'https://api.nota-flows.com/api/v1/status') {
                return Http::response(['status' => 'operacional'], 200);
            }

            if ($request->url() === 'https://api.nota-flows.com/api/v1/revendedor/organizacoes') {
                if ($organizacoesSuspensas) {
                    return Http::response(
                        [
                            'titulo' => 'Revendedor suspenso',
                            'status' => 403,
                            'codigo' => 'revendedor_suspenso',
                            'detalhe' => 'Corpo com detalhe que não pode sair na saída.',
                        ],
                        403,
                        ['Content-Type' => 'application/problem+json'],
                    );
                }

                return Http::response([
                    'dados' => [
                        ['uuid' => 'org-1'],
                        ['uuid' => 'org-2'],
                    ],
                ], 200);
            }

            $this->fail('URL inesperada: '.$request->url());
        });
    }

    public function test_sem_credencial_falha_sem_http(): void
    {
        config([
            'notaflows.client_id' => null,
            'notaflows.client_secret' => null,
        ]);
        Http::fake();

        $exit = Artisan::call('notaflows:smoke');
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('NOTA_FLOWS_CLIENT_ID_REVENDEDOR', $saida);
        $this->assertStringContainsString('NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR', $saida);
        Http::assertNothingSent();
    }

    public function test_sucesso_imprime_status_e_contagem(): void
    {
        $this->fakeProvedor();

        $this->artisan('notaflows:smoke')
            ->expectsOutputToContain('status: operacional')
            ->expectsOutputToContain('organizacoes: 2')
            ->doesntExpectOutputToContain('token-smoke-xyz')
            ->doesntExpectOutputToContain(self::SECRET)
            ->assertExitCode(0);
    }

    public function test_falha_do_provedor_sai_com_1_sem_vazar_segredo(): void
    {
        $this->fakeProvedor(organizacoesSuspensas: true);

        $this->artisan('notaflows:smoke')
            ->expectsOutputToContain('revendedor_suspenso')
            ->expectsOutputToContain('status: 403')
            ->doesntExpectOutputToContain('token-smoke-xyz')
            ->doesntExpectOutputToContain(self::SECRET)
            ->doesntExpectOutputToContain('Corpo com detalhe que não pode sair na saída.')
            ->assertExitCode(1);
    }
}
