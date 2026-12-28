<?php

namespace Tests\Unit\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use Tests\TestCase;
use ValueError;

class NotaFlowsTransferenciaEstadoTest extends TestCase
{
    public function test_final_e_aguarda(): void
    {
        $finais = [
            NotaFlowsTransferenciaEstado::Recusada,
            NotaFlowsTransferenciaEstado::Expirada,
            NotaFlowsTransferenciaEstado::Cancelada,
            NotaFlowsTransferenciaEstado::Bloqueada,
        ];

        foreach (NotaFlowsTransferenciaEstado::cases() as $estado) {
            $this->assertSame(
                in_array($estado, $finais, true),
                $estado->final(),
                "final() divergente para {$estado->value}",
            );
        }

        // Concluida é final no provedor, mas só encerra o ciclo local após a retomada.
        $this->assertFalse(NotaFlowsTransferenciaEstado::Concluida->final());

        $aguardam = [
            NotaFlowsTransferenciaEstado::Solicitada,
            NotaFlowsTransferenciaEstado::Consentida,
            NotaFlowsTransferenciaEstado::Aprovada,
            NotaFlowsTransferenciaEstado::EmArbitragem,
        ];

        foreach (NotaFlowsTransferenciaEstado::cases() as $estado) {
            $this->assertSame(
                in_array($estado, $aguardam, true),
                $estado->aguardaTitularOuOrigem(),
                "aguardaTitularOuOrigem() divergente para {$estado->value}",
            );
        }
    }

    public function test_deprovedor_aceita_os_8_estados_do_provedor(): void
    {
        foreach (NotaFlowsTransferenciaEstado::VALORES_PROVEDOR as $valor) {
            $this->assertSame($valor, NotaFlowsTransferenciaEstado::deProvedor($valor)->value);
        }

        $this->assertCount(8, NotaFlowsTransferenciaEstado::VALORES_PROVEDOR);
    }

    public function test_deprovedor_rejeita_valor_desconhecido(): void
    {
        foreach (['xpto', 'aguardando_cota', 'pendente', 'bloqueada', ''] as $valor) {
            try {
                NotaFlowsTransferenciaEstado::deProvedor($valor);
                $this->fail("deProvedor aceitou valor não-provider [{$valor}].");
            } catch (ValueError) {
                $this->assertTrue(true);
            }
        }
    }
}
