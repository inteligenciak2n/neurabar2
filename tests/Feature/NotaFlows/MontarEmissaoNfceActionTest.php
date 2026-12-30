<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\MontarEmissaoNfceAction;
use App\Enums\CanalFiscal;
use App\Enums\FulfillmentType;
use App\Exceptions\NotaFlows\EmissaoNfceBloqueadaException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\AttendanceDeliveryAddress;
use App\Models\Orders\DeliveryOrder;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Orders\OrderItemModifier;
use App\Models\Orders\VenueCustomer;
use App\Models\Payment\Payment;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\RateioFiscal;
use App\Support\NotaFlows\SnapshotFiscalItem;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Mapper comanda -> EmissaoRequest (T5.3, D1, D6, D7).
 *
 * Referência do plano: MontarEmissaoNfceActionTest.
 */
class MontarEmissaoNfceActionTest extends TestCase
{
    use RefreshAllDatabases;

    private function action(): MontarEmissaoNfceAction
    {
        return app(MontarEmissaoNfceAction::class);
    }

    private function settings(
        Venue $venue,
        ?string $ncmPadrao = '21069090',
        array $overrides = [],
    ): VenueFiscalSettings {
        return VenueFiscalSettings::factory()
            ->completo()
            ->comPadroesDoCatalogo($ncmPadrao)
            ->create(array_merge([
                'venue_id' => $venue->id,
                'crt' => 1,
                'serie_nfce' => 7,
            ], $overrides));
    }

    private function produto(?string $nome = null): Product
    {
        return Product::factory()->comDadosFiscais()->create(
            $nome !== null ? ['name' => $nome] : [],
        );
    }

    /**
     * @param  list<array{preco?: string, quantidade?: int, adicionais?: list<string>, produto?: Product, criado_em?: Carbon}>  $itens
     * @param  array<string, mixed>  $ativa
     * @param  array<string, mixed>  $pagamento
     */
    private function criarComanda(
        Venue $venue,
        array $itens,
        array $pagamento = [],
        array $ativa = [],
        ?FulfillmentType $fulfillment = null,
    ): Attendance {
        $atendimento = Attendance::factory()->closed()->create(array_merge([
            'venue_id' => $venue->id,
            'code' => 'A1',
        ], $ativa));

        $pedido = Order::factory()->create([
            'attendance_id' => $atendimento->id,
            'order_number' => 1,
        ]);

        foreach ($itens as $indice => $item) {
            $produto = $item['produto'] ?? $this->produto();
            $orderItem = OrderItem::factory()->create([
                'order_id' => $pedido->id,
                'product_id' => $produto->id,
                'quantity' => $item['quantidade'] ?? 1,
                'unit_price' => $item['preco'] ?? '10.00',
                'created_at' => $item['criado_em'] ?? now()->addSeconds($indice),
            ]);

            foreach ($item['adicionais'] ?? [] as $extra) {
                OrderItemModifier::factory()->create([
                    'order_item_id' => $orderItem->id,
                    'extra_price_snapshot' => $extra,
                ]);
            }
        }

        if ($fulfillment !== null) {
            $factory = DeliveryOrder::factory();

            if ($fulfillment === FulfillmentType::Delivery) {
                $factory = $factory->delivery();
            }

            $factory->create([
                'venue_id' => $venue->id,
                'attendance_id' => $atendimento->id,
                'fulfillment_type' => $fulfillment,
            ]);
        }

        $valores = array_merge([
            'items_total' => '10.00',
            'cover_charge_total' => '0.00',
            'service_fee_total' => '0.00',
            'delivery_fee_total' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => '10.00',
            'change_amount' => '0.00',
            'methods' => [['method' => 'cash', 'amount' => '10.00']],
        ], $pagamento);

        $payment = Payment::factory()->create([
            'attendance_id' => $atendimento->id,
            'items_total' => $valores['items_total'],
            'cover_charge_total' => $valores['cover_charge_total'],
            'service_fee_total' => $valores['service_fee_total'],
            'delivery_fee_total' => $valores['delivery_fee_total'],
            'discount_amount' => $valores['discount_amount'],
            'grand_total' => $valores['grand_total'],
            'change_amount' => $valores['change_amount'],
            'created_by' => null,
        ]);

        foreach ($valores['methods'] as $method) {
            $payment->paymentItems()->create([
                'method' => $method['method'],
                'amount' => $method['amount'],
            ]);
        }

        return $atendimento->fresh();
    }

    public function test_salao_cash_com_troco_monta_payload_completo(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $produto = $this->produto('Cerveja');
        $atendimento = $this->criarComanda($venue, [[
            'produto' => $produto,
            'preco' => '10.00',
            'quantidade' => 1,
        ]], [
            'grand_total' => '10.00',
            'change_amount' => '2.00',
            'methods' => [['method' => 'cash', 'amount' => '12.00']],
        ]);

        $montagem = $this->action()->execute($atendimento, $settings);
        $payload = $montagem->payload;

        $esperadas = ['emitente', 'serie', 'natureza_operacao', 'itens', 'pagamentos', 'valor_total', 'troco', 'presenca'];
        $chaves = array_keys($payload);
        sort($chaves);
        sort($esperadas);
        $this->assertSame($esperadas, $chaves);

        $this->assertSame($settings->emitente_referencia, $payload['emitente']);
        $this->assertSame(7, $payload['serie']);
        $this->assertSame(FiscalNote::NATUREZA_OPERACAO, $payload['natureza_operacao']);
        $this->assertSame('presencial', $payload['presenca']);
        $this->assertSame('10.00', $payload['valor_total']);
        $this->assertSame('2.00', $payload['troco']);
        $this->assertSame([['forma' => '01', 'valor' => '12.00']], $payload['pagamentos']);
        $this->assertCount(1, $payload['itens']);

        $item = $payload['itens'][0];
        $this->assertSame((string) $produto->id, $item['codigo']);
        $this->assertSame('Cerveja', $item['descricao']);
        $this->assertSame('21069090', $item['ncm']);
        $this->assertSame('5102', $item['cfop']);
        $this->assertSame('UN', $item['unidade']);
        $this->assertSame('1.0000', $item['quantidade']);
        $this->assertSame('10.0000', $item['valor_unitario']);
        $this->assertSame('0.00', $item['desconto']);
        $this->assertArrayHasKey('tributacao', $item);
        $this->assertArrayNotHasKey('destinatario', $payload);

        $this->assertSame(CanalFiscal::Salao, $montagem->canal);
        $this->assertSame('10.00', $montagem->valorTotal);
        $this->assertCount(1, $montagem->snapshots);
    }

    public function test_delivery_usa_presenca_entrega_e_pickup_presencial(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);

        $entrega = $this->criarComanda($venue, [['preco' => '10.00']], [], [], FulfillmentType::Delivery);
        $montagemEntrega = $this->action()->execute($entrega, $settings);

        $this->assertSame('entrega', $montagemEntrega->payload['presenca']);
        $this->assertSame(CanalFiscal::Delivery, $montagemEntrega->canal);

        $retirada = $this->criarComanda($venue, [['preco' => '10.00']], [], [], FulfillmentType::Pickup);
        $montagemRetirada = $this->action()->execute($retirada, $settings);

        $this->assertSame('presencial', $montagemRetirada->payload['presenca']);
        $this->assertSame(CanalFiscal::Delivery, $montagemRetirada->canal);
    }

    public function test_cpf_monta_destinatario_com_indicador_ie_9(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [], [
            'customer_identifier' => 'Mesa 5',
            'customer_document' => '52998224725',
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $this->assertSame(
            ['documento' => '52998224725', 'indicador_ie' => 9],
            $payload['destinatario'],
        );
        $this->assertArrayNotHasKey('nome', $payload['destinatario']);
        $this->assertArrayNotHasKey('endereco', $payload['destinatario']);
        $this->assertArrayNotHasKey('inscricao_estadual', $payload['destinatario']);
        $this->assertArrayNotHasKey('id_estrangeiro', $payload['destinatario']);
    }

    public function test_cnpj_monta_destinatario(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [], [
            'customer_document' => '11.222.333/0001-81',
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $this->assertSame(
            ['documento' => '11222333000181', 'indicador_ie' => 9],
            $payload['destinatario'],
        );
    }

    public function test_delivery_inclui_nome_apenas_quando_valido(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);

        $valido = $this->criarComanda(
            $venue,
            [['preco' => '10.00']],
            [],
            ['customer_document' => '52998224725', 'customer_identifier' => 'Maria Silva'],
            FulfillmentType::Delivery,
        );
        $this->assertSame(
            ['documento' => '52998224725', 'indicador_ie' => 9, 'nome' => 'Maria Silva'],
            $this->action()->execute($valido, $settings)->payload['destinatario'],
        );

        foreach (['A', '', '   ', str_repeat('a', 80)] as $nomeInvalido) {
            $atendimento = $this->criarComanda(
                $venue,
                [['preco' => '10.00']],
                [],
                ['customer_document' => '52998224725', 'customer_identifier' => $nomeInvalido],
                FulfillmentType::Delivery,
            );
            $destinatario = $this->action()->execute($atendimento, $settings)->payload['destinatario'];

            $this->assertSame('52998224725', $destinatario['documento']);
            $this->assertArrayNotHasKey('nome', $destinatario);
        }

        $salao = $this->criarComanda(
            $venue,
            [['preco' => '10.00']],
            [],
            ['customer_document' => '52998224725', 'customer_identifier' => 'Maria Silva'],
        );
        $this->assertArrayNotHasKey('nome', $this->action()->execute($salao, $settings)->payload['destinatario']);
    }

    public function test_sem_documento_nao_monta_destinatario(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [], [
            'customer_identifier' => 'Maria Silva',
            'customer_document' => null,
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $this->assertArrayNotHasKey('destinatario', $payload);
    }

    public function test_documento_armazenado_invalido_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']]);
        Attendance::query()->whereKey($atendimento->id)->update(['customer_document' => '12345678901']);
        $atendimento = $atendimento->fresh();
        $this->assertSame('12345678901', $atendimento->customer_document);

        try {
            $this->action()->execute($atendimento, $settings);
            $this->fail('Documento inválido deveria bloquear a montagem.');
        } catch (EmissaoNfceBloqueadaException $e) {
            $this->assertSame('documento_consumidor_invalido', $e->codigo());
            $this->assertSame([], $e->detalhe());
            $this->assertStringNotContainsString('12345678901', $e->getMessage());
        }
    }

    public function test_adicionais_somam_no_valor_unitario(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [[
            'preco' => '10.00',
            'quantidade' => 2,
            'adicionais' => ['2.50', '0.30'],
        ]], [
            'items_total' => '25.60',
            'grand_total' => '25.60',
            'methods' => [['method' => 'cash', 'amount' => '25.60']],
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;
        $item = $payload['itens'][0];

        $this->assertSame('2.0000', $item['quantidade']);
        $this->assertSame('12.8000', $item['valor_unitario']);
        $this->assertSame('0.00', $item['desconto']);
        $this->assertSame('25.60', $payload['valor_total']);
        $this->assertSame('12.8000', SnapshotFiscalItem::valorUnitarioComAdicionais(
            OrderItem::query()->where('order_id', $atendimento->orders()->first()->id)->firstOrFail(),
        ));
    }

    public function test_acrescimos_e_desconto_fecham_o_total_da_nota(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [
            ['preco' => '3.33'],
            ['preco' => '3.33'],
            ['preco' => '3.33'],
        ], [
            'items_total' => '9.99',
            'cover_charge_total' => '1.00',
            'service_fee_total' => '0.90',
            'delivery_fee_total' => '0.50',
            'discount_amount' => '1.10',
            'grand_total' => '11.29',
            'methods' => [['method' => 'cash', 'amount' => '11.29']],
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $this->assertSame('11.29', $payload['valor_total']);
        $this->assertCount(3, $payload['itens']);

        $soma = 0;

        foreach ($payload['itens'] as $item) {
            $quantidade = (int) explode('.', $item['quantidade'])[0];
            $valorUnitario = RateioFiscal::centavosDe($item['valor_unitario']);
            $desconto = RateioFiscal::centavosDe($item['desconto']);
            $soma += $quantidade * $valorUnitario - $desconto;
        }

        $this->assertSame(1129, $soma);
    }

    public function test_pagamentos_agrupados_com_tpag_do_rd12(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [
            'grand_total' => '10.00',
            'methods' => [
                ['method' => 'pix', 'amount' => '3.00'],
                ['method' => 'pix', 'amount' => '2.00'],
                ['method' => 'table_credit', 'amount' => '5.00'],
            ],
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $this->assertSame([
            ['forma' => '05', 'valor' => '5.00'],
            ['forma' => '17', 'valor' => '5.00'],
        ], $payload['pagamentos']);
    }

    public function test_payload_valida_contra_o_schema_emissao_request_pinado(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [[
            'preco' => '10.00',
            'quantidade' => 2,
            'adicionais' => ['1.00'],
        ]], [
            'items_total' => '22.00',
            'grand_total' => '22.00',
            'methods' => [['method' => 'pix', 'amount' => '22.00']],
        ]);

        $payload = $this->action()->execute($atendimento, $settings)->payload;

        $spec = Yaml::parseFile(base_path('docs/plans/notaflows/contracts/v1.yaml'));
        $this->assertIsArray($spec);

        $this->validarSchema($payload, $spec['components']['schemas']['EmissaoRequest'], $spec, '$');
        $this->assertContains($payload['presenca'], ['presencial', 'entrega']);
        $this->assertIsInt($payload['serie']);
    }

    public function test_payload_nao_contem_dados_do_cliente_final(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);

        $cliente = VenueCustomer::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'CLIENTE-SENTINELA-XYZ',
            'phone' => '43999998888',
            'address' => 'Rua Sentinela 123',
        ]);

        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [], [
            'customer_identifier' => 'CPF-SENTINELA-999',
            'venue_customer_id' => $cliente->id,
        ], FulfillmentType::Delivery);

        $deliveryOrder = $atendimento->deliveryOrder()->firstOrFail();
        $deliveryOrder->forceFill([
            'customer_name' => 'CLIENTE-SENTINELA-XYZ',
            'customer_phone' => '43999998888',
            'address_street' => 'Rua Sentinela 123',
        ])->save();

        AttendanceDeliveryAddress::factory()->create([
            'attendance_id' => $atendimento->id,
            'street' => 'Rua Sentinela 123',
            'delivery_phone' => '43999998888',
        ]);

        $payload = $this->action()->execute($atendimento->fresh(), $settings)->payload;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ([
            'CLIENTE-SENTINELA-XYZ',
            'CPF-SENTINELA-999',
            '43999998888',
            'Rua Sentinela 123',
            'customer_identifier',
            'venueCustomer',
            'deliveryAddress',
        ] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, (string) $json);
        }
    }

    public function test_execute_nao_persiste_nada(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']]);

        $this->action()->execute($atendimento, $settings);

        foreach ($atendimento->orders()->with('items')->get()->flatMap->items as $item) {
            $this->assertNull($item->fresh()->fiscal_snapshot);
            $this->assertNull($item->fresh()->fiscal_snapshot_gravado_em);
        }

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_ordem_dos_itens_e_estavel(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $base = Carbon::parse('2026-12-29 10:00:00');

        $produtoTarde = $this->produto('Cedo');
        $produtoEmpateA = $this->produto('Empate-A');
        $produtoEmpateB = $this->produto('Empate-B');

        $atendimento = $this->criarComanda($venue, [
            ['produto' => $produtoTarde, 'preco' => '1.00', 'criado_em' => $base],
            ['produto' => $produtoEmpateA, 'preco' => '2.00', 'criado_em' => $base->copy()->addMinute()],
            ['produto' => $produtoEmpateB, 'preco' => '3.00', 'criado_em' => $base->copy()->addMinute()],
        ], [
            'items_total' => '6.00',
            'grand_total' => '6.00',
            'methods' => [['method' => 'cash', 'amount' => '6.00']],
        ]);

        $itens = OrderItem::query()
            ->where('order_id', $atendimento->orders()->first()->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $esperada = $itens->map(fn (OrderItem $item): string => (string) $item->product_id)->all();

        $primeira = $this->action()->execute($atendimento, $settings)->payload;
        $segunda = $this->action()->execute($atendimento->fresh(), $settings)->payload;

        $this->assertSame($esperada, array_column($primeira['itens'], 'codigo'));
        $this->assertSame(
            json_encode($primeira, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($segunda, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    public function test_comanda_aberta_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']]);
        $atendimento->update(['status' => 'open', 'closed_at' => null]);

        $this->assertBloqueado($atendimento->fresh(), $settings, 'comanda_nao_fechada');
    }

    public function test_pagamento_com_saldo_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [
            'grand_total' => '10.00',
            'methods' => [['method' => 'cash', 'amount' => '5.00']],
        ]);

        $this->assertBloqueado($atendimento, $settings, 'pagamento_nao_liquidado');
    }

    public function test_sem_emitente_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue, '21069090', [
            'emitente_referencia' => null,
            'emitente_cadastrado_em' => null,
        ]);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']]);

        $this->assertBloqueado($atendimento, $settings, 'venue_fiscal_incompleto');
    }

    public function test_catalogo_incompleto_bloqueia_a_nota_inteira(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue, null);
        $semNcm = Product::factory()->create();

        $atendimento = $this->criarComanda($venue, [
            ['preco' => '10.00'],
            ['preco' => '20.00', 'produto' => $semNcm],
            ['preco' => '30.00'],
        ], [
            'items_total' => '60.00',
            'grand_total' => '60.00',
            'methods' => [['method' => 'cash', 'amount' => '60.00']],
        ]);

        try {
            $this->action()->execute($atendimento, $settings);
            $this->fail('Deveria bloquear por catálogo incompleto.');
        } catch (EmissaoNfceBloqueadaException $e) {
            $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
            $pendencias = $e->detalhe()['pendencias'] ?? [];
            $this->assertCount(1, $pendencias);
            $this->assertSame((string) $semNcm->id, $pendencias[0]['id']);
            $this->assertContains('ncm', $pendencias[0]['campos']);
        }

        foreach ($atendimento->orders()->with('items')->get()->flatMap->items as $item) {
            $this->assertNull($item->fresh()->fiscal_snapshot);
        }
    }

    public function test_pagamento_de_mesa_consolidado_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [
            'items_total' => '20.00',
            'grand_total' => '20.00',
            'methods' => [['method' => 'cash', 'amount' => '20.00']],
        ]);

        $this->assertBloqueado($atendimento, $settings, 'pagamento_consolidado');
    }

    public function test_troco_sem_dinheiro_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [
            'grand_total' => '10.00',
            'change_amount' => '5.00',
            'methods' => [['method' => 'pix', 'amount' => '15.00']],
        ]);

        $this->assertBloqueado($atendimento, $settings, 'troco_sem_pagamento_dinheiro');
    }

    public function test_pagamento_que_nao_fecha_o_total_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);

        $excedente = $this->criarComanda($venue, [['preco' => '10.00']], [
            'grand_total' => '10.00',
            'change_amount' => '0.00',
            'methods' => [['method' => 'cash', 'amount' => '12.00']],
        ]);
        $this->assertBloqueado($excedente, $settings, 'pagamento_excede_total');

        $insuficiente = $this->criarComanda($venue, [['preco' => '10.00']], [
            'grand_total' => '10.00',
            'change_amount' => '1.00',
            'methods' => [['method' => 'cash', 'amount' => '10.00']],
        ]);
        $this->assertBloqueado($insuficiente, $settings, 'pagamento_insuficiente');
    }

    public function test_item_com_valor_zero_bloqueia(): void
    {
        $venue = Venue::factory()->create();
        $settings = $this->settings($venue);
        $atendimento = $this->criarComanda($venue, [['preco' => '10.00']], [
            'items_total' => '10.00',
            'discount_amount' => '10.00',
            'grand_total' => '0.00',
            'change_amount' => '0.00',
            'methods' => [['method' => 'cash', 'amount' => '0.00']],
        ]);

        $this->assertBloqueado($atendimento, $settings, 'item_sem_valor');
    }

    private function assertBloqueado(Attendance $atendimento, VenueFiscalSettings $settings, string $codigo): void
    {
        try {
            $this->action()->execute($atendimento, $settings);
            $this->fail("Deveria bloquear com {$codigo}.");
        } catch (EmissaoNfceBloqueadaException $e) {
            $this->assertSame($codigo, $e->codigo());
        }
    }

    /**
     * Validador mínimo do subconjunto OpenAPI usado pelo contrato pinado.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     */
    private function validarSchema(mixed $valor, array $schema, array $spec, string $caminho): void
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $nome = substr($schema['$ref'], strrpos($schema['$ref'], '/') + 1);
            $schema = $spec['components']['schemas'][$nome];
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $parte) {
                $this->validarSchema($valor, $parte, $spec, $caminho);
            }

            return;
        }

        $tipo = $schema['type'] ?? null;

        if ($tipo === 'object') {
            foreach ($schema['required'] ?? [] as $obrigatoria) {
                $this->assertArrayHasKey($obrigatoria, $valor, "{$caminho}: campo obrigatório {$obrigatoria} ausente.");
            }

            $propriedades = $schema['properties'] ?? [];

            foreach ($valor as $chave => $filho) {
                $this->assertArrayHasKey($chave, $propriedades, "{$caminho}: chave {$chave} fora do schema.");
                $this->validarSchema($filho, $propriedades[$chave], $spec, "{$caminho}.{$chave}");
            }

            return;
        }

        if ($tipo === 'array') {
            $this->assertIsArray($valor, "{$caminho}: deve ser array.");
            $this->assertGreaterThanOrEqual($schema['minItems'] ?? 0, count($valor), "{$caminho}: minItems.");

            foreach ($valor as $indice => $filho) {
                if (isset($schema['items'])) {
                    $this->validarSchema($filho, $schema['items'], $spec, "{$caminho}[{$indice}]");
                }
            }

            return;
        }

        if ($tipo === 'string') {
            $this->assertIsString($valor, "{$caminho}: deve ser string.");
        } elseif ($tipo === 'integer') {
            $this->assertIsInt($valor, "{$caminho}: deve ser inteiro.");
        } elseif ($tipo === 'boolean') {
            $this->assertIsBool($valor, "{$caminho}: deve ser booleano.");
        }

        if (isset($schema['enum'])) {
            $this->assertContains($valor, $schema['enum'], "{$caminho}: fora do enum.");
        }

        if (isset($schema['pattern']) && is_string($valor)) {
            $this->assertMatchesRegularExpression('/'.$schema['pattern'].'/', $valor, "{$caminho}: pattern.");
        }

        if (($schema['format'] ?? null) === 'uuid') {
            $this->assertTrue(Str::isUuid((string) $valor), "{$caminho}: uuid inválido.");
        }
    }
}
