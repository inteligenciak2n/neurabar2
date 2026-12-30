<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisProdutoAction;
use App\Actions\NotaFlows\MontarSnapshotFiscalItemAction;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\ModifierOption;
use App\Models\Menu\Product;
use App\Models\Menu\ProductVariation;
use App\Models\Orders\OrderItem;
use App\Models\Orders\OrderItemModifier;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlows\SnapshotFiscalItem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Ponta a ponta: catálogo → snapshot → itens[] no FakeNotaFlowsClient (T4.9, D6, D7).
 *
 * Referência do plano: CatalogoFiscalPontaAPontaTest.
 */
class CatalogoFiscalPontaAPontaTest extends TestCase
{
    use RefreshAllDatabases;

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->fake = new FakeNotaFlowsClient;
    }

    private function settings(int $crt = 1, ?string $ncmPadrao = '21069090'): VenueFiscalSettings
    {
        $venue = Venue::factory()->create();

        return VenueFiscalSettings::factory()->comPadroesDoCatalogo($ncmPadrao)->create([
            'venue_id' => $venue->id,
            'crt' => $crt,
        ]);
    }

    private function itemDeProduto(Product $produto, array $atributos = []): OrderItem
    {
        return OrderItem::factory()->create(array_merge([
            'product_id' => $produto->id,
            'unit_price' => '10.00',
            'quantity' => 1,
        ], $atributos));
    }

    /**
     * @param  list<OrderItem>  $itens
     * @return list<array<string, mixed>>
     */
    private function montarItens(array $itens, VenueFiscalSettings $settings): array
    {
        $action = app(MontarSnapshotFiscalItemAction::class);
        $snapshots = $action->executeParaTodos(collect($itens), $settings);
        $emissao = [];

        foreach ($itens as $item) {
            $item->gravarSnapshotFiscal($snapshots[(string) $item->id]);
            $emissao[] = SnapshotFiscalItem::paraItemEmissao(
                $item->fresh()->fiscal_snapshot,
                (int) $item->quantity,
                SnapshotFiscalItem::valorUnitarioComAdicionais($item),
            );
        }

        return $emissao;
    }

    private function enviarNfce(array $itens): NotaFlowsResposta
    {
        return $this->fake->enviar(
            NotaFlowsPrincipal::delegado('cliente-teste', 'segredo-teste'),
            'POST',
            '/v1/nfce',
            ['itens' => $itens],
            'neurabar:nfce:teste:'.(string) Str::uuid(),
        );
    }

    public function test_catalogo_completo_gera_itens_validos_contra_o_schema_item_emissao(): void
    {
        $settings = $this->settings();
        $produto = Product::factory()->comDadosFiscais()->state(['gtin' => '7891234567895'])->create();
        $variacao = ProductVariation::factory()->create(['product_id' => $produto->id]);
        $combo = Combo::factory()->comDadosFiscais()->create();

        $itens = [
            $this->itemDeProduto($produto),
            $this->itemDeProduto($produto, ['variation_id' => $variacao->id]),
            OrderItem::factory()->create([
                'product_id' => null,
                'combo_id' => $combo->id,
                'unit_price' => '25.00',
            ]),
        ];

        $emissao = $this->montarItens($itens, $settings);

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(201, [
            'referencia' => (string) Str::uuid(),
        ]));

        $resposta = $this->enviarNfce($emissao);
        $this->assertSame(201, $resposta->status());

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/nfce', $requisicoes[0]['caminho']);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);

        $corpo = $requisicoes[0]['corpo'];
        $this->assertCount(3, $corpo['itens']);

        $spec = Yaml::parseFile(base_path('docs/plans/notaflows/contracts/v1.yaml'));
        $this->assertIsArray($spec);

        foreach ($corpo['itens'] as $item) {
            $erros = $this->validarContraSchema($item, ['$ref' => '#/components/schemas/ItemEmissao'], $spec, 'item');
            $this->assertSame([], $erros, 'Item inválido contra ItemEmissao: '.implode('; ', $erros));
            $this->assertSame('21069090', $item['ncm']);
            $this->assertSame('5102', $item['cfop']);
            $this->assertSame('UN', $item['unidade']);
        }

        $this->assertSame('7891234567895', $corpo['itens'][0]['gtin']);
    }

    public function test_item_sem_ncm_bloqueia_antes_de_chamar_o_provedor(): void
    {
        $settings = $this->settings(1, null);
        $produtoCompleto = Product::factory()->comDadosFiscais()->create();
        $produtoSemNcm = Product::factory()->state([
            'ncm' => null,
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
        ])->create();

        $itens = [
            $this->itemDeProduto($produtoCompleto),
            $this->itemDeProduto($produtoSemNcm),
        ];

        $lancou = false;

        try {
            $this->montarItens($itens, $settings);
        } catch (CatalogoFiscalIncompletoException $e) {
            $lancou = true;
            $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
            $campos = array_merge(...array_map(static fn (array $p): array => $p['campos'], $e->pendencias()));
            $this->assertSame(['ncm'], $campos);
        }

        $this->assertTrue($lancou, 'Deveria lançar CatalogoFiscalIncompletoException.');
        $this->assertSame([], $this->fake->requisicoes());
        $this->assertNull($itens[0]->fresh()->fiscal_snapshot);
        $this->assertNull($itens[1]->fresh()->fiscal_snapshot);
    }

    public function test_crt_1_e_crt_3_geram_a_mesma_cesta_com_tributacao_diferente(): void
    {
        $settingsCrt1 = $this->settings(1);
        $settingsCrt3 = $this->settings(3);

        $itens = [];
        $produtos = Product::factory()->comDadosFiscais()->count(2)->create();
        $combo = Combo::factory()->comDadosFiscais()->create();

        foreach ($produtos as $produto) {
            $itens[] = $this->itemDeProduto($produto);
        }

        $itens[] = OrderItem::factory()->create([
            'product_id' => null,
            'combo_id' => $combo->id,
            'unit_price' => '20.00',
        ]);

        $emissaoCrt1 = $this->montarItens($itens, $settingsCrt1);
        $snapshotsCrt1 = array_map(static fn (OrderItem $i): array => $i->fresh()->fiscal_snapshot, $itens);

        foreach ($itens as $item) {
            $item->forceFill(['fiscal_snapshot' => null, 'fiscal_snapshot_gravado_em' => null])->save();
        }

        $emissaoCrt3 = $this->montarItens($itens, $settingsCrt3);
        $snapshotsCrt3 = array_map(static fn (OrderItem $i): array => $i->fresh()->fiscal_snapshot, $itens);

        $this->assertCount(3, $emissaoCrt1);
        $this->assertCount(3, $emissaoCrt3);

        foreach ($emissaoCrt1 as $indice => $item) {
            $this->assertSame($item['codigo'], $emissaoCrt3[$indice]['codigo']);
            $this->assertSame($item['descricao'], $emissaoCrt3[$indice]['descricao']);
            $this->assertSame($item['ncm'], $emissaoCrt3[$indice]['ncm']);
            $this->assertSame($item['tributacao'], [
                'icms' => ['origem' => 0, 'csosn' => '102'],
                'pis' => ['cst' => '49'],
                'cofins' => ['cst' => '49'],
            ]);
            $this->assertSame($emissaoCrt3[$indice]['tributacao'], ['origem' => 'delegada']);
            $this->assertSame(1, $snapshotsCrt1[$indice]['crt']);
            $this->assertSame('102', $snapshotsCrt1[$indice]['csosn']);
            $this->assertSame(3, $snapshotsCrt3[$indice]['crt']);
            $this->assertNull($snapshotsCrt3[$indice]['csosn']);
        }
    }

    public function test_mudar_catalogo_apos_snapshot_nao_altera_o_payload_reenviado(): void
    {
        $settings = $this->settings();
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = $this->itemDeProduto($produto);

        $primeiroPayload = $this->montarItens([$item], $settings);

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(201, ['referencia' => (string) Str::uuid()]));
        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(201, ['referencia' => (string) Str::uuid()]));

        $this->enviarNfce($primeiroPayload)->status();

        app(AtualizarDadosFiscaisProdutoAction::class)->execute($produto, ['ncm' => '22030000']);
        $this->assertSame('22030000', $produto->fresh()->ncm);

        $snapshot = $item->fresh()->fiscal_snapshot;
        $segundoPayload = SnapshotFiscalItem::paraItemEmissao(
            $snapshot,
            (int) $item->quantity,
            SnapshotFiscalItem::valorUnitarioComAdicionais($item->fresh()),
        );

        $this->enviarNfce([$segundoPayload]);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('21069090', $requisicoes[0]['corpo']['itens'][0]['ncm']);
        $this->assertSame('21069090', $requisicoes[1]['corpo']['itens'][0]['ncm']);
    }

    public function test_item_com_adicionais_e_variacao_compoe_valor_e_descricao(): void
    {
        $settings = $this->settings();
        $produto = Product::factory()->comDadosFiscais()->state(['name' => 'Cerveja'])->create();
        $variacao = ProductVariation::factory()->create([
            'product_id' => $produto->id,
            'name' => '600ml',
        ]);

        $item = $this->itemDeProduto($produto, [
            'variation_id' => $variacao->id,
            'unit_price' => '10.00',
            'quantity' => 2,
        ]);

        foreach (['1.50', '0.50'] as $extra) {
            OrderItemModifier::factory()->create([
                'order_item_id' => $item->id,
                'modifier_option_id' => ModifierOption::factory(),
                'extra_price_snapshot' => $extra,
            ]);
        }

        $emissao = $this->montarItens([$item], $settings)[0];

        $this->assertSame('12.0000', $emissao['valor_unitario']);
        $this->assertSame('2.0000', $emissao['quantidade']);
        $this->assertSame('Cerveja - 600ml', $emissao['descricao']);
    }

    /**
     * Validador mínimo dos schemas pinados (required, properties, $ref, type, enum, nullable).
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    private function validarContraSchema(mixed $valor, array $schema, array $spec, string $caminho): array
    {
        if (isset($schema['$ref'])) {
            $nome = substr((string) $schema['$ref'], strrpos((string) $schema['$ref'], '/') + 1);
            $resolvido = $spec['components']['schemas'][$nome] ?? null;
            $this->assertIsArray($resolvido, "Schema {$nome} ausente no contrato pinado.");

            return $this->validarContraSchema($valor, $resolvido, $spec, $caminho);
        }

        $erros = [];
        $tipo = $schema['type'] ?? null;

        if ($valor === null) {
            if (($schema['nullable'] ?? false) !== true && $tipo !== null) {
                $erros[] = "{$caminho} não aceita null.";
            }

            return $erros;
        }

        if (isset($schema['enum']) && ! in_array($valor, $schema['enum'], true)) {
            $erros[] = "{$caminho} fora do enum.";
        }

        if ($tipo === 'integer' && ! is_int($valor)) {
            $erros[] = "{$caminho} deveria ser inteiro.";
        }

        if ($tipo === 'string' && ! is_string($valor)) {
            $erros[] = "{$caminho} deveria ser string.";
        }

        if ($tipo === 'object' || isset($schema['properties'])) {
            if (! is_array($valor) || (array_is_list($valor) && $valor !== [])) {
                $erros[] = "{$caminho} deveria ser objeto.";

                return $erros;
            }

            foreach ($schema['required'] ?? [] as $obrigatorio) {
                if (! array_key_exists($obrigatorio, $valor)) {
                    $erros[] = "{$caminho}.{$obrigatorio} obrigatório ausente.";
                }
            }

            $propriedades = $schema['properties'] ?? [];

            foreach ($valor as $chave => $subvalor) {
                if (! array_key_exists($chave, $propriedades)) {
                    $erros[] = "{$caminho}.{$chave} não permitido pelo schema.";

                    continue;
                }

                $erros = array_merge(
                    $erros,
                    $this->validarContraSchema($subvalor, $propriedades[$chave], $spec, "{$caminho}.{$chave}"),
                );
            }
        }

        return $erros;
    }
}
