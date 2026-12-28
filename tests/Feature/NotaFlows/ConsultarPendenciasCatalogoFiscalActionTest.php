<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisProdutoAction;
use App\Actions\NotaFlows\ConsultarPendenciasCatalogoFiscalAction;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Pendências do catálogo fiscal (T4.6, D11).
 *
 * Referência do plano: ConsultarPendenciasCatalogoFiscalActionTest.
 */
class ConsultarPendenciasCatalogoFiscalActionTest extends TestCase
{
    use RefreshAllDatabases;

    private function action(): ConsultarPendenciasCatalogoFiscalAction
    {
        return app(ConsultarPendenciasCatalogoFiscalAction::class);
    }

    private function settings(?string $ncmPadrao = '21069090', array $extra = []): VenueFiscalSettings
    {
        $venue = Venue::factory()->create();

        return VenueFiscalSettings::factory()
            ->comPadroesDoCatalogo($ncmPadrao)
            ->create(array_merge([
                'venue_id' => $venue->id,
                'crt' => 1,
            ], $extra));
    }

    public function test_lista_ativos_incompletos_com_campos_faltantes(): void
    {
        $settings = $this->settings(null);
        $produto = Product::factory()->state([
            'ncm' => null,
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
        ])->create();

        $resultado = $this->action()->execute($settings);

        $this->assertSame(1, $resultado['total']);
        $this->assertCount(1, $resultado['itens']);
        $this->assertSame('produto', $resultado['itens'][0]['tipo']);
        $this->assertSame((string) $produto->id, $resultado['itens'][0]['id']);
        $this->assertSame($produto->name, $resultado['itens'][0]['nome']);
        $this->assertSame(['ncm'], $resultado['itens'][0]['campos']);
    }

    public function test_ignora_produtos_e_combos_inativos(): void
    {
        $settings = $this->settings(null);
        $produtoInativo = Product::factory()->inactive()->create();
        $comboInativo = Combo::factory()->state(['active' => false])->create();
        $produtoAtivo = Product::factory()->state([
            'ncm' => null,
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
        ])->create();

        $resultado = $this->action()->execute($settings);

        $this->assertSame(1, $resultado['total']);
        $this->assertSame((string) $produtoAtivo->id, $resultado['itens'][0]['id']);

        $ids = array_column($resultado['itens'], 'id');
        $this->assertNotContains((string) $produtoInativo->id, $ids);
        $this->assertNotContains((string) $comboInativo->id, $ids);
    }

    public function test_considera_padroes_do_venue(): void
    {
        $produto = Product::factory()->create();

        $semNcmPadrao = $this->settings(null);
        $resultadoSem = $this->action()->execute($semNcmPadrao);
        $this->assertSame(1, $resultadoSem['total']);
        $this->assertSame(['ncm'], $resultadoSem['itens'][0]['campos']);

        $comNcmPadrao = $this->settings('21069090');
        $resultadoCom = $this->action()->execute($comNcmPadrao);
        $this->assertSame(0, $resultadoCom['total']);
        $this->assertSame([], $resultadoCom['itens']);
        $this->assertNotNull($produto->fresh());
    }

    public function test_inclui_combos(): void
    {
        $settings = $this->settings(null);
        $combo = Combo::factory()->create();

        $resultado = $this->action()->execute($settings);

        $this->assertSame(1, $resultado['total']);
        $this->assertSame('combo', $resultado['itens'][0]['tipo']);
        $this->assertSame((string) $combo->id, $resultado['itens'][0]['id']);
        $this->assertContains('ncm', $resultado['itens'][0]['campos']);
    }

    public function test_catalogo_completo_retorna_total_zero(): void
    {
        $settings = $this->settings();
        Product::factory()->comDadosFiscais()->count(2)->create();
        Combo::factory()->comDadosFiscais()->create();

        $resultado = $this->action()->execute($settings);

        $this->assertSame(0, $resultado['total']);
        $this->assertSame([], $resultado['itens']);
        $this->assertSame([], $resultado['venue']);
    }

    public function test_sem_settings_marca_tudo_pendente(): void
    {
        Product::factory()->count(2)->create();

        $resultado = $this->action()->execute(null);

        $this->assertContains('crt', $resultado['venue']);
        $this->assertSame(2, $resultado['total']);
        $this->assertCount(2, $resultado['itens']);
    }

    public function test_reflete_edicao_imediatamente(): void
    {
        $settings = $this->settings(null);
        $produto = Product::factory()->state([
            'ncm' => null,
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
        ])->create();

        $this->assertSame(1, $this->action()->execute($settings)['total']);

        app(AtualizarDadosFiscaisProdutoAction::class)->execute($produto, ['ncm' => '21069090']);

        $this->assertSame(0, $this->action()->execute($settings)['total']);
    }
}
