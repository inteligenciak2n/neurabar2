<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\PerfilTributario;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Menu\ProductVariation;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\CatalogoFiscalResolver;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Resolução item → padrão do venue (T4.3, D2, D7).
 *
 * Referência do plano: CatalogoFiscalResolverTest.
 */
class CatalogoFiscalResolverTest extends TestCase
{
    use RefreshAllDatabases;

    private function resolver(): CatalogoFiscalResolver
    {
        return app(CatalogoFiscalResolver::class);
    }

    private function settings(array $atributos = []): VenueFiscalSettings
    {
        $venue = Venue::factory()->create();

        return VenueFiscalSettings::factory()->comPadroesDoCatalogo()->create(array_merge([
            'venue_id' => $venue->id,
            'crt' => 1,
        ], $atributos));
    }

    /**
     * @return list<string>
     */
    private function camposPendentes(CatalogoFiscalIncompletoException $excecao): array
    {
        $campos = [];

        foreach ($excecao->pendencias() as $pendencia) {
            foreach ($pendencia['campos'] as $campo) {
                $campos[] = $campo;
            }
        }

        return $campos;
    }

    public function test_item_completo_usa_fonte_item(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $settings = $this->settings();

        $dados = $this->resolver()->resolver($produto, $settings);

        $this->assertSame('21069090', $dados->ncm);
        $this->assertSame('5102', $dados->cfop);
        $this->assertSame('UN', $dados->unidade);
        $this->assertSame(0, $dados->origem);
        $this->assertSame('102', $dados->csosn);
        $this->assertSame(PerfilTributario::Padrao, $dados->perfilTributario);
        $this->assertNull($dados->gtin);

        foreach (['ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario'] as $campo) {
            $this->assertSame('item', $dados->fontes[$campo] ?? null, "Fonte de {$campo} deveria ser item.");
        }
    }

    public function test_item_vazio_herda_padroes_do_venue(): void
    {
        $produto = Product::factory()->create();
        $settings = $this->settings();

        $dados = $this->resolver()->resolver($produto, $settings);

        $this->assertSame('21069090', $dados->ncm);
        $this->assertSame('5102', $dados->cfop);
        $this->assertSame('UN', $dados->unidade);
        $this->assertSame(0, $dados->origem);
        $this->assertSame('102', $dados->csosn);
        $this->assertSame(PerfilTributario::Padrao, $dados->perfilTributario);

        foreach (['ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario'] as $campo) {
            $this->assertSame('padrao_venue', $dados->fontes[$campo] ?? null, "Fonte de {$campo} deveria ser padrao_venue.");
        }
    }

    public function test_item_sobrepoe_padrao(): void
    {
        $produto = Product::factory()->state(['ncm' => '22030000'])->create();
        $settings = $this->settings();

        $dados = $this->resolver()->resolver($produto, $settings);

        $this->assertSame('22030000', $dados->ncm);
        $this->assertSame('item', $dados->fontes['ncm']);
        $this->assertSame('5102', $dados->cfop);
        $this->assertSame('padrao_venue', $dados->fontes['cfop']);
    }

    public function test_variacao_herda_do_produto(): void
    {
        $produto = Product::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $variacao = ProductVariation::factory()->create(['product_id' => $produto->id]);
        $item = OrderItem::factory()->create([
            'product_id' => $produto->id,
            'variation_id' => $variacao->id,
        ]);
        $settings = $this->settings();

        $dados = $this->resolver()->resolverParaOrderItem($item, $settings);

        $this->assertSame('22030000', $dados->ncm);
        $this->assertSame('item', $dados->fontes['ncm']);
    }

    public function test_combo_usa_dados_do_combo(): void
    {
        $combo = Combo::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $produto = Product::factory()->comDadosFiscais()->state(['ncm' => '21069090'])->create();
        $item = OrderItem::factory()->create([
            'product_id' => $produto->id,
            'combo_id' => $combo->id,
        ]);
        $settings = $this->settings();

        $dados = $this->resolver()->resolverParaOrderItem($item, $settings);

        $this->assertSame('22030000', $dados->ncm);
        $this->assertSame('item', $dados->fontes['ncm']);
    }

    public function test_sem_padroes_e_sem_dados_lista_todas_as_pendencias(): void
    {
        $produto = Product::factory()->create();

        try {
            $this->resolver()->resolver($produto, null);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
            $this->assertEqualsCanonicalizing(
                ['ncm', 'cfop', 'unidade', 'origem', 'perfil_tributario', 'crt'],
                $this->camposPendentes($e),
            );

            $origens = array_column($e->pendencias(), 'origem');
            $this->assertContains('produto', $origens);
            $this->assertContains('venue', $origens);
            $this->assertSame((string) $produto->id, $e->pendencias()[0]['id']);
            $this->assertSame($produto->name, $e->pendencias()[0]['nome']);
        }
    }

    public function test_crt_ausente_vira_pendencia(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $settings = $this->settings(['crt' => null]);

        try {
            $this->resolver()->resolver($produto, $settings);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame(['crt'], $this->camposPendentes($e));
        }
    }

    public function test_csosn_so_e_exigido_no_crt_1(): void
    {
        $produto = Product::factory()->state([
            'ncm' => '21069090',
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => null,
            'perfil_tributario' => 'padrao',
        ])->create();

        $crt3 = $this->settings(['crt' => 3]);
        $crt3->forceFill(['csosn_padrao' => null]);

        $dados = $this->resolver()->resolver($produto, $crt3);
        $this->assertNull($dados->csosn);
        $this->assertArrayNotHasKey('csosn', $dados->fontes);

        $crt1 = $this->settings(['crt' => 1]);
        $crt1->forceFill(['csosn_padrao' => null]);

        try {
            $this->resolver()->resolver($produto, $crt1);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame(['csosn'], $this->camposPendentes($e));
        }
    }

    public function test_order_item_sem_produto_nem_combo_lanca(): void
    {
        $item = OrderItem::factory()->create([
            'product_id' => null,
            'combo_id' => null,
        ]);
        $settings = $this->settings();

        try {
            $this->resolver()->resolverParaOrderItem($item, $settings);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
            $this->assertSame(['item_sem_origem'], $this->camposPendentes($e));
            $this->assertSame('item', $e->pendencias()[0]['origem']);
            $this->assertSame((string) $item->id, $e->pendencias()[0]['id']);
        }
    }

    public function test_valor_invalido_no_item_cai_para_padrao_ou_pendencia(): void
    {
        $produto = Product::factory()->comDadosFiscais()->state(['ncm' => '123'])->create();

        $dados = $this->resolver()->resolver($produto, $this->settings());
        $this->assertSame('21069090', $dados->ncm);
        $this->assertSame('padrao_venue', $dados->fontes['ncm']);

        $semPadraoNcm = $this->settings();
        $semPadraoNcm->forceFill(['ncm_padrao' => null]);

        try {
            $this->resolver()->resolver($produto, $semPadraoNcm);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame(['ncm'], $this->camposPendentes($e));
        }
    }
}
