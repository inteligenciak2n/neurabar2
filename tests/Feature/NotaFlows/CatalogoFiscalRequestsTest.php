<?php

namespace Tests\Feature\NotaFlows;

use App\Http\Requests\Settings\AtualizarDadosFiscaisEmLoteRequest;
use App\Http\Requests\Settings\AtualizarDadosFiscaisItemRequest;
use App\Http\Requests\Settings\AtualizarPadroesCatalogoFiscalRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Form Requests do catálogo fiscal (T4.2).
 *
 * Referência do plano: CatalogoFiscalRequestsTest.
 */
class CatalogoFiscalRequestsTest extends TestCase
{
    /**
     * @param  class-string<FormRequest>  $classe
     * @param  array<string, mixed>  $dados
     * @return array<string, list<string>>
     */
    private function errosDe(string $classe, array $dados): array
    {
        /** @var FormRequest $request */
        $request = $classe::create('/settings/fiscal/catalogo', 'PUT', $dados);
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make('redirect'));

        try {
            $request->validateResolved();

            return [];
        } catch (ValidationException $e) {
            return $e->errors();
        }
    }

    public function test_itens_aceitam_nulos_para_herdar(): void
    {
        $nulos = [
            'ncm' => null,
            'cfop' => null,
            'unidade' => null,
            'origem' => null,
            'csosn' => null,
            'perfil_tributario' => null,
            'gtin' => null,
        ];

        $this->assertSame([], $this->errosDe(AtualizarDadosFiscaisItemRequest::class, $nulos));

        $vazios = array_map(static fn (): string => '', $nulos);
        $this->assertSame([], $this->errosDe(AtualizarDadosFiscaisItemRequest::class, $vazios));
    }

    public function test_padroes_exigem_cfop_unidade_origem_csosn_perfil(): void
    {
        $erros = $this->errosDe(AtualizarPadroesCatalogoFiscalRequest::class, [
            'ncm_padrao' => null,
        ]);

        foreach (['cfop_padrao', 'unidade_padrao', 'origem_padrao', 'csosn_padrao', 'perfil_tributario_padrao'] as $campo) {
            $this->assertArrayHasKey($campo, $erros, "Campo {$campo} deveria ser obrigatório.");
        }

        $this->assertArrayNotHasKey('ncm_padrao', $erros);

        $this->assertSame([], $this->errosDe(AtualizarPadroesCatalogoFiscalRequest::class, [
            'ncm_padrao' => null,
            'cfop_padrao' => '5102',
            'unidade_padrao' => 'UN',
            'origem_padrao' => 0,
            'csosn_padrao' => '102',
            'perfil_tributario_padrao' => 'padrao',
        ]));
    }

    /**
     * @return list<array{tipo: string, id: string}>
     */
    private function alvos(int $quantidade): array
    {
        $alvos = [];

        for ($indice = 0; $indice < $quantidade; $indice++) {
            $alvos[] = ['tipo' => 'produto', 'id' => (string) Str::uuid()];
        }

        return $alvos;
    }

    public function test_lote_limita_200_alvos(): void
    {
        $this->assertSame([], $this->errosDe(AtualizarDadosFiscaisEmLoteRequest::class, [
            'alvos' => $this->alvos(200),
            'campos' => ['cfop' => '5102'],
        ]));

        $erros = $this->errosDe(AtualizarDadosFiscaisEmLoteRequest::class, [
            'alvos' => $this->alvos(201),
            'campos' => ['cfop' => '5102'],
        ]);

        $this->assertArrayHasKey('alvos', $erros);
    }

    public function test_lote_recusa_chave_desconhecida(): void
    {
        $erros = $this->errosDe(AtualizarDadosFiscaisEmLoteRequest::class, [
            'alvos' => $this->alvos(1),
            'campos' => ['cfop' => '5102', 'price' => 1],
        ]);

        $this->assertArrayHasKey('campos', $erros);
    }
}
