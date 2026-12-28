<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisComboAction;
use App\Models\AuditLog;
use App\Models\Menu\Combo;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Atualização dos dados fiscais do combo (T4.7, D9, D13).
 *
 * Referência do plano: AtualizarDadosFiscaisComboActionTest.
 */
class AtualizarDadosFiscaisComboActionTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_grava_e_audita_combo(): void
    {
        $combo = Combo::factory()->create();

        app(AtualizarDadosFiscaisComboAction::class)->execute($combo, [
            'ncm' => '21069090',
            'cfop' => '5405',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '300',
            'perfil_tributario' => 'padrao',
            'gtin' => null,
            'price' => 1,
        ]);

        $recarregado = $combo->fresh();

        $this->assertSame('21069090', $recarregado->ncm);
        $this->assertSame('5405', $recarregado->cfop);
        $this->assertSame('300', $recarregado->csosn);
        $this->assertNotSame('1.00', (string) $recarregado->price);

        $log = AuditLog::query()
            ->where('action', 'notaflows.catalogo_fiscal.combo_atualizado')
            ->where('auditable_id', $combo->id)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('21069090', $log->after['ncm']);
        $this->assertSame('300', $log->after['csosn']);
        $this->assertSame((string) $combo->id, $log->after['id']);
    }
}
