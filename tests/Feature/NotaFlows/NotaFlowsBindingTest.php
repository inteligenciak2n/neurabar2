<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use RuntimeException;
use Tests\TestCase;

/**
 * Binding lazy do contrato NotaFlows e fail-closed por ambiente.
 *
 * Referência do plano: Tests\Feature\NotaFlows\NotaFlowsBindingTest.
 */
class NotaFlowsBindingTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configurar(array $overrides = []): void
    {
        config(array_merge([
            'notaflows.driver' => null,
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.client_id' => 'cid-teste',
            'notaflows.client_secret' => 'csecret-teste',
        ], $overrides));
    }

    public function test_fake_recusado_fora_de_local_e_testing(): void
    {
        $this->configurar(['notaflows.driver' => 'fake']);
        $this->app->detectEnvironment(fn () => 'production');

        $excecao = $this->capturarRuntimeException(fn () => $this->app->make(NotaFlowsContract::class));

        $this->assertStringContainsString('fake', $excecao->getMessage());
        $this->assertStringNotContainsString('csecret-teste', $excecao->getMessage());
    }

    public function test_real_sem_credencial_falha_fora_de_local(): void
    {
        $this->configurar([
            'notaflows.driver' => 'real',
            'notaflows.client_id' => null,
            'notaflows.client_secret' => null,
        ]);
        $this->app->detectEnvironment(fn () => 'production');

        $semCredencial = $this->capturarRuntimeException(fn () => $this->app->make(NotaFlowsContract::class));

        $this->assertStringContainsString('NOTA_FLOWS_CLIENT_ID_REVENDEDOR', $semCredencial->getMessage());
        $this->assertStringContainsString('NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR', $semCredencial->getMessage());
        $this->assertStringNotContainsString('csecret-teste', $semCredencial->getMessage());

        $this->configurar([
            'notaflows.driver' => 'real',
            'notaflows.base_url' => null,
        ]);

        $semBaseUrl = $this->capturarRuntimeException(fn () => $this->app->make(NotaFlowsContract::class));

        $this->assertStringContainsString('NOTA_FLOWS_BASE_URL', $semBaseUrl->getMessage());
        $this->assertStringNotContainsString('csecret-teste', $semBaseUrl->getMessage());
    }

    public function test_driver_nulo_em_producao_resolve_real(): void
    {
        $this->configurar(['notaflows.driver' => null]);
        $this->app->detectEnvironment(fn () => 'production');

        $contrato = $this->app->make(NotaFlowsContract::class);

        $this->assertInstanceOf(NotaFlowsClient::class, $contrato);
    }

    public function test_driver_nulo_em_testing_resolve_fake(): void
    {
        $this->configurar(['notaflows.driver' => null]);

        $primeira = $this->app->make(NotaFlowsContract::class);
        $segunda = $this->app->make(NotaFlowsContract::class);

        $this->assertInstanceOf(FakeNotaFlowsClient::class, $primeira);
        $this->assertInstanceOf(FakeNotaFlowsClient::class, $segunda);
        $this->assertNotSame($primeira, $segunda, 'NotaFlowsContract não pode ser singleton.');
    }

    public function test_driver_desconhecido_falha(): void
    {
        $this->configurar(['notaflows.driver' => 'foo']);

        $excecao = $this->capturarRuntimeException(fn () => $this->app->make(NotaFlowsContract::class));

        $this->assertStringContainsString('foo', $excecao->getMessage());
    }

    private function capturarRuntimeException(callable $acao): RuntimeException
    {
        try {
            $acao();
        } catch (RuntimeException $e) {
            return $e;
        }

        $this->fail('Esperava RuntimeException.');
    }
}
