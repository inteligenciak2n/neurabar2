<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisEmLoteAction;
use App\Models\AuditLog;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Atualização em lote atômica na conexão operacional (T4.7, D14).
 *
 * Referência do plano: AtualizarDadosFiscaisEmLoteActionTest.
 */
class AtualizarDadosFiscaisEmLoteActionTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_aplica_somente_os_campos_enviados_a_todos_os_alvos(): void
    {
        $produtoA = Product::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $produtoB = Product::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $combo = Combo::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();

        $alvos = [
            ['tipo' => 'produto', 'id' => (string) $produtoA->id],
            ['tipo' => 'produto', 'id' => (string) $produtoB->id],
            ['tipo' => 'combo', 'id' => (string) $combo->id],
        ];

        $alterados = app(AtualizarDadosFiscaisEmLoteAction::class)->execute($alvos, [
            'cfop' => '5405',
            'price' => 1,
        ]);

        $this->assertSame(3, $alterados);

        foreach ([$produtoA, $produtoB] as $produto) {
            $recarregado = $produto->fresh();
            $this->assertSame('5405', $recarregado->cfop);
            $this->assertSame('22030000', $recarregado->ncm);
            $this->assertSame('UN', $recarregado->unidade);
            $this->assertSame('102', $recarregado->csosn);
        }

        $recarregadoCombo = $combo->fresh();
        $this->assertSame('5405', $recarregadoCombo->cfop);
        $this->assertSame('22030000', $recarregadoCombo->ncm);

        $log = AuditLog::query()
            ->where('action', 'notaflows.catalogo_fiscal.lote_atualizado')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(['cfop' => '5405'], $log->after['campos']);
        $this->assertSame(3, $log->after['quantidade']);
        $this->assertCount(3, $log->after['ids']);
    }

    public function test_lote_e_atomico_em_falha(): void
    {
        $produtoA = Product::factory()->comDadosFiscais()->create();
        $produtoB = Product::factory()->comDadosFiscais()->create();

        $alvos = [
            ['tipo' => 'produto', 'id' => (string) $produtoA->id],
            ['tipo' => 'produto', 'id' => (string) $produtoB->id],
            ['tipo' => 'produto', 'id' => (string) Str::uuid()],
        ];

        try {
            app(AtualizarDadosFiscaisEmLoteAction::class)->execute($alvos, ['cfop' => '5405']);
            $this->fail('Deveria lançar ModelNotFoundException.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }

        $this->assertSame('5102', $produtoA->fresh()->cfop);
        $this->assertSame('5102', $produtoB->fresh()->cfop);

        $this->assertSame(
            0,
            AuditLog::query()->where('action', 'notaflows.catalogo_fiscal.lote_atualizado')->count(),
        );
    }
}
