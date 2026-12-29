<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\IniciarTransferenciaNotaFlowsAction;
use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Actions\NotaFlows\ReconciliarOrganizacoesNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class GatilhoTransferenciaProvisionamentoTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

    private const DOCUMENTO = '11222333000181';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    /**
     * @return array{0: Venue, 1: User}
     */
    private function criarVenueComOwner(): array
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Gatilho',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Dono Gatilho',
            'email' => 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return [$venue, $owner];
    }

    private function provisionar(): ProvisionarOrganizacaoNotaFlowsAction
    {
        return $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class);
    }

    private function responderConflitoDuplicado(): void
    {
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_documento_duplicado: Já existe organização ativa com este documento.',
            409,
            'organizacao_documento_duplicado',
            'Documento de organização duplicado',
        ));
    }

    private function responderTransferenciaSolicitada(): string
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => [
                'uuid' => $uuid,
                'estado' => 'solicitada',
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'webhook_url' => null,
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->toIso8601String(),
                'encerrada_em' => null,
            ],
        ]));

        return $uuid;
    }

    public function test_409_duplicado_dispara_pedido(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $this->responderConflitoDuplicado();
        $uuid = $this->responderTransferenciaSolicitada();

        try {
            $this->provisionar()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame(self::DOCUMENTO, $transferencia->documento);
        $this->assertSame(1, $transferencia->tentativa);
        $this->assertSame($uuid, $transferencia->transferencia_uuid);
        $this->assertSame(config('notaflows.escopos_vinculo'), $transferencia->escopos);
        $this->assertSame(
            'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            $transferencia->chave_idempotencia,
        );

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $vinculo->estado);
        $this->assertNull($vinculo->organizacao_uuid);
        $this->assertNull($vinculo->ultimo_erro_codigo);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/organizacoes', $requisicoes[0]['caminho']);
        $this->assertSame('neurabar:org:'.$venue->id, $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('POST', $requisicoes[1]['metodo']);
        $this->assertSame('/v1/transferencias', $requisicoes[1]['caminho']);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame([
            'documento' => self::DOCUMENTO,
            'escopos' => config('notaflows.escopos_vinculo'),
            'webhook_url' => 'https://neurabar.test/api/notaflows/webhooks/transferencias/'.$transferencia->id,
        ], $requisicoes[1]['corpo']);
    }

    public function test_corpo_do_post_tem_webhook_url_quando_habilitado(): void
    {
        config(['notaflows.webhook.base_url' => 'https://neurabar.test']);

        [$venue] = $this->criarVenueComOwner();
        $this->responderConflitoDuplicado();
        $this->responderTransferenciaSolicitada();

        try {
            $this->provisionar()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $requisicao = $this->fake->requisicoes()[1];

        $this->assertTrue($transferencia->webhook_habilitado);
        $this->assertSame(
            'https://neurabar.test/api/notaflows/webhooks/transferencias/'.$transferencia->id,
            $requisicao['corpo']['webhook_url'] ?? null,
        );
    }

    public function test_corpo_do_post_nao_tem_webhook_url(): void
    {
        config(['notaflows.webhook.base_url' => null]);

        [$venue] = $this->criarVenueComOwner();
        $this->responderConflitoDuplicado();
        $this->responderTransferenciaSolicitada();

        try {
            $this->provisionar()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $requisicao = $this->fake->requisicoes()[1];

        $this->assertFalse($transferencia->webhook_habilitado);
        $this->assertArrayNotHasKey('webhook_url', $requisicao['corpo']);
        $this->assertStringNotContainsString('webhook_url', (string) json_encode($requisicao['corpo']));
        $this->assertSame(['documento', 'escopos'], array_keys($requisicao['corpo']));
    }

    public function test_provisionar_com_pedido_aberto_nao_chama_o_provedor(): void
    {
        [$venue] = $this->criarVenueComOwner();

        NotaFlowsOrganizacao::factory()->pendente()->create([
            'venue_id' => $venue->id,
            'escopos' => config('notaflows.escopos_vinculo'),
        ]);
        NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $venue->id,
            'documento' => self::DOCUMENTO,
        ]);

        try {
            $this->provisionar()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $vinculo->estado);
        $this->assertNull($vinculo->ultimo_erro_codigo);
        $this->assertSame(1, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());
    }

    public function test_lock_real_do_vinculo_e_da_transferencia_nao_trava(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $this->responderTransferenciaSolicitada();

        $lockVinculo = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $this->assertTrue($lockVinculo->get());

        try {
            // Ordem vinculo -> transferencia: com o lock do vínculo adquirido, Iniciar adquire o seu próprio.
            $transferencia = $this->app->make(IniciarTransferenciaNotaFlowsAction::class)
                ->execute($venue, self::DOCUMENTO);

            $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
            $this->assertSame($venue->id, $transferencia->venue_id);
        } finally {
            $lockVinculo->release();
        }

        $lockTransferencia = Cache::lock('notaflows:transferencia:'.$venue->id, 60);
        $this->assertTrue($lockTransferencia->get());
        $lockTransferencia->release();
    }

    public function test_reconciliar_ignora_vinculo_pendente_com_pedido_aberto(): void
    {
        [$venue] = $this->criarVenueComOwner();

        $vinculo = NotaFlowsOrganizacao::factory()->pendente()->create([
            'venue_id' => $venue->id,
            'escopos' => config('notaflows.escopos_vinculo'),
        ]);
        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $venue->id,
            'documento' => self::DOCUMENTO,
        ]);

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [],
            'proximo_apos_id' => null,
        ]));

        $resultado = $this->app->make(ReconciliarOrganizacoesNotaFlowsAction::class)->execute();

        $this->assertSame(0, $resultado['atualizadas']);
        $this->assertSame([], $resultado['divergencias']);
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $vinculo->fresh()->estado);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->fresh()->estado);
        $this->assertNull($transferencia->fresh()->retomada_em);
    }
}
