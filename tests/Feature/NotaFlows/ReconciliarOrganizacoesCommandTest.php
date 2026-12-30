<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Reconciliação com GET /v1/revendedor/organizacoes (T2.8).
 *
 * Referência do plano: ReconciliarOrganizacoesCommandTest.
 */
class ReconciliarOrganizacoesCommandTest extends TestCase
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
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    /**
     * @param  list<array<string, mixed>>  $dados
     */
    private function responderLista(array $dados, mixed $proximo = null): void
    {
        $this->fake->responder(
            'GET',
            '/v1/revendedor/organizacoes',
            new NotaFlowsResposta(200, ['dados' => $dados, 'proximo_apos_id' => $proximo]),
        );
    }

    /**
     * @return array{0: Venue, 1: NotaFlowsOrganizacao}
     */
    private function criarVinculo(string $estadoFactory = 'ativo', ?string $organizacaoUuid = null, array $overrides = []): array
    {
        $venue = Venue::factory()->create();

        $vinculo = NotaFlowsOrganizacao::factory()->{$estadoFactory}()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid ?? (string) Str::uuid(),
        ], $overrides));

        return [$venue, $vinculo];
    }

    public function test_suspensa_remota_vira_suspenso_local(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');

        $this->responderLista([['uuid' => $vinculo->organizacao_uuid, 'estado' => 'suspensa']]);

        $this->artisan('notaflows:reconciliar')->assertExitCode(0);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Suspenso, $linha->estado);
        $this->assertSame('suspensa', $linha->estado_remoto);
        $this->assertNotNull($linha->ultima_reconciliacao_em);

        $auditoria = AuditLog::query()->where('action', 'notaflows.vinculo.reconciliado')->first();
        $this->assertNotNull($auditoria);
        $this->assertEqualsCanonicalizing(
            ['estado', 'organizacao_uuid', 'credencial_client_id'],
            array_keys($auditoria->after),
        );
        $this->assertCount(3, $auditoria->after);
    }

    public function test_reativada_remota_volta_a_ativo(): void
    {
        [, $vinculo] = $this->criarVinculo('suspenso');

        $this->responderLista([['uuid' => $vinculo->organizacao_uuid, 'estado' => 'ativa']]);

        $this->artisan('notaflows:reconciliar')->assertExitCode(0);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame('ativa', $linha->estado_remoto);
    }

    public function test_encerrada_remota_apaga_credencial_local(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');

        $this->assertNotNull($vinculo->credencial_secret);

        $this->responderLista([['uuid' => $vinculo->organizacao_uuid, 'estado' => 'encerrada']]);

        $this->artisan('notaflows:reconciliar')->assertExitCode(0);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $linha->estado);
        $this->assertSame('encerrada', $linha->estado_remoto);
        $this->assertNull($linha->credencial_secret);
        $this->assertNull($linha->credencial_client_id);
        $this->assertNotNull($linha->encerrado_em);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertSame('encerrado', $cru->estado);
        $this->assertNull($cru->credencial_secret);
        $this->assertNull($cru->credencial_client_id);
    }

    public function test_remota_sem_vinculo_e_reportada_com_exit_2(): void
    {
        $uuidRemota = (string) Str::uuid();

        $this->responderLista([['uuid' => $uuidRemota, 'estado' => 'ativa']]);

        $exit = Artisan::call('notaflows:reconciliar');
        $saida = Artisan::output();

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('remota_sem_vinculo', $saida);
        $this->assertStringContainsString($uuidRemota, $saida);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_paginacao_completa(): void
    {
        [, $suspenso] = $this->criarVinculo('ativo');
        [, $estavel] = $this->criarVinculo('ativo');

        $this->responderLista([
            ['uuid' => $estavel->organizacao_uuid, 'estado' => 'ativa'],
        ], 7);
        $this->responderLista([
            ['uuid' => $suspenso->organizacao_uuid, 'estado' => 'suspensa'],
        ], null);

        $this->artisan('notaflows:reconciliar')->assertExitCode(0);

        $this->assertSame(NotaFlowsVinculoEstado::Suspenso, $suspenso->fresh()->estado);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $estavel->fresh()->estado);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_schedule_registrado(): void
    {
        Artisan::call('schedule:list');
        $saida = Artisan::output();

        $this->assertStringContainsString('notaflows:reconciliar', $saida);
        $this->assertMatchesRegularExpression('/0\s+6\s+\*\s+\*\s+\*/', $saida);
    }

    public function test_falha_da_api_nao_altera_nada(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');

        $this->fake->responder(
            'GET',
            '/v1/revendedor/organizacoes',
            new NotaFlowsAcessoNegadoException(
                'NotaFlows 403 revendedor_suspenso: Revendedor suspenso.',
                403,
                'revendedor_suspenso',
                'Revendedor suspenso.',
            ),
        );

        $this->artisan('notaflows:reconciliar')
            ->expectsOutputToContain('revendedor_suspenso')
            ->assertExitCode(1);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame('ativa', $linha->estado_remoto);
        $this->assertNull($linha->ultima_reconciliacao_em);
        $this->assertNotNull($linha->credencial_secret);
    }

    public function test_lista_vazia_nao_derruba_vinculos(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');
        $segredo = $vinculo->credencial_secret;

        $this->responderLista([]);

        $exit = Artisan::call('notaflows:reconciliar');
        $saida = Artisan::output();

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('vinculo_sem_remota', $saida);
        $this->assertStringContainsString($vinculo->organizacao_uuid, $saida);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame('ativa', $linha->estado_remoto);
        $this->assertSame($segredo, $linha->credencial_secret);
        $this->assertNull($linha->ultima_reconciliacao_em);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->value('credencial_secret');
        $this->assertSame($segredo, Crypt::decryptString($cru));
    }

    public function test_reconciliar_pula_vinculo_travado(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');

        $this->responderLista([['uuid' => $vinculo->organizacao_uuid, 'estado' => 'suspensa']]);

        $lock = Cache::lock('notaflows:vinculo:'.$vinculo->venue_id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('notaflows:reconciliar')
                ->expectsOutputToContain('atualizadas: 0')
                ->assertExitCode(0);
        } finally {
            $lock->release();
        }

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->fresh()->estado);
    }

    public function test_estado_remoto_desconhecido_nao_muda_estado(): void
    {
        [, $vinculo] = $this->criarVinculo('ativo');

        $this->responderLista([['uuid' => $vinculo->organizacao_uuid, 'estado' => 'em_transicao']]);

        $this->artisan('notaflows:reconciliar')
            ->expectsOutputToContain('estado_remoto_desconhecido')
            ->assertExitCode(2);

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame('em_transicao', $linha->estado_remoto);
        $this->assertNotNull($linha->ultima_reconciliacao_em);
    }

    public function test_vinculo_criado_sem_remota_e_reportado(): void
    {
        [, $vinculo] = $this->criarVinculo('organizacaoCriada');

        $this->responderLista([]);

        $exit = Artisan::call('notaflows:reconciliar');
        $saida = Artisan::output();

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('vinculo_sem_remota', $saida);
        $this->assertStringContainsString($vinculo->organizacao_uuid, $saida);

        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $vinculo->fresh()->estado);
    }

    public function test_ignora_pendente_e_encerrado(): void
    {
        $this->criarVinculo('pendente');
        $this->criarVinculo('encerrado');

        $this->responderLista([]);

        $this->artisan('notaflows:reconciliar')
            ->expectsOutputToContain('divergencias: 0')
            ->assertExitCode(0);
    }
}
