<?php

namespace Tests\Feature\NotaFlows\Concerns;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\CanalFiscal;
use App\Enums\FiscalNoteEstado;
use App\Enums\FulfillmentType;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\ModifierOption;
use App\Models\Menu\Product;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Orders\Attendance;
use App\Models\Orders\DeliveryOrder;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlows\RateioFiscal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

trait PreparaEmissaoNfce
{
    protected FakeNotaFlowsClient $fake;

    protected function iniciarNotaFlows(): void
    {
        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
            'notaflows.retry_tentativas' => 1,
            'notaflows.tpag_table_credit' => '05',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    /**
     * @param  array<string, mixed>  $settingsOverrides
     */
    protected function criarVenueComFiscal(
        UserRole $role = UserRole::Owner,
        bool $comVinculo = true,
        bool $moduloAtivo = true,
        array $settingsOverrides = [],
        bool $comCatalogo = true,
    ): Venue {
        $venue = Venue::factory()->create([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);

        $this->loginAs($role, $venue);
        app()->instance('operational_is_dedicated', false);

        if ($moduloAtivo) {
            CorporationModule::factory()->create([
                'corporation_id' => $venue->corporation_id,
                'module_code' => ModuleCode::FiscalNote->value,
                'status' => ModuleStatus::Active,
            ]);
            VenueModule::factory()->create([
                'venue_id' => $venue->id,
                'module_code' => ModuleCode::FiscalNote->value,
                'status' => ModuleStatus::Active,
            ]);
        }

        if ($comVinculo) {
            NotaFlowsOrganizacao::factory()->ativo()->create([
                'venue_id' => $venue->id,
                'organizacao_uuid' => (string) Str::uuid(),
                'credencial_client_id' => (string) Str::uuid(),
                'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
            ]);
        }

        $factory = VenueFiscalSettings::factory()->completo();

        if ($comCatalogo) {
            $factory = $factory->comPadroesDoCatalogo();
        }

        $factory->create(array_merge([
            'venue_id' => $venue->id,
            'crt' => 1,
            'serie_nfce' => 1,
            'certificado_referencia' => (string) Str::uuid(),
            'certificado_enviado_em' => now(),
            'csc_id' => '123456',
            'csc_configurado_em' => now(),
        ], $settingsOverrides));

        Cache::flush();

        return $venue;
    }

    protected function criarProdutoFiscal(?string $nome = null): Product
    {
        return Product::factory()->comDadosFiscais()->create(
            $nome !== null ? ['name' => $nome] : [],
        );
    }

    /**
     * @param  array<string, mixed>  $opcoes
     */
    protected function criarComandaFechadaPaga(Venue $venue, array $opcoes = []): Attendance
    {
        $produto = $opcoes['produto'] ?? $this->criarProdutoFiscal();
        $preco = (string) ($opcoes['preco'] ?? '10.00');
        $quantidade = (int) ($opcoes['quantidade'] ?? 1);
        $adicionais = $opcoes['adicionais'] ?? [];

        $atendimento = Attendance::factory()
            ->when(($opcoes['status'] ?? 'closed') === 'closed', fn ($f) => $f->closed(), fn ($f) => $f->open())
            ->create([
                'venue_id' => $venue->id,
                'code' => $opcoes['code'] ?? 'A1',
            ]);

        $pedido = Order::factory()->create([
            'attendance_id' => $atendimento->id,
            'order_number' => $opcoes['order_number'] ?? 1,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $pedido->id,
            'product_id' => $produto->id,
            'quantity' => $quantidade,
            'unit_price' => $preco,
        ]);

        foreach ($adicionais as $extra) {
            $item->modifiers()->create([
                'modifier_option_id' => ModifierOption::factory()->create()->id,
                'extra_price_snapshot' => $extra,
            ]);
        }

        if (isset($opcoes['fulfillment'])) {
            /** @var FulfillmentType $fulfillment */
            $fulfillment = $opcoes['fulfillment'];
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

        if (($opcoes['criar_pagamento'] ?? true) === false) {
            return $atendimento->fresh();
        }

        $itemsTotal = $opcoes['items_total'] ?? bcmul($preco, (string) $quantidade, 2);
        $grandTotal = $opcoes['grand_total'] ?? $itemsTotal;

        $payment = Payment::factory()->create([
            'attendance_id' => $atendimento->id,
            'items_total' => $itemsTotal,
            'cover_charge_total' => $opcoes['cover_charge_total'] ?? '0.00',
            'service_fee_total' => $opcoes['service_fee_total'] ?? '0.00',
            'delivery_fee_total' => $opcoes['delivery_fee_total'] ?? '0.00',
            'discount_amount' => $opcoes['discount_amount'] ?? '0.00',
            'grand_total' => $grandTotal,
            'change_amount' => $opcoes['change_amount'] ?? '0.00',
            'created_by' => null,
        ]);

        $methods = $opcoes['methods'] ?? [['method' => 'cash', 'amount' => $grandTotal]];

        foreach ($methods as $method) {
            $payment->paymentItems()->create([
                'method' => $method['method'],
                'amount' => $method['amount'],
            ]);
        }

        return $atendimento->fresh();
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    protected function criarNota(Venue $venue, Attendance $attendance, array $atributos = []): FiscalNote
    {
        $tentativa = (int) ($atributos['tentativa'] ?? 1);

        return FiscalNote::factory()->create(array_merge([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => $tentativa,
            'chave_idempotencia' => sprintf('%s:%s:%d', $venue->id, $attendance->id, $tentativa),
            'valor_total' => $attendance->payment?->grand_total ?? '10.00',
            'origem' => 'manual',
            'canal' => CanalFiscal::Salao,
            'estado' => FiscalNoteEstado::Aguardando,
        ], $atributos));
    }

    /**
     * @return array<string, mixed>
     */
    protected function respostaNfcePendente(string $referencia, bool $replay = false): NotaFlowsResposta
    {
        $cabecalhos = $replay ? ['Idempotent-Replay' => 'true'] : [];

        return new NotaFlowsResposta(
            $replay ? 200 : 202,
            ['dados' => [
                'referencia' => $referencia,
                'estado' => 'pendente',
                'ambiente' => 'homologacao',
            ]],
            $cabecalhos,
        );
    }

    protected function centavos(string $valor): int
    {
        return RateioFiscal::centavosDe($valor);
    }
}
