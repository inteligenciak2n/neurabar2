<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\ProfileEnum;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Corporation;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class VenueNotaFlowsTransferenciaControllerTest extends TestCase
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
     * @return array{0: Venue, 1: Corporation}
     */
    private function criarVenueComOwner(): array
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Transfer HTTP',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Dono HTTP',
            'email' => 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return [$venue, $venue->corporation];
    }

    private function plataforma(ProfileEnum $perfil): User
    {
        return User::factory()->create(['profile' => $perfil]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarTransferencia(Venue $venue, string $estado = 'solicitada', array $overrides = []): NotaFlowsTransferencia
    {
        return NotaFlowsTransferencia::factory()->create(array_merge([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1-segredo',
            'transferencia_uuid' => (string) Str::uuid(),
            'estado' => NotaFlowsTransferenciaEstado::from($estado),
            'escopos' => config('notaflows.escopos_vinculo'),
            'motivo_recusa' => null,
            'expira_em' => now()->addHours(72),
            'solicitada_em' => now(),
            'encerrada_em' => null,
            'retomada_em' => null,
            'proxima_consulta_em' => now()->addMinutes(5),
        ], $overrides));
    }

    public function test_show_expoe_pedido_sem_dados_sensiveis(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $transferencia = $this->criarTransferencia($venue, 'solicitada', [
            'tentativa' => 2,
            'ultimo_erro_codigo' => 'organizacao_em_varejo',
        ]);

        $outroVenue = Venue::factory()->create();
        $this->criarTransferencia($outroVenue, 'recusada', [
            'venue_aberta_id' => null,
            'motivo_recusa' => 'outro',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Platform/Corporations/Venues/NotaFlows/Show')
            ->where('transferencia.estado', 'solicitada')
            ->where('transferencia.motivo_recusa', null)
            ->where('transferencia.tentativa', 2)
            ->where('transferencia.aberta', true)
            ->where('transferencia.retomada', false)
            ->where('transferencia.ultimo_erro_codigo', 'organizacao_em_varejo')
            ->where('pode_verificar_transferencia', true)
            ->missing('transferencia.documento')
            ->missing('transferencia.transferencia_uuid')
            ->missing('transferencia.chave_idempotencia')
        );

        $conteudo = (string) $response->getContent();
        $this->assertStringNotContainsString(self::DOCUMENTO, $conteudo);
        $this->assertStringNotContainsString((string) $transferencia->transferencia_uuid, $conteudo);
        $this->assertStringNotContainsString((string) $transferencia->chave_idempotencia, $conteudo);
    }

    public function test_show_sem_pedido_expoe_transferencia_null(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($admin)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('transferencia', null)
                ->where('pode_verificar_transferencia', false)
            );
    }

    public function test_show_finance_le_sem_poder_verificar(): void
    {
        $finance = $this->plataforma(ProfileEnum::Finance);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $this->criarTransferencia($venue);

        $this->actingAs($finance)
            ->get(route('platform.corporations.venues.notaflows.show', [$corporation, $venue]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('transferencia.estado', 'solicitada')
                ->where('pode_verificar_transferencia', false)
            );
    }

    public function test_provisionar_com_409_duplicado_informa_sem_erro(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_documento_duplicado.',
            409,
            'organizacao_documento_duplicado',
            'Documento de organização duplicado',
        ));
        $transferUuid = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => [
                'uuid' => $transferUuid,
                'estado' => 'solicitada',
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->toIso8601String(),
                'encerrada_em' => null,
            ],
        ]));

        $response = $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.provisionar', [$corporation, $venue]), []);

        $response->assertStatus(302);
        $response->assertSessionHas('success', 'NotaFlows transfer request is in progress.');
        $response->assertSessionMissing('error');
        $response->assertSessionMissing('error_codigo');

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($transferUuid, $transferencia->transferencia_uuid);
    }

    public function test_verificar_avanca_o_pedido(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->fake->responder('GET', '/v1/transferencias/'.$transferencia->transferencia_uuid, new NotaFlowsResposta(200, [
            'dados' => [
                'uuid' => $transferencia->transferencia_uuid,
                'estado' => 'consentida',
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->subHour()->toIso8601String(),
                'encerrada_em' => null,
            ],
        ]));

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.transferencia.verificar', [$corporation, $venue]))
            ->assertStatus(302)
            ->assertSessionHas('success');

        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $transferencia->fresh()->estado);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_verificar_exige_superadmin(): void
    {
        foreach ([ProfileEnum::Finance, ProfileEnum::Registration] as $perfil) {
            $usuario = $this->plataforma($perfil);
            [$venue, $corporation] = $this->criarVenueComOwner();
            $transferencia = $this->criarTransferencia($venue, 'solicitada');

            $this->actingAs($usuario)
                ->post(route('platform.corporations.venues.notaflows.transferencia.verificar', [$corporation, $venue]))
                ->assertForbidden();

            $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->fresh()->estado);
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_venue_de_outra_corporation_retorna_404(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue] = $this->criarVenueComOwner();
        $this->criarTransferencia($venue, 'solicitada');
        $outraCorporation = Corporation::factory()->create();

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.transferencia.verificar', [$outraCorporation, $venue]))
            ->assertNotFound();

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_verificar_sem_pedido_aberto(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.transferencia.verificar', [$corporation, $venue]))
            ->assertStatus(302)
            ->assertSessionHas('error', 'NotaFlows transfer request was not found.')
            ->assertSessionHas('error_codigo', 'transferencia_inexistente');

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_verificar_erro_do_provedor_mostra_codigo(): void
    {
        $admin = $this->plataforma(ProfileEnum::SuperAdmin);
        [$venue, $corporation] = $this->criarVenueComOwner();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->fake->responder('GET', '/v1/transferencias/'.$transferencia->transferencia_uuid, new NotaFlowsServidorException(
            'NotaFlows 500 erro_interno.',
            500,
            'erro_interno',
            'Erro interno.',
        ));

        $this->actingAs($admin)
            ->post(route('platform.corporations.venues.notaflows.transferencia.verificar', [$corporation, $venue]))
            ->assertStatus(302)
            ->assertSessionHas('error', 'NotaFlows request failed.')
            ->assertSessionHas('error_codigo', 'erro_interno');

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
    }
}
