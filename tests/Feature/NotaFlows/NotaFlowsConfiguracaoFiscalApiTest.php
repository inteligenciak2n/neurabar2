<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\AmbienteFiscal;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Serviço das 7 rotas fiscais sob o principal delegado (T3.1).
 *
 * Referência do plano: NotaFlowsConfiguracaoFiscalApiTest.
 */
class NotaFlowsConfiguracaoFiscalApiTest extends TestCase
{
    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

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
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function api(): NotaFlowsConfiguracaoFiscalApi
    {
        return $this->app->make(NotaFlowsConfiguracaoFiscalApi::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado(
            'cliente-delegado-1',
            'segredo-delegado-1',
            ['notas:emitir', 'notas:consultar', 'certificados:gerir', 'organizacoes:gerir', 'webhooks:gerir'],
        );
    }

    public function test_criar_emitente_aceita_raiz_e_dados(): void
    {
        $uuidRaiz = (string) Str::uuid();
        $uuidDados = (string) Str::uuid();
        $corpo = ['cnpj' => '11222333000181', 'razao_social' => 'Bar Teste'];

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, [
            'referencia' => $uuidRaiz,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => false,
            'series' => [['modelo' => 65, 'serie' => 1, 'ativa' => true]],
        ]));
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $uuidDados,
                'ambiente' => 'homologacao',
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [['modelo' => 65, 'serie' => 2, 'ativa' => false]],
            ],
        ]));

        $raiz = $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:abc:123456789012', $corpo);
        $dados = $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:def:123456789012', $corpo);

        $this->assertSame([
            'referencia' => $uuidRaiz,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => false,
            'series' => [['modelo' => 65, 'serie' => 1, 'ativa' => true]],
            'replay' => false,
        ], $raiz);

        $this->assertSame([
            'referencia' => $uuidDados,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => true,
            'series' => [['modelo' => 65, 'serie' => 2, 'ativa' => false]],
            'replay' => false,
        ], $dados);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/emitentes', $requisicoes[0]['caminho']);
        $this->assertSame($corpo, $requisicoes[0]['corpo']);
        $this->assertSame('neurabar:emit:abc:123456789012', $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);
    }

    public function test_replay_marca_flag(): void
    {
        $uuid = (string) Str::uuid();
        $corpo = ['cnpj' => '11222333000181'];

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $uuid, 'ambiente' => 'homologacao', 'ativo' => true, 'csc_configurado' => false, 'series' => []],
        ]));
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $uuid, 'ambiente' => 'homologacao', 'ativo' => true, 'csc_configurado' => false, 'series' => []],
        ], ['Idempotent-Replay' => 'true']));

        $primeira = $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:abc:111111111111', $corpo);
        $replay = $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:abc:111111111111', $corpo);

        $this->assertFalse($primeira['replay']);
        $this->assertTrue($replay['replay']);
    }

    public function test_certificado_envia_multipart_arquivo_e_senha(): void
    {
        $uuid = (string) Str::uuid();

        Http::fake(function (Request $request) use ($uuid) {
            if ($request->url() === 'https://api.nota-flows.com/oauth/token') {
                return Http::response([
                    'access_token' => 'token-delegado',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            $this->assertSame('https://api.nota-flows.com/api/v1/certificados', $request->url());

            return Http::response([
                'dados' => [
                    'referencia' => $uuid,
                    'titular_cnpj' => '11222333000181',
                    'valido_ate' => '2027-01-01',
                    'estado' => 'ativo',
                ],
            ], 201);
        });

        $this->app->instance(NotaFlowsContract::class, $this->app->make(NotaFlowsClient::class));

        $resultado = $this->api()->enviarCertificado(
            $this->delegado(),
            'neurabar:cert:abc:12345678901234567890123456789012',
            'PFX-CONTEUDO-XYZ',
            'SENHA-XYZ',
        );

        $this->assertSame([
            'referencia' => $uuid,
            'titular_cnpj' => '11222333000181',
            'valido_ate' => '2027-01-01',
            'estado' => 'ativo',
            'replay' => false,
        ], $resultado);

        $api = null;

        foreach (Http::recorded() as [$request]) {
            if ($request->url() === 'https://api.nota-flows.com/api/v1/certificados') {
                $api = $request;
            }
        }

        $this->assertNotNull($api, 'Esperava requisição multipart ao endpoint de certificados.');
        $this->assertSame('POST', $api->method());
        $this->assertStringStartsWith('multipart/form-data', $api->header('Content-Type')[0] ?? '');
        $this->assertFalse($api->isJson());
        $this->assertSame('neurabar:cert:abc:12345678901234567890123456789012', $api->header('Idempotency-Key')[0] ?? '');

        $corpo = $api->body();
        $this->assertStringContainsString('name="arquivo"', $corpo);
        $this->assertStringContainsString('filename="certificado.pfx"', $corpo);
        $this->assertStringContainsString('PFX-CONTEUDO-XYZ', $corpo);
        $this->assertStringContainsString('name="senha"', $corpo);
        $this->assertStringContainsString('SENHA-XYZ', $corpo);
    }

    public function test_revendedor_e_recusado(): void
    {
        try {
            $this->api()->criarEmitente(NotaFlowsPrincipal::revendedor(), 'neurabar:emit:abc:123456789012', ['cnpj' => '11222333000181']);
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        try {
            $this->api()->listarEmitentes(NotaFlowsPrincipal::revendedor());
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_listagens_exigem_dados_array(): void
    {
        $emitenteUuid = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['sem_dados' => true]));
        $this->fake->responder('GET', "/v1/emitentes/{$emitenteUuid}/series", new NotaFlowsResposta(200, ['dados' => 'x']));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, []));

        $casos = [
            fn () => $this->api()->listarEmitentes($this->delegado()),
            fn () => $this->api()->listarSeries($this->delegado(), $emitenteUuid),
            fn () => $this->api()->listarCertificados($this->delegado()),
        ];

        foreach ($casos as $caso) {
            try {
                $caso();
                $this->fail('Esperava NotaFlowsProtocoloException.');
            } catch (NotaFlowsProtocoloException $e) {
                $this->assertSame('resposta_invalida', $e->codigo());
            }
        }

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('GET', "/v1/emitentes/{$emitenteUuid}/series", new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, ['dados' => []]));

        $this->assertSame([], $this->api()->listarEmitentes($this->delegado()));
        $this->assertSame([], $this->api()->listarSeries($this->delegado(), $emitenteUuid));
        $this->assertSame([], $this->api()->listarCertificados($this->delegado()));
    }

    public function test_referencia_nao_uuid_falha_sem_io(): void
    {
        $chamadas = [
            fn () => $this->api()->listarSeries($this->delegado(), 'nao-e-uuid'),
            fn () => $this->api()->criarSerie($this->delegado(), 'nao-e-uuid', 'neurabar:serie:abc:65:1', 65, 1, 0),
            fn () => $this->api()->definirCsc($this->delegado(), 'nao-e-uuid', '1', 'CODIGO'),
        ];

        foreach ($chamadas as $chamada) {
            try {
                $chamada();
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('requisicao_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_chave_invalida_falha_local(): void
    {
        $chamadas = [
            fn () => $this->api()->criarEmitente($this->delegado(), 'curta', ['cnpj' => '11222333000181']),
            fn () => $this->api()->criarSerie($this->delegado(), (string) Str::uuid(), 'curta', 65, 1, 0),
            fn () => $this->api()->enviarCertificado($this->delegado(), 'curta', 'PFX', 'SENHA'),
        ];

        foreach ($chamadas as $chamada) {
            try {
                $chamada();
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('chave_idempotencia_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_resposta_sem_referencia_e_invalida(): void
    {
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, [
            'dados' => ['ambiente' => 'homologacao', 'detalhe_interno' => 'CORPO-SENSIVEL-XYZ'],
        ]));
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => ['titular_cnpj' => '11222333000181'],
        ]));

        try {
            $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:abc:123456789012', ['cnpj' => '11222333000181']);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertStringNotContainsString('CORPO-SENSIVEL-XYZ', $e->getMessage());
        }

        try {
            $this->api()->enviarCertificado($this->delegado(), 'neurabar:cert:abc:123456789012', 'PFXSENTINELA', 'SenhaSentinela!');
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertStringNotContainsString('PFXSENTINELA', $e->getMessage());
            $this->assertStringNotContainsString('SenhaSentinela!', $e->getMessage());
        }
    }

    public function test_csc_exige_204(): void
    {
        $emitenteUuid = (string) Str::uuid();
        $caminho = "/v1/emitentes/{$emitenteUuid}/csc";

        $this->fake->responder('PUT', $caminho, new NotaFlowsResposta(200, ['ok' => true]));

        try {
            $this->api()->definirCsc($this->delegado(), $emitenteUuid, '123', 'CSC-CODIGO-XYZ');
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertStringNotContainsString('CSC-CODIGO-XYZ', $e->getMessage());
        }

        $this->fake->responder('PUT', $caminho, new NotaFlowsResposta(204, []));

        $this->api()->definirCsc($this->delegado(), $emitenteUuid, '123', 'CSC-CODIGO-XYZ');

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('PUT', $requisicoes[1]['metodo']);
        $this->assertSame($caminho, $requisicoes[1]['caminho']);
        $this->assertSame(['id' => '123', 'codigo' => 'CSC-CODIGO-XYZ'], $requisicoes[1]['corpo']);
        $this->assertNull($requisicoes[1]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[1]['principal']);
    }

    public function test_modelo_diferente_de_65_falha(): void
    {
        $emitenteUuid = (string) Str::uuid();

        try {
            $this->api()->criarSerie($this->delegado(), $emitenteUuid, 'neurabar:serie:abc:55:1', 55, 1, 0);
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('modelo_nao_suportado', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());

        $this->fake->responder('POST', "/v1/emitentes/{$emitenteUuid}/series", new NotaFlowsResposta(201, [
            'dados' => ['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true],
        ]));

        $resultado = $this->api()->criarSerie($this->delegado(), $emitenteUuid, 'neurabar:serie:abc:65:1', 65, 1, 0);

        $this->assertSame(['replay' => false], $resultado);

        $requisicao = $this->fake->requisicoes()[0];
        $this->assertSame(['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0], $requisicao['corpo']);
        $this->assertSame('neurabar:serie:abc:65:1', $requisicao['chaveIdempotencia']);
    }

    public function test_criar_serie_marca_replay(): void
    {
        $emitenteUuid = (string) Str::uuid();
        $caminho = "/v1/emitentes/{$emitenteUuid}/series";

        $this->fake->responder('POST', $caminho, new NotaFlowsResposta(200, [
            'dados' => ['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true],
        ], ['Idempotent-Replay' => 'true']));

        $resultado = $this->api()->criarSerie($this->delegado(), $emitenteUuid, 'neurabar:serie:abc:65:1', 65, 1, 0);

        $this->assertTrue($resultado['replay']);
    }

    public function test_listar_emitentes_series_certificados_retornam_itens(): void
    {
        $emitenteUuid = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [['referencia' => $emitenteUuid, 'cnpj' => '11222333000181']],
        ]));
        $this->fake->responder('GET', "/v1/emitentes/{$emitenteUuid}/series", new NotaFlowsResposta(200, [
            'dados' => [['modelo' => 65, 'serie' => 1, 'ativa' => true]],
        ]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [['referencia' => (string) Str::uuid(), 'estado' => 'ativo']],
        ]));

        $emitentes = $this->api()->listarEmitentes($this->delegado());
        $series = $this->api()->listarSeries($this->delegado(), $emitenteUuid);
        $certificados = $this->api()->listarCertificados($this->delegado());

        $this->assertSame($emitenteUuid, $emitentes[0]['referencia']);
        $this->assertSame(65, $series[0]['modelo']);
        $this->assertSame('ativo', $certificados[0]['estado']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);
        $this->assertSame(['GET', '/v1/emitentes'], [$requisicoes[0]['metodo'], $requisicoes[0]['caminho']]);
        $this->assertSame(['GET', "/v1/emitentes/{$emitenteUuid}/series"], [$requisicoes[1]['metodo'], $requisicoes[1]['caminho']]);
        $this->assertSame(['GET', '/v1/certificados'], [$requisicoes[2]['metodo'], $requisicoes[2]['caminho']]);
    }

    public function test_testar_certificado_envia_post_sem_chave(): void
    {
        $referencia = (string) Str::uuid();
        $testadoEm = '2026-12-30T12:00:00-03:00';

        $this->fake->responder('POST', "/v1/certificados/{$referencia}/testar", new NotaFlowsResposta(200, [
            'dados' => [
                'disponivel' => true,
                'codigo_status' => 100,
                'testado_em' => $testadoEm,
            ],
        ]));

        $resultado = $this->api()->testarCertificado($this->delegado(), $referencia);

        $this->assertSame([
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => $testadoEm,
        ], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame("/v1/certificados/{$referencia}/testar", $requisicoes[0]['caminho']);
        $this->assertSame([], $requisicoes[0]['corpo']);
        $this->assertNull($requisicoes[0]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);
    }

    public function test_patch_emitente_envia_somente_ambiente(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('PATCH', "/v1/emitentes/{$referencia}", new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'ambiente' => 'producao',
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [],
            ],
        ]));

        $resultado = $this->api()->atualizarAmbienteEmitente(
            $this->delegado(),
            $referencia,
            AmbienteFiscal::Producao,
        );

        $this->assertSame([
            'referencia' => $referencia,
            'ambiente' => 'producao',
            'ativo' => true,
            'csc_configurado' => true,
        ], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('PATCH', $requisicoes[0]['metodo']);
        $this->assertSame("/v1/emitentes/{$referencia}", $requisicoes[0]['caminho']);
        $this->assertSame(['ambiente' => 'producao'], $requisicoes[0]['corpo']);
        $this->assertNull($requisicoes[0]['chaveIdempotencia']);
    }

    public function test_testar_certificado_exige_principal_delegado(): void
    {
        try {
            $this->api()->testarCertificado(NotaFlowsPrincipal::revendedor(), (string) Str::uuid());
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        try {
            $this->api()->atualizarAmbienteEmitente(
                NotaFlowsPrincipal::revendedor(),
                (string) Str::uuid(),
                AmbienteFiscal::Homologacao,
            );
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_testar_certificado_valida_uuid(): void
    {
        $chamadas = [
            fn () => $this->api()->testarCertificado($this->delegado(), 'nao-e-uuid'),
            fn () => $this->api()->atualizarAmbienteEmitente(
                $this->delegado(),
                'nao-e-uuid',
                AmbienteFiscal::Producao,
            ),
        ];

        foreach ($chamadas as $chamada) {
            try {
                $chamada();
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('requisicao_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_testar_certificado_resposta_invalida(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', "/v1/certificados/{$referencia}/testar", new NotaFlowsResposta(200, [
            'detalhe_interno' => 'CORPO-SENSIVEL-TESTAR',
        ]));

        try {
            $this->api()->testarCertificado($this->delegado(), $referencia);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertStringNotContainsString('CORPO-SENSIVEL-TESTAR', $e->getMessage());
        }
    }

    public function test_patch_emitente_referencia_divergente(): void
    {
        $referencia = (string) Str::uuid();
        $outra = (string) Str::uuid();

        $this->fake->responder('PATCH', "/v1/emitentes/{$referencia}", new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $outra,
                'ambiente' => 'producao',
            ],
        ]));

        try {
            $this->api()->atualizarAmbienteEmitente(
                $this->delegado(),
                $referencia,
                AmbienteFiscal::Producao,
            );
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }
    }

    public function test_testar_certificado_propaga_erros_tipados(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', "/v1/certificados/{$referencia}/testar", new NotaFlowsConflitoException(
            'NotaFlows 409 certificado_nao_ativo: Certificado inativo.',
            409,
            'certificado_nao_ativo',
            'certificado_nao_ativo',
        ));

        try {
            $this->api()->testarCertificado($this->delegado(), $referencia);
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('certificado_nao_ativo', $e->codigo());
        }
    }

    public function test_erros_do_cliente_propagam_inalterados(): void
    {
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsConflitoException(
            'NotaFlows 409 emitente_ja_cadastrado: Emitente já cadastrado.',
            409,
            'emitente_ja_cadastrado',
            'emitente_ja_cadastrado',
        ));

        try {
            $this->api()->criarEmitente($this->delegado(), 'neurabar:emit:abc:123456789012', ['cnpj' => '11222333000181']);
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('emitente_ja_cadastrado', $e->codigo());
        }
    }
}
