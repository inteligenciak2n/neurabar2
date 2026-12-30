<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlows\RateioFiscal;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Rateio em centavos e linha de emissão (T5.2, D6).
 *
 * Referência do plano: RateioFiscalTest.
 */
class RateioFiscalTest extends TestCase
{
    public function test_ratear_fecha_a_soma_com_acrescimo(): void
    {
        $linhas = RateioFiscal::ratear([1000, 2000, 333], 500);

        $this->assertSame(3833, array_sum($linhas));
        $this->assertCount(3, $linhas);
        $this->assertTrue(min($linhas) > 0);
    }

    public function test_ratear_fecha_a_soma_com_desconto(): void
    {
        $linhas = RateioFiscal::ratear([1000, 2000, 333], -500);

        $this->assertSame(2833, array_sum($linhas));
        $this->assertCount(3, $linhas);
        $this->assertTrue(min($linhas) > 0);
    }

    public function test_maior_resto_com_empate_pelo_menor_indice(): void
    {
        // 3 linhas iguais recebendo +1 centavo: sobra 1 -> menor índice.
        $linhas = RateioFiscal::ratear([100, 100, 100], 1);

        $this->assertSame([101, 100, 100], $linhas);
        $this->assertSame($linhas, RateioFiscal::ratear([100, 100, 100], 1));

        // Sobra 2 -> índices 0 e 1.
        $this->assertSame([101, 101, 100], RateioFiscal::ratear([100, 100, 100], 2));
    }

    public function test_linha_de_emissao_exata(): void
    {
        $linha = RateioFiscal::linhaDeEmissao(1001, 3);

        $this->assertSame(334, $linha['valorUnitarioCentavos']);
        $this->assertSame(1, $linha['descontoCentavos']);
        $this->assertSame(1001, 3 * 334 - 1);

        $semResto = RateioFiscal::linhaDeEmissao(1200, 2);
        $this->assertSame(600, $semResto['valorUnitarioCentavos']);
        $this->assertSame(0, $semResto['descontoCentavos']);

        $this->expectException(InvalidArgumentException::class);
        RateioFiscal::linhaDeEmissao(100, 0);
    }

    public function test_formatar_centavos(): void
    {
        $this->assertSame('12.80', RateioFiscal::formatarCentavos(1280, 2));
        $this->assertSame('12.8000', RateioFiscal::formatarCentavos(1280, 4));
        $this->assertSame('0.05', RateioFiscal::formatarCentavos(5, 2));
        $this->assertSame('0.00', RateioFiscal::formatarCentavos(0, 2));
    }

    public function test_bruto_zero_com_ajuste_lanca(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RateioFiscal::ratear([0, 0], 100);
    }

    public function test_linha_negativa_lanca(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RateioFiscal::ratear([100, 100], -250);
    }
}
