<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Validação da definição do CSC (T3.3, D7).
 *
 * Referência do plano: SetVenueFiscalCscRequestTest.
 */
class SetVenueFiscalCscRequestTest extends TestCase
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
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    /**
     * @return array{0: Venue, 1: VenueFiscalSettings}
     */
    private function venueComModuloEFiscal(): array
    {
        $venue = Venue::factory()->create([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);

        $this->loginAs(UserRole::Owner, $venue);

        CorporationModule::factory()->create([
            'corporation_id' => $venue->corporation_id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);
        VenueModule::factory()->create([
            'venue_id' => $venue->id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);

        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ]);

        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);

        Cache::flush();

        return [$venue, $settings];
    }

    public function test_limites(): void
    {
        [$venue, $settings] = $this->venueComModuloEFiscal();

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '1234567',
            'csc_codigo' => 'CODIGO',
        ])->assertSessionHasErrors('csc_id');

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '12-34',
            'csc_codigo' => 'CODIGO',
        ])->assertSessionHasErrors('csc_id');

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '123456',
            'csc_codigo' => str_repeat('A', 65),
        ])->assertSessionHasErrors('csc_codigo');

        $this->assertSame([], $this->fake->requisicoes());

        $referencia = (string) $settings->emitente_referencia;
        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsResposta(204, []));

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '123456',
            'csc_codigo' => 'CODIGO-VALIDO-XYZ',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('123456', $settings->fresh()->csc_id);
    }

    public function test_csc_codigo_nao_volta_no_flash(): void
    {
        $this->venueComModuloEFiscal();

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => 'ID-INVALIDO-LONGO',
            'csc_codigo' => 'CSCSENTINELA',
        ])->assertSessionHasErrors('csc_id');

        $old = session()->getOldInput();
        $this->assertArrayNotHasKey('csc_codigo', $old);
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertStringNotContainsString('CSCSENTINELA', (string) json_encode($old));
    }
}
