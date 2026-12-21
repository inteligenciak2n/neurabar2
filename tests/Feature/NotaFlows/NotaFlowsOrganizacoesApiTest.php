<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Serviço das 6 rotas do revendedor usadas no provisionamento (T2.3).
 *
 * Referência do plano: NotaFlowsOrganizacoesApiTest.
 */
class NotaFlowsOrganizacoesApiTest extends TestCase
{
    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function api(): NotaFlowsOrganizacoesApi
    {
        return $this->app->make(NotaFlowsOrganizacoesApi::class);
    }

    public function test_provisionar_envia_corpo_chave_e_principal_revendedor(): void
    {
        $uuid = (string) Str::uuid();
        $venueId = (string) Str::uuid();
        $corpo = [
            'nome' => 'Acme Ltda',
            'documento' => '11222333000181',
            'usuario_inicial' => ['nome' => 'Ana', 'email' => 'ana@example.com'],
            'escopos' => ['notas:emitir', 'notas:consultar'],
        ];
        $chave = 'neurabar:org:'.$venueId;

        $this->fake->responder(
            'POST',
            '/v1/organizacoes',
            new NotaFlowsResposta(201, ['dados' => ['uuid' => $uuid, 'estado' => 'ativa']]),
        );

        $resultado = $this->api()->provisionar($chave, $corpo);

        $this->assertSame(['uuid' => $uuid, 'estado' => 'ativa'], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/organizacoes', $requisicoes[0]['caminho']);
        $this->assertSame($corpo, $requisicoes[0]['corpo']);
        $this->assertSame($chave, $requisicoes[0]['chaveIdempotencia']);
        $this->assertFalse($requisicoes[0]['multipart']);
    }

    public function test_provisionar_extrai_recurso_da_raiz_no_201_e_de_dados_no_replay_200(): void
    {
        $uuidCriacao = (string) Str::uuid();
        $uuidReplay = (string) Str::uuid();

        $this->fake->responder(
            'POST',
            '/v1/organizacoes',
            new NotaFlowsResposta(201, [
                'uuid' => $uuidCriacao,
                'nome' => 'Acme Ltda',
                'documento' => '11222333000181',
                'estado' => 'ativa',
                'usuario_inicial' => ['nome' => 'Ana', 'email' => 'ana@example.com'],
                'vinculo' => ['estado' => 'ativo', 'escopos' => ['notas:emitir'], 'vigencia_inicio' => '2026-12-21T00:00:00+00:00', 'vigencia_fim' => null],
            ]),
        );
        $this->fake->responder(
            'POST',
            '/v1/organizacoes',
            new NotaFlowsResposta(200, [
                'dados' => [
                    'uuid' => $uuidReplay,
                    'nome' => 'Acme Ltda',
                    'documento' => '11222333000181',
                    'estado' => 'ativa',
                    'vinculo' => ['estado' => 'ativo', 'escopos' => ['notas:emitir']],
                ],
            ], ['Idempotent-Replay' => 'true']),
        );

        $criada = $this->api()->provisionar('neurabar:org:venue-raiz', ['nome' => 'Acme Ltda']);
        $replay = $this->api()->provisionar('neurabar:org:venue-replay', ['nome' => 'Acme Ltda']);

        $this->assertSame(['uuid' => $uuidCriacao, 'estado' => 'ativa'], $criada);
        $this->assertSame(['uuid' => $uuidReplay, 'estado' => 'ativa'], $replay);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_criar_credencial_extrai_segredo_de_dados_e_da_raiz(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-CREDENCIAL-XYZ';
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais";
        $escopos = ['notas:emitir', 'webhooks:gerir'];

        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(201, ['dados' => ['client_id' => $clientId, 'client_secret' => $segredo]]),
        );
        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(201, ['client_id' => $clientId, 'client_secret' => $segredo, 'segredo_disponivel' => true]),
        );

        $deDados = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:1', 'neurabar-integracao', $escopos);
        $daRaiz = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:2', 'neurabar-integracao', $escopos);

        $esperado = ['client_id' => $clientId, 'client_secret' => $segredo, 'segredo_disponivel' => true];
        $this->assertSame($esperado, $deDados);
        $this->assertSame($esperado, $daRaiz);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
        $this->assertSame(['nome' => 'neurabar-integracao', 'escopos' => $escopos], $requisicoes[0]['corpo']);
        $this->assertSame('neurabar:cred:1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:cred:2', $requisicoes[1]['chaveIdempotencia']);
    }

    public function test_replay_sem_segredo_marca_segredo_indisponivel(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-REPLAY-NAO-DEVE-VAZAR';
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais";

        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(
                200,
                ['dados' => ['client_id' => $clientId, 'client_secret' => $segredo]],
                ['Idempotent-Replay' => 'true'],
            ),
        );
        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, ['dados' => ['client_id' => $clientId, 'segredo_disponivel' => false]]),
        );
        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, ['dados' => ['client_id' => $clientId]]),
        );
        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, ['dados' => ['client_id' => $clientId, 'client_secret' => $segredo, 'segredo_disponivel' => false]]),
        );

        $replay = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:replay', 'neurabar-integracao', ['notas:emitir']);
        $explicito = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:false', 'neurabar-integracao', ['notas:emitir']);
        $ausente = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:ausente', 'neurabar-integracao', ['notas:emitir']);
        $flagFalse = $this->api()->criarCredencial($organizacaoUuid, 'neurabar:cred:flag-false', 'neurabar-integracao', ['notas:emitir']);

        foreach ([$replay, $explicito, $ausente, $flagFalse] as $resultado) {
            $this->assertFalse($resultado['segredo_disponivel']);
            $this->assertNull($resultado['client_secret']);
            $this->assertSame($clientId, $resultado['client_id']);
        }
    }

    public function test_rotacao_envia_chave_e_extrai_segredo(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-ROTACIONADO-XYZ';
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao";

        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, ['client_id' => $clientId, 'client_secret' => $segredo, 'segredo_disponivel' => true]),
        );

        $resultado = $this->api()->rotacionarCredencial($organizacaoUuid, $clientId, 'neurabar:rot:venue:01J0');

        $this->assertSame(['client_secret' => $segredo, 'segredo_disponivel' => true], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
        $this->assertSame('neurabar:rot:venue:01J0', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame([], $requisicoes[0]['corpo']);
    }

    public function test_rotacao_replay_marca_segredo_indisponivel(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-ROTACAO-REPLAY-XYZ';
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao";

        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, [
                'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
            ], ['Idempotent-Replay' => 'true']),
        );
        $this->fake->responder(
            'POST',
            $caminho,
            new NotaFlowsResposta(200, ['segredo_disponivel' => false]),
        );

        $replay = $this->api()->rotacionarCredencial($organizacaoUuid, $clientId, 'neurabar:rot:replay-1');
        $semSegredo = $this->api()->rotacionarCredencial($organizacaoUuid, $clientId, 'neurabar:rot:replay-2');

        foreach ([$replay, $semSegredo] as $resultado) {
            $this->assertFalse($resultado['segredo_disponivel']);
            $this->assertNull($resultado['client_secret']);
        }
    }

    public function test_listar_credenciais_retorna_dados(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais";
        $item = [
            'client_id' => (string) Str::uuid(),
            'nome' => 'neurabar-integracao',
            'escopos' => ['notas:emitir'],
            'revogada_em' => null,
        ];

        $this->fake->responder('GET', $caminho, new NotaFlowsResposta(200, ['dados' => [$item]]));

        $this->assertSame([$item], $this->api()->listarCredenciais($organizacaoUuid));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('GET', $requisicoes[0]['metodo']);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
    }

    public function test_listar_organizacoes_pagina_ate_fim(): void
    {
        $uuid1 = (string) Str::uuid();
        $uuid2 = (string) Str::uuid();
        $uuid3 = (string) Str::uuid();
        $caminho = '/v1/revendedor/organizacoes';

        $this->fake->responder('GET', $caminho, new NotaFlowsResposta(200, [
            'dados' => [
                ['uuid' => $uuid1, 'estado' => 'ativa'],
                ['uuid' => $uuid2, 'estado' => 'suspensa'],
            ],
            'proximo_apos_id' => 10,
        ]));
        $this->fake->responder('GET', $caminho, new NotaFlowsResposta(200, [
            'dados' => [
                ['uuid' => $uuid3, 'estado' => 'encerrada'],
            ],
            'proximo_apos_id' => null,
        ]));

        $lista = $this->api()->listarOrganizacoes();

        $this->assertCount(3, $lista);
        $this->assertSame([$uuid1, $uuid2, $uuid3], array_column($lista, 'uuid'));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('GET', $requisicoes[0]['metodo']);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
    }

    public function test_provisionar_sem_uuid_falha_fechado(): void
    {
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['estado' => 'ativa'],
        ]));
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['uuid' => 'nao-e-uuid', 'estado' => 'ativa'],
        ]));
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['uuid' => (string) Str::uuid()],
        ]));

        foreach (['sem-uuid', 'uuid-invalido', 'sem-estado'] as $indice => $caso) {
            try {
                $this->api()->provisionar('neurabar:org:teste-'.$indice, ['nome' => 'X']);
                $this->fail("Esperava NotaFlowsProtocoloException em {$caso}.");
            } catch (NotaFlowsProtocoloException $e) {
                $this->assertSame('resposta_invalida', $e->codigo());
            }
        }
    }

    public function test_uuid_invalido_nao_envia_requisicao(): void
    {
        $uuid = (string) Str::uuid();
        $casos = [
            fn () => $this->api()->criarCredencial('nao-uuid', 'chave-valida-123', 'nome', ['notas:emitir']),
            fn () => $this->api()->listarCredenciais('nao-uuid'),
            fn () => $this->api()->rotacionarCredencial('nao-uuid', $uuid, 'chave-valida-123'),
            fn () => $this->api()->rotacionarCredencial($uuid, 'nao-uuid', 'chave-valida-123'),
            fn () => $this->api()->encerrarVinculo('nao-uuid'),
        ];

        foreach ($casos as $indice => $caso) {
            try {
                $caso();
                $this->fail("Esperava NotaFlowsRequisicaoInvalidaException no caso {$indice}.");
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('requisicao_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_listagem_limita_paginas(): void
    {
        $caminho = '/v1/revendedor/organizacoes';

        for ($pagina = 1; $pagina <= 51; $pagina++) {
            $this->fake->responder('GET', $caminho, new NotaFlowsResposta(200, [
                'dados' => [],
                'proximo_apos_id' => $pagina,
            ]));
        }

        try {
            $this->api()->listarOrganizacoes();
            $this->fail('Esperava NotaFlowsProtocoloException ao exceder o limite de páginas.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $this->assertCount(50, $this->fake->requisicoes());
    }

    public function test_encerrar_vinculo_404_e_idempotente(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/vinculo";

        $this->fake->responder(
            'DELETE',
            $caminho,
            new NotaFlowsNaoEncontradoException(
                'NotaFlows 404 organizacao_nao_autorizada: Organização sem vínculo.',
                404,
                'organizacao_nao_autorizada',
                'Organização sem vínculo.',
            ),
        );

        $this->api()->encerrarVinculo($organizacaoUuid);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('DELETE', $requisicoes[0]['metodo']);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
    }

    public function test_encerrar_vinculo_404_outro_codigo_propaga(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/vinculo";

        $this->fake->responder(
            'DELETE',
            $caminho,
            new NotaFlowsNaoEncontradoException(
                'NotaFlows 404 outra_coisa: Outro erro.',
                404,
                'outra_coisa',
                'Outro erro.',
            ),
        );

        try {
            $this->api()->encerrarVinculo($organizacaoUuid);
            $this->fail('Esperava NotaFlowsNaoEncontradoException.');
        } catch (NotaFlowsNaoEncontradoException $e) {
            $this->assertSame('outra_coisa', $e->codigo());
        }
    }

    public function test_encerrar_vinculo_204_retorna_sem_erro(): void
    {
        $organizacaoUuid = (string) Str::uuid();
        $caminho = "/v1/organizacoes/{$organizacaoUuid}/vinculo";

        $this->fake->responder('DELETE', $caminho, new NotaFlowsResposta(204, []));

        $this->api()->encerrarVinculo($organizacaoUuid);

        $this->assertCount(1, $this->fake->requisicoes());
    }
}
