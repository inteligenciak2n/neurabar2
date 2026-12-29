<?php

namespace Tests\Unit\NotaFlows;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Models\Fiscal\FiscalNote;
use Tests\TestCase;

/**
 * Enum do estado de cancelamento da NFC-e (T7.2, D3).
 *
 * Referência do plano: FiscalNoteCancelamentoEstadoTest.
 */
class FiscalNoteCancelamentoEstadoTest extends TestCase
{
    public function test_pendente_e_nova_tentativa(): void
    {
        $pendentes = [
            FiscalNoteCancelamentoEstado::Solicitando,
            FiscalNoteCancelamentoEstado::Solicitado,
        ];
        $novasTentativas = [
            FiscalNoteCancelamentoEstado::Recusado,
            FiscalNoteCancelamentoEstado::Expirado,
        ];

        foreach (FiscalNoteCancelamentoEstado::cases() as $estado) {
            $this->assertSame(
                in_array($estado, $pendentes, true),
                $estado->pendente(),
                'pendente() errado para '.$estado->value,
            );
            $this->assertSame(
                in_array($estado, $novasTentativas, true),
                $estado->permiteNovaTentativa(),
                'permiteNovaTentativa() errado para '.$estado->value,
            );
        }

        $this->assertFalse(FiscalNoteCancelamentoEstado::Confirmado->pendente());
        $this->assertFalse(FiscalNoteCancelamentoEstado::Confirmado->permiteNovaTentativa());
    }

    public function test_valor_desconhecido_lanca(): void
    {
        $this->assertNull(FiscalNoteCancelamentoEstado::tryFrom('cancelamento_solicitado'));

        $nota = new FiscalNote;
        $nota->setRawAttributes(['cancelamento_estado' => 'valor_que_nao_existe'], true);

        $this->expectException(\ValueError::class);

        $nota->cancelamento_estado;
    }
}
