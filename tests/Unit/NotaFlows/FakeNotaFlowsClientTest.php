<?php

namespace Tests\Unit\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Driver fake resolvido pelo binding em testing (driver nulo -> fake).
 *
 * Referência do plano: Tests\Unit\NotaFlows\FakeNotaFlowsClientTest.
 */
class FakeNotaFlowsClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
        ]);
    }

    private function resolverFake(): FakeNotaFlowsClient
    {
        $contrato = $this->app->make(NotaFlowsContract::class);

        $this->assertInstanceOf(FakeNotaFlowsClient::class, $contrato);

        return $contrato;
    }

    public function test_baixar_devolve_arquivo_programado_ou_falha(): void
    {
        $fake = $this->resolverFake();
        $principal = NotaFlowsPrincipal::delegado('cliente-delegado-1', 'segredo-delegado-1', ['notas:consultar']);
        $referencia = (string) Str::uuid();
        $caminho = '/v1/nfce/'.$referencia.'/xml';

        try {
            $fake->baixar($principal, $caminho, ['application/xml'], 100);
            $this->fail('Esperava fake_sem_resposta.');
        } catch (NotaFlowsException $e) {
            $this->assertSame('fake_sem_resposta', $e->codigo());
        }

        $fake->responderArquivo($caminho, new NotaFlowsArquivo('<xml/>', 'application/xml'));

        $arquivo = $fake->baixar($principal, $caminho, ['application/xml'], 100);
        $this->assertSame('<xml/>', $arquivo->conteudo);
        $this->assertSame('application/xml', $arquivo->contentType);

        $fake->responderArquivo($caminho, new NotaFlowsException('falha', null, 'servico_indisponivel', 'servico_indisponivel'));

        try {
            $fake->baixar($principal, $caminho, ['application/xml'], 100);
            $this->fail('Esperava exceção programada.');
        } catch (NotaFlowsException $e) {
            $this->assertSame('servico_indisponivel', $e->codigo());
        }
    }

    public function test_sem_resposta_programada_falha(): void
    {
        $fake = $this->resolverFake();

        try {
            $fake->enviar(NotaFlowsPrincipal::revendedor(), 'GET', '/v1/revendedor/organizacoes');
            $this->fail('Esperava NotaFlowsException (fake_sem_resposta).');
        } catch (NotaFlowsException $e) {
            $this->assertSame(NotaFlowsException::class, $e::class);
            $this->assertSame('fake_sem_resposta', $e->codigo());
        }

        // status() e listarOrganizacoesDoRevendedor() têm default e são sobrescritíveis.
        $this->assertSame(['status' => 'operacional'], $fake->status());
        $this->assertSame(['dados' => []], $fake->listarOrganizacoesDoRevendedor());
        $fake->afirmarEnviado('GET', '/v1/status');
        $fake->afirmarEnviado('GET', '/v1/revendedor/organizacoes');

        $fake->responder('GET', '/v1/status', new NotaFlowsResposta(200, ['status' => 'degradado']));
        $this->assertSame(['status' => 'degradado'], $fake->status());

        $fake->responder(
            'GET',
            '/v1/revendedor/organizacoes',
            new NotaFlowsResposta(200, ['dados' => [['uuid' => 'org-1']]]),
        );
        $this->assertSame(['dados' => [['uuid' => 'org-1']]], $fake->listarOrganizacoesDoRevendedor());

        $excecao = null;

        try {
            $fake->afirmarEnviado('DELETE', '/v1/webhooks');
        } catch (RuntimeException $e) {
            $excecao = $e;
        }

        $this->assertNotNull($excecao, 'Esperava RuntimeException do afirmarEnviado.');
        $this->assertStringContainsString('DELETE /v1/webhooks', $excecao->getMessage());
    }

    public function test_fake_aplica_as_mesmas_validacoes_do_real(): void
    {
        $fake = $this->resolverFake();
        $principal = NotaFlowsPrincipal::revendedor();

        $casos = [
            ['POST', '/v1/emitentes', ['x' => 1], null, [], 'chave_idempotencia_ausente'],
            ['POST', '/v1/webhooks', ['x' => 1], 'abc', [], 'chave_idempotencia_invalida'],
            ['GET', '/v2/x', [], null, [], 'requisicao_invalida'],
            ['POST', '/v1/webhooks', ['url' => 'https://x'], 'chave-valida-123', [['name' => 'arquivo', 'contents' => 'x']], 'requisicao_invalida'],
        ];

        foreach ($casos as [$metodo, $caminho, $corpo, $chave, $multipart, $codigoEsperado]) {
            try {
                $fake->enviar($principal, $metodo, $caminho, $corpo, $chave, [], $multipart);
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame($codigoEsperado, $e->codigo());
            }
        }

        $this->assertSame([], $fake->requisicoes());
    }

    public function test_chave_reutilizada_com_outro_corpo(): void
    {
        $fake = $this->resolverFake();
        $principal = NotaFlowsPrincipal::revendedor();

        $fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(200, ['id' => 'wh-1']));

        $primeira = $fake->enviar(
            $principal,
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/a'],
            'chave-reutilizada-123',
        );

        $this->assertSame(200, $primeira->status());
        $this->assertSame(['id' => 'wh-1'], $primeira->json());
        $this->assertFalse($primeira->ehReplayIdempotente());

        try {
            $fake->enviar(
                $principal,
                'POST',
                '/v1/webhooks',
                ['url' => 'https://bar.test/b'],
                'chave-reutilizada-123',
            );
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }
    }

    public function test_replay_com_mesmo_corpo(): void
    {
        $fake = $this->resolverFake();
        $principal = NotaFlowsPrincipal::revendedor();
        $corpo = ['url' => 'https://bar.test/hook', 'eventos' => ['nota.autorizada']];

        $fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(200, ['id' => 'wh-1']));

        $primeira = $fake->enviar($principal, 'POST', '/v1/webhooks', $corpo, 'chave-replay-12345');
        $replay = $fake->enviar($principal, 'POST', '/v1/webhooks', $corpo, 'chave-replay-12345');

        $this->assertSame(200, $replay->status());
        $this->assertSame(['id' => 'wh-1'], $replay->json());
        $this->assertFalse($primeira->ehReplayIdempotente());
        $this->assertTrue($replay->ehReplayIdempotente());
        $this->assertSame('true', $replay->cabecalho('Idempotent-Replay'));
        $this->assertCount(2, $fake->requisicoes());
        $fake->afirmarEnviado('POST', '/v1/webhooks');
    }

    public function test_requisicoes_nao_guardam_secret(): void
    {
        $fake = $this->resolverFake();

        $fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(200, ['id' => 'cert-1']));
        $fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(200, ['id' => 'wh-1']));

        $principal = NotaFlowsPrincipal::delegado('cliente-fake-123', 'SEGREDO-PRINCIPAL-XYZ');

        $fake->enviar(
            $principal,
            'POST',
            '/v1/certificados',
            [],
            'chave-fake-cert-1',
            [],
            [
                ['name' => 'arquivo', 'contents' => 'PFX-FAKE-CONTEUDO-XYZ', 'filename' => 'a.pfx'],
                ['name' => 'senha', 'contents' => 'SENHA-FAKE-XYZ'],
            ],
        );

        $fake->enviar(
            $principal,
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook'],
            'chave-fake-wh-1',
        );

        $requisicoes = $fake->requisicoes();
        $this->assertCount(2, $requisicoes);

        $serializado = json_encode($requisicoes, JSON_THROW_ON_ERROR);

        foreach (['SEGREDO-PRINCIPAL-XYZ', 'PFX-FAKE-CONTEUDO-XYZ', 'SENHA-FAKE-XYZ'] as $sensivel) {
            $this->assertStringNotContainsString($sensivel, $serializado);
        }

        $primeira = $requisicoes[0];
        $this->assertSame(
            'delegado:'.substr(hash('sha256', 'cliente-fake-123'), 0, 8),
            $primeira['principal'],
        );
        $this->assertSame('POST', $primeira['metodo']);
        $this->assertSame('/v1/certificados', $primeira['caminho']);
        $this->assertSame([], $primeira['corpo']);
        $this->assertSame('chave-fake-cert-1', $primeira['chaveIdempotencia']);
        $this->assertTrue($primeira['multipart']);

        $segunda = $requisicoes[1];
        $this->assertSame('POST', $segunda['metodo']);
        $this->assertSame('/v1/webhooks', $segunda['caminho']);
        $this->assertSame(['url' => 'https://bar.test/hook'], $segunda['corpo']);
        $this->assertSame('chave-fake-wh-1', $segunda['chaveIdempotencia']);
        $this->assertFalse($segunda['multipart']);
    }
}
