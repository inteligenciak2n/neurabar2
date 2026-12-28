<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\UserRole;
use App\Http\Requests\Menu\StoreComboRequest;
use App\Http\Requests\Menu\StoreProductRequest;
use App\Http\Requests\Menu\StoreProductVariationRequest;
use App\Http\Requests\Menu\UpdateComboRequest;
use App\Http\Requests\Menu\UpdateProductRequest;
use App\Http\Requests\Menu\UpdateProductVariationRequest;
use App\Models\Tenant\Venue;
use Illuminate\Foundation\Http\FormRequest;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Guardas transversais da fase-4 (T4.9).
 *
 * Referência do plano: CatalogoFiscalGuardasTest.
 */
class CatalogoFiscalGuardasTest extends TestCase
{
    use RefreshAllDatabases;

    /**
     * Arquivos de app/ introduzidos nesta fase (spec §4).
     *
     * @var list<string>
     */
    private const ARQUIVOS_CATALOGO = [
        'app/Enums/PerfilTributario.php',
        'app/Support/NotaFlows/CatalogoFiscalRegras.php',
        'app/Support/NotaFlows/DadosFiscaisItem.php',
        'app/Support/NotaFlows/SnapshotFiscalItem.php',
        'app/Services/NotaFlows/CatalogoFiscalResolver.php',
        'app/Services/NotaFlows/TributacaoItemMontador.php',
        'app/Exceptions/NotaFlows/CatalogoFiscalIncompletoException.php',
        'app/Exceptions/NotaFlows/SnapshotFiscalJaGravadoException.php',
        'app/Actions/NotaFlows/MontarSnapshotFiscalItemAction.php',
        'app/Actions/NotaFlows/ConsultarPendenciasCatalogoFiscalAction.php',
        'app/Actions/NotaFlows/AtualizarPadroesCatalogoFiscalAction.php',
        'app/Actions/NotaFlows/AtualizarDadosFiscaisProdutoAction.php',
        'app/Actions/NotaFlows/AtualizarDadosFiscaisComboAction.php',
        'app/Actions/NotaFlows/AtualizarDadosFiscaisEmLoteAction.php',
        'app/Http/Controllers/Settings/VenueFiscalCatalogController.php',
        'app/Http/Requests/Settings/AtualizarPadroesCatalogoFiscalRequest.php',
        'app/Http/Requests/Settings/AtualizarDadosFiscaisItemRequest.php',
        'app/Http/Requests/Settings/AtualizarDadosFiscaisEmLoteRequest.php',
    ];

    public function test_catalogo_nao_chama_cadastros_produtos_nem_clientes_da_notaflows(): void
    {
        $conteudos = [];

        foreach (self::ARQUIVOS_CATALOGO as $relativo) {
            $caminho = base_path($relativo);
            $this->assertFileExists($caminho, "Arquivo da fase-4 ausente: {$relativo}.");
            $conteudos[$relativo] = (string) file_get_contents($caminho);
        }

        $this->assertSame([], $this->violacoesDeCadastro($conteudos));

        // Caso positivo: o guarda reprova quem referenciar os cadastros da NotaFlows (RD15).
        $this->assertSame(
            ['app/Actions/NotaFlows/SincronizarProdutosAction.php'],
            $this->violacoesDeCadastro([
                'app/Actions/NotaFlows/SincronizarProdutosAction.php' => "<?php // POST /v1/produtos\n",
                'app/Support/NotaFlows/CatalogoFiscalRegras.php' => '<?php // sem chamadas',
            ]),
        );
    }

    public function test_requests_do_cardapio_nao_aceitam_campos_fiscais(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $classes = [
            StoreProductRequest::class,
            UpdateProductRequest::class,
            StoreComboRequest::class,
            UpdateComboRequest::class,
            StoreProductVariationRequest::class,
            UpdateProductVariationRequest::class,
        ];

        $camposFiscais = [
            'ncm',
            'cfop',
            'unidade',
            'origem',
            'csosn',
            'perfil_tributario',
            'gtin',
        ];

        foreach ($classes as $classe) {
            /** @var FormRequest $request */
            $request = new $classe;
            $chaves = array_keys($request->rules());

            foreach ($camposFiscais as $campo) {
                $this->assertNotContains($campo, $chaves, "{$classe} aceita o campo fiscal {$campo}.");
                $this->assertFalse(
                    collect($chaves)->contains(static fn (string $chave): bool => str_starts_with($chave, $campo.'.')),
                    "{$classe} aceita regra de campo fiscal {$campo}.",
                );
            }
        }
    }

    public function test_contrato_pinado_permanece_o_mesmo(): void
    {
        $diretorio = base_path('docs/plans/notaflows/contracts');
        $linhas = array_values(array_filter(
            array_map('trim', file($diretorio.'/SHA256SUMS') ?: []),
            static fn (string $linha): bool => $linha !== '',
        ));

        $hashes = [];

        foreach ($linhas as $linha) {
            [$hash, $arquivo] = explode('  ', $linha, 2);
            $hashes[$arquivo] = $hash;
        }

        $this->assertArrayHasKey('v1.yaml', $hashes);
        $this->assertSame($hashes['v1.yaml'], hash_file('sha256', $diretorio.'/v1.yaml'));

        $this->assertTrue(
            class_exists(NotaFlowsContratoPinadoTest::class),
            'NotaFlowsContratoPinadoTest deve continuar existindo.',
        );
    }

    /**
     * @param  array<string, string>  $conteudos
     * @return list<string>
     */
    private function violacoesDeCadastro(array $conteudos): array
    {
        $violacoes = [];

        foreach ($conteudos as $caminho => $conteudo) {
            if (str_contains($conteudo, '/v1/produtos') || str_contains($conteudo, '/v1/clientes')) {
                $violacoes[] = $caminho;
            }
        }

        sort($violacoes);

        return $violacoes;
    }
}
