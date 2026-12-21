<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Comandos de operação do vínculo NotaFlows (T2.9).
 *
 * Referência do plano: ProvisionarNotaFlowsCommandTest.
 */
class ProvisionarNotaFlowsCommandTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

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
    private function criarVenueComOwner(array $atributos = []): array
    {
        $venue = Venue::factory()->create(array_merge([
            'name' => 'Bar CLI',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ], $atributos));

        $owner = User::factory()->create([
            'name' => 'Dono CLI',
            'email' => 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return [$venue, $owner];
    }

    private function criarVinculoAtivo(Venue $venue, string $segredo = 'SEGREDO-CLI-XYZ'): NotaFlowsOrganizacao
    {
        return NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => $segredo,
        ]);
    }

    public function test_provisiona_e_nao_imprime_segredo(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-CLI-NAO-IMPRIMIR-XYZ';

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['uuid' => $organizacaoUuid, 'estado' => 'ativa'],
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $exit = Artisan::call('notaflows:provisionar', ['venue' => $venue->id]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('estado: ativo', $saida);
        $this->assertStringContainsString('organizacao_uuid: '.$organizacaoUuid, $saida);
        $this->assertStringContainsString('credencial_client_id: '.$clientId, $saida);
        $this->assertStringNotContainsString($segredo, $saida);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($segredo, $vinculo->credencial_secret);
    }

    public function test_uuid_invalido_exit_1(): void
    {
        $exit = Artisan::call('notaflows:provisionar', ['venue' => 'nao-e-uuid']);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Invalid venue UUID', $saida);
        $this->assertStringNotContainsString('nao-e-uuid', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_venue_inexistente_exit_1(): void
    {
        $uuid = (string) Str::uuid();

        $exit = Artisan::call('notaflows:provisionar', ['venue' => $uuid]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Venue not found', $saida);
        $this->assertStringNotContainsString($uuid, $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_usuario_parcial_exit_1(): void
    {
        [$venue] = $this->criarVenueComOwner();

        $exit = Artisan::call('notaflows:provisionar', [
            'venue' => $venue->id,
            '--usuario-nome' => 'Ana',
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('usuario_inicial_ausente', $saida);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_usuario_override_e_usado(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Override CLI',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['uuid' => $organizacaoUuid, 'estado' => 'ativa'],
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => 'SEGREDO-CLI-OVERRIDE-XYZ'],
        ]));

        $exit = Artisan::call('notaflows:provisionar', [
            'venue' => $venue->id,
            '--usuario-nome' => 'Usuário CLI',
            '--usuario-email' => 'usuario.cli@example.com',
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(
            ['nome' => 'Usuário CLI', 'email' => 'usuario.cli@example.com'],
            $this->fake->requisicoes()[0]['corpo']['usuario_inicial'],
        );
    }

    public function test_erro_de_dominio_exit_1(): void
    {
        [$venue] = $this->criarVenueComOwner(['active' => false]);

        $exit = Artisan::call('notaflows:provisionar', ['venue' => $venue->id]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('codigo: venue_inativo', $saida);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_rotaciona_credencial_e_nao_imprime_segredo(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $segredoAntigo = 'SEGREDO-CLI-ROT-ANTIGO-XYZ';
        $segredoNovo = 'SEGREDO-CLI-ROT-NOVO-XYZ';
        $vinculo = $this->criarVinculoAtivo($venue, $segredoAntigo);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$vinculo->organizacao_uuid}/credenciais/{$vinculo->credencial_client_id}/rotacao",
            new NotaFlowsResposta(200, ['client_secret' => $segredoNovo, 'segredo_disponivel' => true]),
        );

        $exit = Artisan::call('notaflows:rotacionar-credencial', ['venue' => $venue->id]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('estado: ativo', $saida);
        $this->assertStringNotContainsString($segredoAntigo, $saida);
        $this->assertStringNotContainsString($segredoNovo, $saida);
        $this->assertSame($segredoNovo, $vinculo->fresh()->credencial_secret);
    }

    public function test_encerra_vinculo_com_force_e_nao_imprime_segredo(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $segredo = 'SEGREDO-CLI-ENCERRAR-XYZ';
        $vinculo = $this->criarVinculoAtivo($venue, $segredo);

        $this->fake->responder(
            'DELETE',
            "/v1/organizacoes/{$vinculo->organizacao_uuid}/vinculo",
            new NotaFlowsResposta(204, []),
        );

        $exit = Artisan::call('notaflows:encerrar-vinculo', [
            'venue' => $venue->id,
            '--force' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('estado: encerrado', $saida);
        $this->assertStringContainsString('credencial_client_id: -', $saida);
        $this->assertStringNotContainsString($segredo, $saida);
        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $vinculo->fresh()->estado);
        $this->assertNull($vinculo->fresh()->credencial_secret);
    }

    public function test_encerrar_sem_force_nao_interativo_exit_1(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $vinculo = $this->criarVinculoAtivo($venue);

        $exit = Artisan::call('notaflows:encerrar-vinculo', [
            'venue' => $venue->id,
            '--no-interaction' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--force', $saida);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->fresh()->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_encerrar_confirmado_interativamente(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $vinculo = $this->criarVinculoAtivo($venue);

        $this->fake->responder(
            'DELETE',
            "/v1/organizacoes/{$vinculo->organizacao_uuid}/vinculo",
            new NotaFlowsResposta(204, []),
        );

        $this->artisan('notaflows:encerrar-vinculo', ['venue' => $venue->id])
            ->expectsConfirmation('Encerrar o vínculo NotaFlows deste venue?', 'yes')
            ->assertExitCode(0);

        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $vinculo->fresh()->estado);
    }
}
