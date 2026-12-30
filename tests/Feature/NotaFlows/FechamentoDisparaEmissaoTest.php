<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AgendarEmissaoAutomaticaNfceAction;
use App\Actions\Orders\CloseAttendanceAction;
use App\Enums\AttendanceStatus;
use App\Enums\FiscalNoteEstado;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\DeliveryOrder;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Hook no fechamento da comanda (T5.6, D8, D4, D12).
 *
 * Referência do plano: FechamentoDisparaEmissaoTest.
 */
class FechamentoDisparaEmissaoTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @param  array<string, mixed>  $settingsOverrides
     * @return array{venue: Venue, attendance: Attendance, order: Order, product: Product}
     */
    private function prepararComandaAberta(array $settingsOverrides = [], bool $comKds = false, bool $delivery = false): array
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: $settingsOverrides);

        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        if ($comKds) {
            CorporationModule::factory()->create([
                'corporation_id' => $venue->corporation_id,
                'module_code' => ModuleCode::Kds->value,
                'status' => ModuleStatus::Active,
            ]);
            VenueModule::factory()->create([
                'venue_id' => $venue->id,
                'module_code' => ModuleCode::Kds->value,
                'status' => ModuleStatus::Active,
            ]);
        }

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $categoria = Category::factory()->create(['menu_id' => $menu->id]);
        $produto = Product::factory()->comDadosFiscais()->create([
            'category_id' => $categoria->id,
            'price' => 10.00,
        ]);

        $atendimento = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => 0,
        ]);

        $pedido = Order::factory()->create([
            'attendance_id' => $atendimento->id,
            'order_number' => 1,
            'status' => $delivery ? 'ready' : 'open',
        ]);

        OrderItem::factory()->create([
            'order_id' => $pedido->id,
            'product_id' => $produto->id,
            'quantity' => 1,
            'unit_price' => 10.00,
        ]);

        return ['venue' => $venue, 'attendance' => $atendimento, 'order' => $pedido, 'product' => $produto];
    }

    public function test_pagamento_integral_em_salao_automatico_emite_nfce(): void
    {
        $ctx = $this->prepararComandaAberta(['nfce_gatilho_salao' => 'automatico']);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('payment.store', $ctx['attendance']->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $this->assertSame(AttendanceStatus::Closed, $ctx['attendance']->fresh()->status);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $ctx['attendance']->id)->first();
        $this->assertNotNull($nota);
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame('salao', $nota->canal->value);
        $this->assertSame('automatica', $nota->origem);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/nfce', $requisicoes[0]['caminho']);
        $this->assertSame('presencial', $requisicoes[0]['corpo']['presenca']);
        $this->assertSame('10.00', $requisicoes[0]['corpo']['valor_total']);
    }

    public function test_delivery_entregue_dispara_com_gatilho_delivery(): void
    {
        $ctx = $this->prepararComandaAberta([
            'nfce_gatilho_salao' => 'manual',
            'nfce_gatilho_delivery' => 'automatico',
        ], comKds: true, delivery: true);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $deliveryOrder = DeliveryOrder::factory()->delivery()->create([
            'venue_id' => $ctx['venue']->id,
            'attendance_id' => $ctx['attendance']->id,
            'delivery_fee' => 0,
        ]);
        $deliveryOrder->paymentMethods()->create(['method' => 'cash', 'amount' => '10.00']);

        $this->put(route('kitchen.orders.advance-delivery-status', $ctx['order']->id))->assertRedirect();
        $this->assertSame(AttendanceStatus::Open, $ctx['attendance']->fresh()->status);

        $this->put(route('kitchen.orders.advance-delivery-status', $ctx['order']->id))->assertRedirect();
        $this->assertSame(AttendanceStatus::Closed, $ctx['attendance']->fresh()->status);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $ctx['attendance']->id)->first();
        $this->assertNotNull($nota);
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame('delivery', $nota->canal->value);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('entrega', $requisicoes[0]['corpo']['presenca']);
    }

    public function test_pagamento_parcial_nao_dispara(): void
    {
        $ctx = $this->prepararComandaAberta(['nfce_gatilho_salao' => 'automatico']);

        $this->post(route('payment.store', $ctx['attendance']->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '5.00']],
        ])->assertRedirect();

        $this->assertSame(AttendanceStatus::Open, $ctx['attendance']->fresh()->status);
        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_rollback_do_pagamento_nao_deixa_nota_nem_job(): void
    {
        config(['queue.default' => 'database']);

        $ctx = $this->prepararComandaAberta(['nfce_gatilho_salao' => 'automatico']);

        $this->app->instance(CloseAttendanceAction::class, new class extends CloseAttendanceAction
        {
            public function execute(Attendance $attendance, bool $requirePayment = true): Attendance
            {
                parent::execute($attendance, $requirePayment);

                throw new RuntimeException('falha forçada após o hook');
            }
        });

        $this->post(route('payment.store', $ctx['attendance']->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertStatus(500);

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
        $this->assertSame(0, Payment::withoutGlobalScopes()->where('attendance_id', $ctx['attendance']->id)->count());
        $this->assertSame(0, DB::connection('saas')->table('jobs')->count());
    }

    public function test_falha_do_hook_nao_impede_o_fechamento(): void
    {
        $ctx = $this->prepararComandaAberta(['nfce_gatilho_salao' => 'automatico']);

        $this->app->instance(AgendarEmissaoAutomaticaNfceAction::class, new class extends AgendarEmissaoAutomaticaNfceAction
        {
            public function __construct() {}

            public function execute(Attendance $attendance): void
            {
                throw new RuntimeException('hook explosivo');
            }
        });

        $this->post(route('payment.store', $ctx['attendance']->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(AttendanceStatus::Closed, $ctx['attendance']->fresh()->status);
        $this->assertNotNull($ctx['attendance']->fresh()->payment);
        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_job_so_roda_apos_commit(): void
    {
        config(['queue.default' => 'database']);

        $ctx = $this->prepararComandaAberta(['nfce_gatilho_salao' => 'automatico']);

        $this->post(route('payment.store', $ctx['attendance']->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $this->assertSame(AttendanceStatus::Closed, $ctx['attendance']->fresh()->status);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $ctx['attendance']->id)->first();
        $this->assertNotNull($nota);
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->estado);

        $jobs = DB::connection('saas')->table('jobs')->get();
        $this->assertCount(1, $jobs);
        $this->assertStringContainsString((string) $nota->id, (string) $jobs->first()->payload);
        $this->assertCount(0, $this->fake->requisicoes());
    }
}
