<?php

namespace Tests\Feature\NotaFlows;

use App\Support\NotaFlows\CatalogoFiscalRegras;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Regras de formato do catálogo fiscal (T4.2, D3, D4, D5).
 *
 * Referência do plano: CatalogoFiscalRegrasTest.
 */
class CatalogoFiscalRegrasTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, list<string>>
     */
    private function errosItem(array $dados): array
    {
        $validator = Validator::make($dados, CatalogoFiscalRegras::regrasItem(), CatalogoFiscalRegras::mensagens());

        return $validator->errors()->toArray();
    }

    public function test_ncm_exige_8_digitos_e_recusa_zeros(): void
    {
        $this->assertSame([], $this->errosItem(['ncm' => '21069090']));

        $normalizado = CatalogoFiscalRegras::normalizar(['ncm' => '2106.90.90']);
        $this->assertSame('21069090', $normalizado['ncm']);
        $this->assertSame([], $this->errosItem($normalizado));

        $this->assertArrayHasKey('ncm', $this->errosItem(['ncm' => '2106909']));
        $this->assertArrayHasKey('ncm', $this->errosItem(['ncm' => '00000000']));
        $this->assertSame(
            CatalogoFiscalRegras::MENSAGEM_NCM,
            $this->errosItem(['ncm' => '00000000'])['ncm'][0],
        );
    }

    public function test_cfop_aceita_apenas_5xxx(): void
    {
        $this->assertSame([], $this->errosItem(['cfop' => '5102']));

        foreach (['6102', '7101', '510'] as $cfop) {
            $erros = $this->errosItem(['cfop' => $cfop]);
            $this->assertArrayHasKey('cfop', $erros, "CFOP {$cfop} deveria ser recusado.");
            $this->assertSame(CatalogoFiscalRegras::MENSAGEM_CFOP, $erros['cfop'][0]);
        }
    }

    public function test_unidade_normaliza_para_maiusculas_e_limita_6(): void
    {
        $this->assertSame('UN', CatalogoFiscalRegras::normalizar(['unidade' => ' un '])['unidade']);
        $this->assertSame([], $this->errosItem(['unidade' => 'UN']));
        $this->assertArrayHasKey('unidade', $this->errosItem(['unidade' => 'ABCDEFG']));
    }

    public function test_origem_aceita_0_a_8(): void
    {
        $this->assertSame([], $this->errosItem(['origem' => 0]));
        $this->assertSame([], $this->errosItem(['origem' => 8]));

        $this->assertArrayHasKey('origem', $this->errosItem(['origem' => 9]));
        $this->assertArrayHasKey('origem', $this->errosItem(['origem' => -1]));
    }

    public function test_csosn_aceita_somente_a_matriz_do_mlp(): void
    {
        foreach (['102', '103', '300', '400'] as $csosn) {
            $this->assertSame([], $this->errosItem(['csosn' => $csosn]), "CSOSN {$csosn} deveria ser aceito.");
        }

        foreach (['101', '500', '999'] as $csosn) {
            $this->assertArrayHasKey('csosn', $this->errosItem(['csosn' => $csosn]), "CSOSN {$csosn} deveria ser recusado.");
        }
    }

    public function test_gtin_exige_formato_e_digito_verificador(): void
    {
        $this->assertTrue(CatalogoFiscalRegras::gtinValido('7891234567895'));
        $this->assertFalse(CatalogoFiscalRegras::gtinValido('7891234567894'));
        $this->assertFalse(CatalogoFiscalRegras::gtinValido('123456789'));

        $this->assertSame([], $this->errosItem(['gtin' => '7891234567895']));
        $this->assertArrayHasKey('gtin', $this->errosItem(['gtin' => '7891234567894']));
    }
}
