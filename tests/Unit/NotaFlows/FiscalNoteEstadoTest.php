<?php

namespace Tests\Unit\NotaFlows;

use App\Enums\FiscalNoteEstado;
use Tests\TestCase;

/**
 * Elegibilidade de cancelamento por estado fiscal (T7.2, D4).
 *
 * Referência do plano: FiscalNoteEstadoTest.
 */
class FiscalNoteEstadoTest extends TestCase
{
    public function test_pode_cancelar_so_autorizada(): void
    {
        $this->assertCount(14, FiscalNoteEstado::cases());

        foreach (FiscalNoteEstado::cases() as $estado) {
            $this->assertSame(
                $estado === FiscalNoteEstado::Autorizada,
                $estado->podeCancelar(),
                'podeCancelar() errado para '.$estado->value,
            );
        }

        $this->assertFalse(FiscalNoteEstado::EmContingencia->podeCancelar());
        $this->assertFalse(FiscalNoteEstado::Cancelada->podeCancelar());
    }
}
