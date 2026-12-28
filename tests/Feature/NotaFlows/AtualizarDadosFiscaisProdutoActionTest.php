<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisProdutoAction;
use App\Models\AuditLog;
use App\Models\Menu\Product;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Atualização dos dados fiscais do produto (T4.7, D9, D13).
 *
 * Referência do plano: AtualizarDadosFiscaisProdutoActionTest.
 */
class AtualizarDadosFiscaisProdutoActionTest extends TestCase
{
    use RefreshAllDatabases;

    private function action(): AtualizarDadosFiscaisProdutoAction
    {
        return app(AtualizarDadosFiscaisProdutoAction::class);
    }

    public function test_grava_os_sete_campos_e_audita(): void
    {
        $produto = Product::factory()->create();

        $atualizado = $this->action()->execute($produto, [
            'ncm' => '22030000',
            'cfop' => '5405',
            'unidade' => 'CX',
            'origem' => 2,
            'csosn' => '400',
            'perfil_tributario' => 'monofasico_pis_cofins',
            'gtin' => '7891234567895',
        ]);

        $recarregado = $produto->fresh();

        $this->assertSame((string) $produto->id, (string) $atualizado->id);
        $this->assertSame('22030000', $recarregado->ncm);
        $this->assertSame('5405', $recarregado->cfop);
        $this->assertSame('CX', $recarregado->unidade);
        $this->assertSame(2, $recarregado->origem);
        $this->assertSame('400', $recarregado->csosn);
        $this->assertSame('monofasico_pis_cofins', $recarregado->perfil_tributario->value);
        $this->assertSame('7891234567895', $recarregado->gtin);

        $log = AuditLog::query()
            ->where('action', 'notaflows.catalogo_fiscal.produto_atualizado')
            ->where('auditable_id', $produto->id)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('22030000', $log->after['ncm']);
        $this->assertSame('7891234567895', $log->after['gtin']);
        $this->assertSame((string) $produto->id, $log->after['id']);
        $this->assertSame($produto->name, $log->after['nome']);
        $this->assertArrayNotHasKey('price', $log->after);
    }

    public function test_null_volta_a_herdar(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();

        $this->action()->execute($produto, ['ncm' => null]);

        $recarregado = $produto->fresh();
        $this->assertNull($recarregado->ncm);
        $this->assertSame('5102', $recarregado->cfop);
    }

    public function test_chave_ausente_nao_altera_o_campo(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();

        $this->action()->execute($produto, ['cfop' => '5405']);

        $recarregado = $produto->fresh();
        $this->assertSame('5405', $recarregado->cfop);
        $this->assertSame('21069090', $recarregado->ncm);
        $this->assertSame('UN', $recarregado->unidade);
        $this->assertSame('102', $recarregado->csosn);
    }

    public function test_ignora_chaves_fora_da_allow_list(): void
    {
        $produto = Product::factory()->create([
            'name' => 'Original',
            'price' => '10.00',
        ]);

        $this->action()->execute($produto, [
            'price' => 999,
            'name' => 'Hackeado',
            'category_id' => null,
            'active' => false,
            'csosn' => '102',
        ]);

        $recarregado = $produto->fresh();

        $this->assertSame('Original', $recarregado->name);
        $this->assertSame('10.00', $recarregado->price);
        $this->assertTrue($recarregado->active);
        $this->assertSame('102', $recarregado->csosn);
    }
}
