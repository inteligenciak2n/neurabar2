<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Combo;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * HTTP/rotas/tela do catálogo fiscal (T4.8, D12).
 *
 * Referência do plano: CatalogoFiscalControllerTest.
 */
class CatalogoFiscalControllerTest extends TestCase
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

    private function prepararVenue(
        UserRole $role = UserRole::Owner,
        bool $moduloAtivo = true,
        bool $comVinculo = true,
    ): Venue {
        $venue = Venue::factory()->create([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);

        $this->loginAs($role, $venue);

        if ($moduloAtivo) {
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
        }

        if ($comVinculo) {
            NotaFlowsOrganizacao::factory()->ativo()->create([
                'venue_id' => $venue->id,
                'organizacao_uuid' => (string) Str::uuid(),
                'credencial_client_id' => (string) Str::uuid(),
                'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
            ]);
        }

        Cache::flush();

        return $venue;
    }

    private function produtoDoVenue(Venue $venue, array $atributos = []): Product
    {
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $categoria = Category::factory()->create(['menu_id' => $menu->id]);

        return Product::factory()->create(array_merge([
            'category_id' => $categoria->id,
        ], $atributos));
    }

    private function produtoCompletoDoVenue(Venue $venue, ?string $nome = null): Product
    {
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $categoria = Category::factory()->create(['menu_id' => $menu->id]);

        return Product::factory()->comDadosFiscais()->create(array_merge(
            ['category_id' => $categoria->id],
            $nome !== null ? ['name' => $nome] : [],
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payloadPadroes(array $overrides = []): array
    {
        return array_merge([
            'ncm_padrao' => '21069090',
            'cfop_padrao' => '5102',
            'unidade_padrao' => 'UN',
            'origem_padrao' => 0,
            'csosn_padrao' => '102',
            'perfil_tributario_padrao' => 'padrao',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payloadItem(array $overrides = []): array
    {
        return array_merge([
            'ncm' => '22030000',
            'cfop' => '5405',
            'unidade' => 'CX',
            'origem' => 2,
            'csosn' => '400',
            'perfil_tributario' => 'monofasico_pis_cofins',
            'gtin' => '7891234567895',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payloadFiscal(array $overrides = []): array
    {
        return array_merge([
            'razao_social' => 'Bar Fiscal Ltda',
            'nome_fantasia' => 'Bar Fiscal',
            'inscricao_estadual' => '123456789',
            'crt' => 1,
            'regime_pis_cofins' => null,
            'uf' => 'SP',
            'codigo_municipio' => '3550308',
            'municipio' => 'São Paulo',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'complemento' => null,
            'cep' => '01001000',
            'telefone' => '11999999999',
            'serie_nfce' => 1,
            'ultimo_numero_nfce' => 0,
        ], $overrides);
    }

    public function test_index_renderiza_inertia_com_padroes_itens_e_pendencias(): void
    {
        $venue = $this->prepararVenue();
        VenueFiscalSettings::factory()->comPadroesDoCatalogo(null)->create([
            'venue_id' => $venue->id,
            'crt' => 1,
        ]);
        $produtoPendente = $this->produtoDoVenue($venue);
        $produtoCompleto = $this->produtoCompletoDoVenue($venue, 'Produto Completo');
        $comboPendente = Combo::factory()->create(['venue_id' => $venue->id]);

        $response = $this->get(route('settings.fiscal.catalogo.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Settings/FiscalCatalog')
            ->where('crt', 1)
            ->where('filtro_pendentes', false)
            ->where('pendencias.total', 2)
            ->where('pendencias.venue', [])
            ->where('padroes.cfop_padrao', '5102')
            ->where('padroes.unidade_padrao', 'UN')
            ->where('padroes.origem_padrao', 0)
            ->where('padroes.csosn_padrao', '102')
            ->where('padroes.perfil_tributario_padrao', 'padrao')
        );

        $props = $response->inertiaProps();

        $this->assertSame([
            'ncm_padrao', 'cfop_padrao', 'unidade_padrao',
            'origem_padrao', 'csosn_padrao', 'perfil_tributario_padrao',
        ], array_keys($props['padroes']));

        $this->assertCount(2, $props['produtos']['data']);

        $linha = collect($props['produtos']['data'])->firstWhere('id', $produtoPendente->id);
        $this->assertNotNull($linha);
        $this->assertSame([
            'id', 'nome', 'categoria', 'ativo', 'campos_pendentes',
            'ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario', 'gtin',
        ], array_keys($linha));
        $this->assertSame(['ncm'], $linha['campos_pendentes']);

        $linhaCompleta = collect($props['produtos']['data'])->firstWhere('id', $produtoCompleto->id);
        $this->assertNotNull($linhaCompleta);
        $this->assertSame([], $linhaCompleta['campos_pendentes']);

        $this->assertCount(1, $props['combos']['data']);
        $this->assertSame($comboPendente->id, $props['combos']['data'][0]['id']);
        $this->assertContains('ncm', $props['combos']['data'][0]['campos_pendentes']);
        $this->assertArrayNotHasKey('venue_id', $props['combos']['data'][0]);
    }

    public function test_index_filtra_pendentes(): void
    {
        $venue = $this->prepararVenue();
        VenueFiscalSettings::factory()->comPadroesDoCatalogo(null)->create([
            'venue_id' => $venue->id,
            'crt' => 1,
        ]);
        $produtoPendente = $this->produtoDoVenue($venue);
        $produtoCompleto = $this->produtoCompletoDoVenue($venue, 'Produto Completo');

        $response = $this->get(route('settings.fiscal.catalogo.index', ['pendentes' => 1]));

        $response->assertOk();
        $props = $response->inertiaProps();

        $this->assertTrue($props['filtro_pendentes']);
        $this->assertCount(1, $props['produtos']['data']);
        $this->assertSame($produtoPendente->id, $props['produtos']['data'][0]['id']);
        $this->assertDatabaseHas('products', ['id' => $produtoCompleto->id]);
    }

    public function test_papel_sem_permissao_recebe_403(): void
    {
        $venue = $this->prepararVenue(role: UserRole::Attendant);
        $produto = $this->produtoDoVenue($venue);

        $this->get(route('settings.fiscal.catalogo.index'))->assertStatus(403);
        $this->put(route('settings.fiscal.catalogo.padroes'), $this->payloadPadroes())->assertStatus(403);
        $this->put(route('settings.fiscal.catalogo.produtos.update', $produto), $this->payloadItem())->assertStatus(403);
        $this->put(route('settings.fiscal.catalogo.lote'), [
            'alvos' => [['tipo' => 'produto', 'id' => (string) $produto->id]],
            'campos' => ['cfop' => '5405'],
        ])->assertStatus(403);

        $this->assertNull($produto->fresh()->ncm);
    }

    public function test_modulo_inativo_bloqueia(): void
    {
        $this->prepararVenue(moduloAtivo: false);

        $this->get(route('settings.fiscal.catalogo.index'))->assertStatus(403);
        $this->put(route('settings.fiscal.catalogo.padroes'), $this->payloadPadroes())->assertStatus(403);
    }

    public function test_salva_padroes_do_venue(): void
    {
        $venue = $this->prepararVenue();

        $this->put(route('settings.fiscal.catalogo.padroes'), $this->payloadPadroes([
            'ncm_padrao' => '22030000',
            'cfop_padrao' => '5405',
            'unidade_padrao' => 'CX',
            'origem_padrao' => 1,
            'csosn_padrao' => '400',
            'perfil_tributario_padrao' => 'monofasico_pis_cofins',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();

        $this->assertSame('22030000', $settings->ncm_padrao);
        $this->assertSame('5405', $settings->cfop_padrao);
        $this->assertSame('CX', $settings->unidade_padrao);
        $this->assertSame(1, $settings->origem_padrao);
        $this->assertSame('400', $settings->csosn_padrao);
        $this->assertSame('monofasico_pis_cofins', $settings->perfil_tributario_padrao->value);
    }

    public function test_padroes_invalidos_retornam_422_por_campo(): void
    {
        $venue = $this->prepararVenue();

        $response = $this->putJson(route('settings.fiscal.catalogo.padroes'), $this->payloadPadroes([
            'cfop_padrao' => '6102',
        ]));

        $response->assertStatus(422)->assertJsonValidationErrors(['cfop_padrao']);

        $this->assertDatabaseMissing('venue_fiscal_settings', ['venue_id' => $venue->id]);
    }

    public function test_salva_dados_fiscais_do_produto(): void
    {
        $venue = $this->prepararVenue();
        $produto = $this->produtoDoVenue($venue);

        $this->put(route('settings.fiscal.catalogo.produtos.update', $produto), $this->payloadItem())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $recarregado = $produto->fresh();
        $this->assertSame('22030000', $recarregado->ncm);
        $this->assertSame('5405', $recarregado->cfop);
        $this->assertSame('CX', $recarregado->unidade);
        $this->assertSame(2, $recarregado->origem);
        $this->assertSame('400', $recarregado->csosn);
        $this->assertSame('monofasico_pis_cofins', $recarregado->perfil_tributario->value);
        $this->assertSame('7891234567895', $recarregado->gtin);
    }

    public function test_produto_com_cfop_interestadual_e_recusado(): void
    {
        $venue = $this->prepararVenue();
        $produto = $this->produtoDoVenue($venue);

        $response = $this->putJson(route('settings.fiscal.catalogo.produtos.update', $produto), $this->payloadItem([
            'cfop' => '6102',
        ]));

        $response->assertStatus(422)->assertJsonValidationErrors(['cfop']);

        $this->assertNull($produto->fresh()->cfop);
    }

    public function test_salva_dados_fiscais_do_combo(): void
    {
        $venue = $this->prepararVenue();
        $combo = Combo::factory()->create(['venue_id' => $venue->id]);

        $this->put(route('settings.fiscal.catalogo.combos.update', $combo), $this->payloadItem())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $recarregado = $combo->fresh();
        $this->assertSame('22030000', $recarregado->ncm);
        $this->assertSame('5405', $recarregado->cfop);
        $this->assertSame('monofasico_pis_cofins', $recarregado->perfil_tributario->value);
    }

    public function test_combo_de_outro_venue_retorna_404(): void
    {
        $this->prepararVenue();
        $outroVenue = Venue::factory()->create();
        $comboAlheio = Combo::factory()->create([
            'venue_id' => $outroVenue->id,
            'ncm' => null,
        ]);

        $this->put(route('settings.fiscal.catalogo.combos.update', $comboAlheio), $this->payloadItem())
            ->assertNotFound();

        $this->assertNull($comboAlheio->fresh()->ncm);
    }

    public function test_lote_aplica_campos_aos_alvos(): void
    {
        $venue = $this->prepararVenue();
        $produtoA = $this->produtoDoVenue($venue);
        $produtoB = $this->produtoDoVenue($venue);
        $combo = Combo::factory()->create(['venue_id' => $venue->id]);

        $this->put(route('settings.fiscal.catalogo.lote'), [
            'alvos' => [
                ['tipo' => 'produto', 'id' => (string) $produtoA->id],
                ['tipo' => 'produto', 'id' => (string) $produtoB->id],
                ['tipo' => 'combo', 'id' => (string) $combo->id],
            ],
            'campos' => ['cfop' => '5405'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('5405', $produtoA->fresh()->cfop);
        $this->assertSame('5405', $produtoB->fresh()->cfop);
        $this->assertSame('5405', $combo->fresh()->cfop);
    }

    public function test_lote_com_alvo_inexistente_nao_altera_nada(): void
    {
        $venue = $this->prepararVenue();
        $produtoA = $this->produtoCompletoDoVenue($venue);
        $produtoB = $this->produtoCompletoDoVenue($venue);

        $this->put(route('settings.fiscal.catalogo.lote'), [
            'alvos' => [
                ['tipo' => 'produto', 'id' => (string) $produtoA->id],
                ['tipo' => 'produto', 'id' => (string) Str::uuid()],
                ['tipo' => 'produto', 'id' => (string) $produtoB->id],
            ],
            'campos' => ['cfop' => '5405'],
        ])->assertNotFound();

        $this->assertSame('5102', $produtoA->fresh()->cfop);
        $this->assertSame('5102', $produtoB->fresh()->cfop);
    }

    public function test_update_fiscal_da_fase_3_preserva_padroes_do_catalogo(): void
    {
        $venue = $this->prepararVenue();
        $settings = VenueFiscalSettings::factory()
            ->semEmitente()
            ->comPadroesDoCatalogo('22030000')
            ->create([
                'venue_id' => $venue->id,
                'crt' => 1,
            ]);

        $this->put(route('settings.fiscal.update'), $this->payloadFiscal([
            'razao_social' => 'Bar Fiscal Nova Ltda',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $recarregado = $settings->fresh();

        $this->assertSame('Bar Fiscal Nova Ltda', $recarregado->razao_social);
        $this->assertSame('22030000', $recarregado->ncm_padrao);
        $this->assertSame('5102', $recarregado->cfop_padrao);
        $this->assertSame('UN', $recarregado->unidade_padrao);
        $this->assertSame(0, $recarregado->origem_padrao);
        $this->assertSame('102', $recarregado->csosn_padrao);
        $this->assertSame('padrao', $recarregado->perfil_tributario_padrao->value);
    }

    public function test_fiscal_edit_expoe_catalogo_pendencias(): void
    {
        $venue = $this->prepararVenue();
        VenueFiscalSettings::factory()->comPadroesDoCatalogo(null)->create([
            'venue_id' => $venue->id,
            'crt' => 1,
        ]);
        $this->produtoDoVenue($venue);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, ['dados' => []]));

        $response = $this->get(route('settings.fiscal.edit'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Settings/Fiscal')
            ->where('catalogo_pendencias.total', 1)
            ->where('catalogo_pendencias.venue', [])
        );
    }

    public function test_rotas_do_catalogo_estao_no_grupo_protegido(): void
    {
        $nomes = [
            'settings.fiscal.catalogo.index',
            'settings.fiscal.catalogo.padroes',
            'settings.fiscal.catalogo.produtos.update',
            'settings.fiscal.catalogo.combos.update',
            'settings.fiscal.catalogo.lote',
        ];

        foreach ($nomes as $nome) {
            $rota = Route::getRoutes()->getByName($nome);
            $this->assertNotNull($rota, "Rota {$nome} ausente.");
            $middlewares = $rota->gatherMiddleware();
            $this->assertContains('module:fiscal_note', $middlewares, "Rota {$nome} sem module:fiscal_note.");
            $this->assertContains('role:owner,general_manager', $middlewares, "Rota {$nome} sem role owner/general_manager.");
        }
    }
}
