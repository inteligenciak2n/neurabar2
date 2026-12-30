<?php

namespace Tests\Unit\NotaFlows;

use App\Enums\FiscalNoteEstado;
use Tests\TestCase;

/**
 * Estados do provedor, ranque monotônico e regra de reemissão (T6.2, D7, D8).
 *
 * Referência do plano: FiscalNoteEstadoSincronizacaoTest.
 */
class FiscalNoteEstadoSincronizacaoTest extends TestCase
{
    public function test_ranque_e_mapeamento_do_provedor(): void
    {
        $this->assertSame(FiscalNoteEstado::Pendente, FiscalNoteEstado::doProvedor('pendente'));
        $this->assertSame(FiscalNoteEstado::Pendente, FiscalNoteEstado::doProvedor('em_processamento'));
        $this->assertSame(FiscalNoteEstado::Autorizada, FiscalNoteEstado::doProvedor('autorizada'));
        $this->assertSame(FiscalNoteEstado::Rejeitada, FiscalNoteEstado::doProvedor('rejeitada'));
        $this->assertSame(FiscalNoteEstado::Denegada, FiscalNoteEstado::doProvedor('denegada'));
        $this->assertSame(FiscalNoteEstado::Cancelada, FiscalNoteEstado::doProvedor('cancelada'));
        $this->assertSame(FiscalNoteEstado::Erro, FiscalNoteEstado::doProvedor('erro'));
        $this->assertSame(FiscalNoteEstado::EmContingencia, FiscalNoteEstado::doProvedor('em_contingencia'));
        $this->assertSame(FiscalNoteEstado::Indeterminada, FiscalNoteEstado::doProvedor('indeterminada'));
        $this->assertNull(FiscalNoteEstado::doProvedor('xyz'));

        $this->assertSame(1, FiscalNoteEstado::Pendente->ranque());
        $this->assertSame(2, FiscalNoteEstado::EmContingencia->ranque());
        $this->assertSame(3, FiscalNoteEstado::Indeterminada->ranque());
        $this->assertSame(4, FiscalNoteEstado::Autorizada->ranque());
        $this->assertSame(4, FiscalNoteEstado::Rejeitada->ranque());
        $this->assertSame(4, FiscalNoteEstado::Denegada->ranque());
        $this->assertSame(4, FiscalNoteEstado::Erro->ranque());
        $this->assertSame(5, FiscalNoteEstado::Cancelada->ranque());
        $this->assertGreaterThan(FiscalNoteEstado::Autorizada->ranque(), FiscalNoteEstado::Cancelada->ranque());

        foreach ([
            FiscalNoteEstado::Autorizada,
            FiscalNoteEstado::Rejeitada,
            FiscalNoteEstado::Denegada,
            FiscalNoteEstado::Cancelada,
            FiscalNoteEstado::Erro,
        ] as $estado) {
            $this->assertTrue($estado->terminalDoProvedor(), 'terminalDoProvedor esperado true para '.$estado->value);
            $this->assertFalse($estado->emSincronizacao());
        }

        foreach ([
            FiscalNoteEstado::Pendente,
            FiscalNoteEstado::EmContingencia,
            FiscalNoteEstado::Indeterminada,
        ] as $estado) {
            $this->assertFalse($estado->terminalDoProvedor());
            $this->assertTrue($estado->emSincronizacao());
        }

        $this->assertTrue(FiscalNoteEstado::Pendente->podeSincronizarManual());
        $this->assertTrue(FiscalNoteEstado::Erro->podeSincronizarManual());
        $this->assertFalse(FiscalNoteEstado::Autorizada->podeSincronizarManual());
    }

    public function test_viva_e_reemitir_apos_rejeitada(): void
    {
        $naoVivos = [
            FiscalNoteEstado::Rejeitada,
            FiscalNoteEstado::Recusada,
            FiscalNoteEstado::Bloqueada,
        ];

        foreach (FiscalNoteEstado::cases() as $estado) {
            $this->assertSame(
                ! in_array($estado, $naoVivos, true),
                $estado->viva(),
                'viva() errado para '.$estado->value,
            );
        }

        $reemitiveis = [
            FiscalNoteEstado::Bloqueada,
            FiscalNoteEstado::Recusada,
            FiscalNoteEstado::Rejeitada,
        ];

        foreach (FiscalNoteEstado::cases() as $estado) {
            $this->assertSame(
                in_array($estado, $reemitiveis, true),
                $estado->podeReemitir(),
                'podeReemitir() errado para '.$estado->value,
            );
        }

        $this->assertTrue(FiscalNoteEstado::Erro->viva());
        $this->assertTrue(FiscalNoteEstado::Denegada->viva());
        $this->assertFalse(FiscalNoteEstado::Erro->podeReemitir());
        $this->assertFalse(FiscalNoteEstado::Denegada->podeReemitir());
    }
}
