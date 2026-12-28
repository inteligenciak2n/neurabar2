<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\ProfileEnum;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Http\Controllers\Platform\VenueNotaFlowsController;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Corporation;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Backoffice do vínculo NotaFlows por venue (T2.9, D12).
 *
 * Referência do plano: VenueNotaFlowsControllerTest.
 */
class VenueNotaFlowsControllerTest extends TestCase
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
     * @return array{0: Venue, 1: Corporation}
     */
    private function criarVenueComOwner(array $atributos = []): array
    {
        $venue = Venue::factory()->create(array_merge([
            'name' => 'Bar HTTP',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ], $atributos));

        $owner = User::factory()->create([
            'name' => 'Dono HTTP',
            'email' => 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return [$venue, $venue->corporation];
    }

    private function criarVinculoAtivo(Venue $venue, string $segredo = 'SEGREDO-HTTP-XYZ', array $overrides = []): NotaFlowsOrganizacao
    {
        return NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => $segredo,
        ], $overrides));
    }

    private function plataforma(ProfileEnum $perfil): User
    {
        return User::factory()->create(['profile' => $perfil]);
    }

    public function test_show_nao_expoe_segredo(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $segredo = 'SEGREDO-HTTP-NAO-VAZA-XYZ';
        $vinculo = $this->criarVinculoAtivo($venue, $segredo);

        $response = $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Platform/Corporations/Venues/NotaFlows/Show')
            ->where('estado', 'ativo')
            ->where('estado_remoto', 'ativa')
            ->where('organizacao_uuid', $vinculo->organizacao_uuid)
            ->where('credencial_client_id', $vinculo->credencial_client_id)
            ->where('ultimo_erro_codigo', null)
            ->missing('credencial_secret')
        );

        $this->assertStringNotContainsString($segredo, $response->getContent());
        $this->assertStringNotContainsString('credencial_secret', $response->getContent());
    }

    public function test_show_sem_vinculo_permite_provisionar(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $response = $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Platform/Corporations/Venues/NotaFlows/Show')
            ->where('estado', null)
            ->where('escopos', [])
            ->where('pode_provisionar', true)
            ->where('pode_rotacionar', false)
            ->where('pode_encerrar', false)
        );
    }

    public function test_provisionar_via_http_chega_a_ativo(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-HTTP-PROVISIONAR-XYZ';

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'dados' => ['uuid' => $organizacaoUuid, 'estado' => 'ativa'],
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $response = $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]), []);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertCount(2, $this->fake->requisicoes());

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->value('credencial_secret');
        $this->assertNotSame($segredo, $cru);
        $this->assertStringNotContainsString($segredo, (string) $response->getContent());
    }

    public function test_rotacionar_e_encerrar_via_http(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $vinculo = $this->criarVinculoAtivo($venue, 'SEGREDO-HTTP-ANTIGO-XYZ');
        $segredoNovo = 'SEGREDO-HTTP-NOVO-XYZ';

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$vinculo->organizacao_uuid}/credenciais/{$vinculo->credencial_client_id}/rotacao",
            new NotaFlowsResposta(200, [
                'client_id' => $vinculo->credencial_client_id,
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.rotacionar', [$corporation, $venue]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($segredoNovo, $vinculo->fresh()->credencial_secret);
        $this->assertNotNull($vinculo->fresh()->credencial_rotacionada_em);

        $this->fake->responder(
            'DELETE',
            "/v1/organizacoes/{$vinculo->organizacao_uuid}/vinculo",
            new NotaFlowsResposta(204, []),
        );

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.encerrar', [$corporation, $venue]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $encerrado = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $encerrado->estado);
        $this->assertNull($encerrado->credencial_secret);
        $this->assertNull($encerrado->credencial_client_id);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertNull($cru->credencial_secret);
        $this->assertNull($cru->credencial_client_id);
    }

    public function test_reconciliar_via_http_reporta_divergencias(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        $uuidRemota = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [['uuid' => $uuidRemota, 'estado' => 'ativa']],
            'proximo_apos_id' => null,
        ]));

        $response = $this->actingAs($admin)
            ->post(route('platform.notaflows.reconciliar'));

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertStringContainsString('0 updated', (string) session('success'));
        $this->assertStringContainsString('1 divergences', (string) session('success'));
    }

    public function test_revendedor_suspenso_exibe_alerta(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $vinculo = $this->criarVinculoAtivo($venue);
        $vinculo->forceFill(['ultimo_erro_codigo' => 'revendedor_suspenso'])->save();

        $response = $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('ultimo_erro_codigo', 'revendedor_suspenso')
        );
        $this->assertStringContainsString('revendedor_suspenso', (string) $response->getContent());

        $componente = (string) file_get_contents(resource_path('js/Pages/Platform/Corporations/Venues/NotaFlows/Show.vue'));
        $this->assertStringContainsString('NotaFlows reseller suspended', $componente);
        $this->assertStringContainsString("'revendedor_suspenso'", $componente);
    }

    public function test_nao_platform_nao_acessa(): void
    {
        $usuario = User::factory()->create(['profile' => ProfileEnum::Client]);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($usuario)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]))
            ->assertForbidden();

        $this->actingAs($usuario)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]))
            ->assertForbidden();
    }

    public function test_finance_so_le_nao_age(): void
    {
        $finance = $this->plataforma(ProfileEnum::Finance);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($finance)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('pode_provisionar', false)
                ->where('pode_rotacionar', false)
                ->where('pode_encerrar', false)
            );

        $this->actingAs($finance)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]))
            ->assertForbidden();

        $this->actingAs($finance)
            ->post(route('platform.corporations.venues.notaflows.rotacionar', [$corporation, $venue]))
            ->assertForbidden();

        $this->actingAs($finance)
            ->post(route('platform.corporations.venues.notaflows.encerrar', [$corporation, $venue]))
            ->assertForbidden();

        $this->actingAs($finance)
            ->post(route('platform.notaflows.reconciliar'))
            ->assertForbidden();

        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_registration_le_status(): void
    {
        $registration = $this->plataforma(ProfileEnum::Registration);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($registration)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]))
            ->assertOk();
    }

    public function test_venue_de_outra_corporation_404(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue] = $this->criarVenueComOwner();
        $outraCorporation = Corporation::factory()->create();

        $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$outraCorporation, $venue]))
            ->assertNotFound();

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$outraCorporation, $venue]))
            ->assertNotFound();
    }

    public function test_usuario_email_invalido_422(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($admin)
            ->postJson(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]), [
                'usuario_nome' => 'Ana',
                'usuario_email' => 'email-invalido',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('usuario_email');

        $this->actingAs($admin)
            ->postJson(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]), [
                'usuario_nome' => 'Ana',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('usuario_email');

        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_mensagens_amigaveis_de_codigos_novos(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);

        // email_dominio_do_representante (validação local RD20)
        config(['notaflows.dominios_email_representante' => ['neurabar.com']]);
        $venueEmail = Venue::factory()->create([
            'name' => 'Bar Dominio',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);
        $owner = User::factory()->create(['email' => 'titular@neurabar.com']);
        $venueEmail->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$venueEmail->corporation, $venueEmail]), [])
            ->assertStatus(302)
            ->assertSessionHas('error', 'The initial user e-mail uses the reseller domain; provide the venue holder e-mail.')
            ->assertSessionHas('error_codigo', 'email_dominio_do_representante');

        config(['notaflows.dominios_email_representante' => []]);

        // vinculo_sem_escopo (403 do provedor na credencial)
        $organizacaoUuid = (string) Str::uuid();
        [$venueEscopo, $corporationEscopo] = $this->criarVenueComOwner();
        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venueEscopo->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);
        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsAcessoNegadoException(
                'NotaFlows 403 vinculo_sem_escopo: vínculo sem escopo.',
                403,
                'vinculo_sem_escopo',
                'Vínculo sem escopo.',
            ),
        );

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporationEscopo, $venueEscopo]), [])
            ->assertStatus(302)
            ->assertSessionHas('error', 'NotaFlows link lacks the required scope; re-provision the organization link.')
            ->assertSessionHas('error_codigo', 'vinculo_sem_escopo');

        // organizacao_nao_resolvida (pedido concluido sem organização resolvível na retomada)
        [$venueRetomar, $corporationRetomar] = $this->criarVenueComOwner();
        NotaFlowsTransferencia::factory()->concluida()->create([
            'venue_id' => $venueRetomar->id,
            'venue_aberta_id' => $venueRetomar->id,
            'documento' => '11222333000181',
            'escopos' => config('notaflows.escopos_vinculo'),
            'retomada_em' => null,
        ]);
        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [],
            'proximo_apos_id' => null,
        ]));

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporationRetomar, $venueRetomar]), [])
            ->assertStatus(302)
            ->assertSessionHas('error', 'NotaFlows organization could not be resolved after the transfer.')
            ->assertSessionHas('error_codigo', 'organizacao_nao_resolvida');

        // transferencia_indisponivel (mapeamento no falhar; código de domínio sem gatilho HTTP direto)
        $controlador = $this->app->make(VenueNotaFlowsController::class);
        $metodoFalhar = new \ReflectionMethod($controlador, 'falhar');
        $metodoFalhar->setAccessible(true);
        $resposta = $metodoFalhar->invoke(
            $controlador,
            new NotaFlowsProvisionamentoException('Transfer unavailable.', 'transferencia_indisponivel'),
        );
        $this->assertSame('NotaFlows transfer is unavailable.', $resposta->getSession()->get('error'));
        $this->assertSame('transferencia_indisponivel', $resposta->getSession()->get('error_codigo'));
    }

    public function test_erro_de_dominio_vira_flash_sem_500(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner(['active' => false]);

        $response = $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]), []);

        $response->assertStatus(302);
        $response->assertSessionHas('error', 'Venue is inactive.');
        $response->assertSessionHas('error_codigo', 'venue_inativo');
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
        $this->assertSame([], $this->fake->requisicoes());
    }
}
