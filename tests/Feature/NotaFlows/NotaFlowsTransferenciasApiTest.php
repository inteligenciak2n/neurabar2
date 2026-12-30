<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsTransferenciasApi;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotaFlowsTransferenciasApiTest extends TestCase
{
    private const DOCUMENTO = '11222333000181';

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

    private function api(): NotaFlowsTransferenciasApi
    {
        return $this->app->make(NotaFlowsTransferenciasApi::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function recurso(array $overrides = []): array
    {
        return array_merge([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'estado' => 'solicitada',
            'documento' => self::DOCUMENTO,
            'escopos' => ['organizacoes:provisionar', 'notas:emitir'],
            'webhook_url' => null,
            'motivo_recusa' => null,
            'expira_em' => '2026-12-31T12:00:00-03:00',
            'criada_em' => '2026-12-28T12:00:00-03:00',
            'encerrada_em' => null,
        ], $overrides);
    }

    public function test_solicitar_envia_somente_documento_e_escopos_com_chave(): void
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => $this->recurso(['uuid' => $uuid]),
        ]));

        $escopos = ['organizacoes:provisionar', 'notas:emitir', 'webhooks:gerir'];
        $retorno = $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, $escopos);

        $this->assertSame([
            'uuid' => $uuid,
            'estado' => 'solicitada',
            'motivo_recusa' => null,
            'expira_em' => '2026-12-31T12:00:00-03:00',
            'criada_em' => '2026-12-28T12:00:00-03:00',
            'encerrada_em' => null,
            'segredo_assinatura' => null,
        ], $retorno);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $requisicao = $requisicoes[0];

        $this->assertSame('revendedor', $requisicao['principal']);
        $this->assertSame('POST', $requisicao['metodo']);
        $this->assertSame('/v1/transferencias', $requisicao['caminho']);
        $this->assertSame(['documento' => self::DOCUMENTO, 'escopos' => $escopos], $requisicao['corpo']);
        $this->assertSame('neurabar:transf:venue-1:11222333000181:1', $requisicao['chaveIdempotencia']);
        $this->assertArrayNotHasKey('webhook_url', $requisicao['corpo']);
    }

    public function test_replay_200_e_aceito(): void
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(
            200,
            ['dados' => $this->recurso(['uuid' => $uuid, 'estado' => 'consentida'])],
            ['Idempotent-Replay' => 'true'],
        ));

        $retorno = $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir']);

        $this->assertSame($uuid, $retorno['uuid']);
        $this->assertSame('consentida', $retorno['estado']);
    }

    public function test_consultar_normaliza_campos(): void
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/transferencias/'.$uuid, new NotaFlowsResposta(200, [
            'dados' => $this->recurso([
                'uuid' => $uuid,
                'estado' => 'recusada',
                'motivo_recusa' => 'contrato_em_vigor',
                'expira_em' => '2026-12-31T12:00:00-03:00',
                'criada_em' => '2026-12-28T12:00:00-03:00',
                'encerrada_em' => '2026-12-29T09:30:00-03:00',
            ]),
        ]));

        $retorno = $this->api()->consultar($uuid);

        $this->assertSame('recusada', $retorno['estado']);
        $this->assertSame('contrato_em_vigor', $retorno['motivo_recusa']);
        $this->assertSame('2026-12-31T12:00:00-03:00', $retorno['expira_em']);
        $this->assertSame('2026-12-28T12:00:00-03:00', $retorno['criada_em']);
        $this->assertSame('2026-12-29T09:30:00-03:00', $retorno['encerrada_em']);
        $this->assertArrayNotHasKey('documento', $retorno);

        $requisicao = $this->fake->requisicoes()[0];
        $this->assertSame('GET', $requisicao['metodo']);
        $this->assertSame('/v1/transferencias/'.$uuid, $requisicao['caminho']);
        $this->assertNull($requisicao['chaveIdempotencia']);
    }

    public function test_consultar_aceita_recurso_na_raiz(): void
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/transferencias/'.$uuid, new NotaFlowsResposta(
            200,
            $this->recurso(['uuid' => $uuid, 'estado' => 'concluida', 'encerrada_em' => '2026-12-29T10:00:00-03:00']),
        ));

        $retorno = $this->api()->consultar($uuid);

        $this->assertSame('concluida', $retorno['estado']);
        $this->assertSame('2026-12-29T10:00:00-03:00', $retorno['encerrada_em']);
    }

    public function test_listar_pagina_por_apos_id_e_filtra_estado(): void
    {
        $uuid1 = (string) Str::uuid();
        $uuid2 = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/transferencias', new NotaFlowsResposta(200, [
            'dados' => [$this->recurso(['uuid' => $uuid1, 'estado' => 'solicitada'])],
            'proximo_apos_id' => 42,
        ]));
        $this->fake->responder('GET', '/v1/transferencias', new NotaFlowsResposta(200, [
            'dados' => [$this->recurso(['uuid' => $uuid2, 'estado' => 'solicitada', 'documento' => '99.888.777/0001-66'])],
            'proximo_apos_id' => null,
        ]));

        $itens = $this->api()->listar('solicitada');

        $this->assertCount(2, $itens);
        $this->assertSame($uuid1, $itens[0]['uuid']);
        $this->assertSame(self::DOCUMENTO, $itens[0]['documento']);
        $this->assertSame($uuid2, $itens[1]['uuid']);
        $this->assertSame('99.888.777/0001-66', $itens[1]['documento']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame(['estado' => 'solicitada'], $requisicoes[0]['consulta']);
        $this->assertSame(['estado' => 'solicitada', 'apos_id' => 42], $requisicoes[1]['consulta']);
    }

    public function test_consultar_valida_uuid(): void
    {
        try {
            $this->api()->consultar('nao-uuid');
            $this->fail('consultar aceitou UUID inválido.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('requisicao_invalida', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_solicitar_valida_documento(): void
    {
        foreach (['123', '1122233300018', '112223330001811', '1122233300018a', '', '11.222.333/0001-81'] as $documentoInvalido) {
            try {
                $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', $documentoInvalido, ['notas:emitir']);
                $this->fail("solicitar aceitou documento [{$documentoInvalido}].");
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('requisicao_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_resposta_sem_uuid_ou_estado_e_invalida(): void
    {
        $casos = [
            'sem uuid' => $this->recurso(['uuid' => null]),
            'uuid invalido' => $this->recurso(['uuid' => 'nao-uuid']),
            'sem estado' => $this->recurso(['estado' => null]),
            'estado vazio' => $this->recurso(['estado' => '   ']),
            'estado nao-string' => $this->recurso(['estado' => 123]),
        ];

        foreach ($casos as $nome => $recurso) {
            $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, ['dados' => $recurso]));

            try {
                $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir']);
                $this->fail("solicitar aceitou resposta inválida ({$nome}).");
            } catch (NotaFlowsProtocoloException $e) {
                $this->assertSame('resposta_invalida', $e->codigo());
                $this->assertSame(202, $e->status());
            }
        }
    }

    public function test_segredo_assinatura_e_devolvido_somente_no_202(): void
    {
        $segredo = 'SEGREDO-ASSINATURA-202-XYZ';

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => $this->recurso(),
            'segredo_assinatura' => $segredo,
        ]));

        $retorno = $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir']);

        $this->assertSame($segredo, $retorno['segredo_assinatura']);

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(
            200,
            ['dados' => $this->recurso(), 'segredo_disponivel' => false],
            ['Idempotent-Replay' => 'true'],
        ));

        $replay = $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir']);

        $this->assertNull($replay['segredo_assinatura']);
        $this->assertStringNotContainsString($segredo, (string) json_encode($replay));
    }

    public function test_solicitar_envia_webhook_url_somente_quando_informado(): void
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => $this->recurso(['uuid' => $uuid]),
        ]));

        $url = 'https://neurabar.test/api/notaflows/webhooks/transferencias/'.$uuid;
        $retorno = $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir'], $url);

        $this->assertArrayHasKey('webhook_url', $this->fake->requisicoes()[0]['corpo']);
        $this->assertSame($url, $this->fake->requisicoes()[0]['corpo']['webhook_url']);

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => $this->recurso(['uuid' => (string) Str::uuid()]),
        ]));

        $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:2', self::DOCUMENTO, ['notas:emitir']);

        $this->assertArrayNotHasKey('webhook_url', $this->fake->requisicoes()[1]['corpo']);
        $this->assertSame($uuid, $retorno['uuid']);
    }

    public function test_webhook_url_http_recusada(): void
    {
        try {
            $this->api()->solicitar(
                'neurabar:transf:venue-1:11222333000181:1',
                self::DOCUMENTO,
                ['notas:emitir'],
                'http://neurabar.test/api/notaflows/webhooks/transferencias/abc',
            );
            $this->fail('Esperava webhook_url_invalida.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('webhook_url_invalida', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_listar_limita_paginas(): void
    {
        $uuid = (string) Str::uuid();

        for ($pagina = 1; $pagina <= 50; $pagina++) {
            $this->fake->responder('GET', '/v1/transferencias', new NotaFlowsResposta(200, [
                'dados' => [$this->recurso(['uuid' => $uuid])],
                'proximo_apos_id' => $pagina,
            ]));
        }

        try {
            $this->api()->listar('solicitada');
            $this->fail('listar aceitou paginação infinita.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $this->assertCount(50, $this->fake->requisicoes());
    }

    public function test_listar_valida_itens(): void
    {
        $this->fake->responder('GET', '/v1/transferencias', new NotaFlowsResposta(200, [
            'dados' => [['uuid' => 'nao-uuid', 'estado' => 'solicitada']],
            'proximo_apos_id' => null,
        ]));

        try {
            $this->api()->listar('solicitada');
            $this->fail('listar aceitou item sem uuid válido.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }
    }

    public function test_conflitos_sao_propagados_tipados(): void
    {
        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_em_varejo: organização sem representante.',
            409,
            'organizacao_em_varejo',
            'organizacao_em_varejo',
        ));

        try {
            $this->api()->solicitar('neurabar:transf:venue-1:11222333000181:1', self::DOCUMENTO, ['notas:emitir']);
            $this->fail('conflito não foi propagado.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('organizacao_em_varejo', $e->codigo());
            $this->assertSame(409, $e->status());
        }
    }
}
