<?php

namespace Tests\Unit\NotaFlows;

use App\Enums\PaymentMethod;
use App\Models\Payment\PaymentItem;
use App\Support\NotaFlows\TPagMapeamento;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Mapa tPag fechado (T5.2, D5, RD12).
 *
 * Referência do plano: TPagMapeamentoTest.
 */
class TPagMapeamentoTest extends TestCase
{
    public function test_mapa_fechado_rd12(): void
    {
        $esperado = [
            'cash' => '01',
            'credit_card' => '03',
            'debit_card' => '04',
            'pix' => '17',
            'other' => '99',
            'table_credit' => '05',
        ];

        $this->assertSame(count(PaymentMethod::cases()), count($esperado));

        foreach (PaymentMethod::cases() as $metodo) {
            $this->assertArrayHasKey($metodo->value, $esperado, "PaymentMethod {$metodo->value} sem mapa tPag.");
            $this->assertSame($esperado[$metodo->value], TPagMapeamento::forma($metodo));
        }
    }

    public function test_table_credit_pode_ser_trocado_por_config(): void
    {
        config(['notaflows.tpag_table_credit' => '99']);

        $this->assertSame('99', TPagMapeamento::forma(PaymentMethod::TableCredit));
    }

    public function test_config_invalida_para_table_credit_lanca(): void
    {
        foreach (['90', '5', '', 'abc', '05x'] as $invalido) {
            config(['notaflows.tpag_table_credit' => $invalido]);

            try {
                TPagMapeamento::forma(PaymentMethod::TableCredit);
                $this->fail("Config {$invalido} deveria lançar.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_agrupar_soma_por_forma_em_centavos(): void
    {
        $itens = new Collection([
            new PaymentItem(['method' => PaymentMethod::Pix, 'amount' => '0.10']),
            new PaymentItem(['method' => PaymentMethod::Pix, 'amount' => '0.20']),
            new PaymentItem(['method' => PaymentMethod::Cash, 'amount' => '5.00']),
        ]);

        foreach ($itens as $item) {
            $item->syncOriginal();
        }

        $linhas = TPagMapeamento::agrupar($itens);

        $this->assertSame([
            ['forma' => '01', 'centavos' => 500, 'dinheiro' => true],
            ['forma' => '17', 'centavos' => 30, 'dinheiro' => false],
        ], $linhas);
    }
}
