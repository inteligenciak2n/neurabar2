<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Ponta a ponta: com CPF emite com destinatário, sem CPF emite sem (T11.5).
 *
 * Referência do plano: DocumentoConsumidorPontaAPontaTest.
 */
class DocumentoConsumidorPontaAPontaTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function criarComandaAberta(Venue $venue): Attendance
    {
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->comDadosFiscais()->create([
            'category_id' => $category->id,
            'price' => 10.00,
        ]);

        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => 0,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $attendance->id,
            'order_number' => 1,
            'status' => 'open',
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10.00,
        ]);

        return $attendance;
    }

    public function test_com_cpf_emite_com_destinatario_e_sem_cpf_emite_sem(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_salao' => 'automatico']);
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        $comCpf = $this->criarComandaAberta($venue);
        $semCpf = $this->criarComandaAberta($venue);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('payment.store', $comCpf->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => '529.982.247-25',
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $this->post(route('payment.store', $semCpf->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $notaComCpf = FiscalNote::withoutGlobalScopes()->where('attendance_id', $comCpf->id)->firstOrFail();
        $notaSemCpf = FiscalNote::withoutGlobalScopes()->where('attendance_id', $semCpf->id)->firstOrFail();

        $this->assertSame(FiscalNoteEstado::Pendente, $notaComCpf->estado);
        $this->assertSame(FiscalNoteEstado::Pendente, $notaSemCpf->estado);

        $requisicoes = collect($this->fake->requisicoes())
            ->keyBy(static fn (array $req): string => (string) $req['chaveIdempotencia']);

        $corpoComCpf = $requisicoes->get($notaComCpf->chave_idempotencia)['corpo'];
        $corpoSemCpf = $requisicoes->get($notaSemCpf->chave_idempotencia)['corpo'];

        $this->assertSame(
            ['documento' => '52998224725', 'indicador_ie' => 9],
            $corpoComCpf['destinatario'],
        );
        $this->assertArrayNotHasKey('destinatario', $corpoSemCpf);
        $this->assertNotSame($corpoComCpf, $corpoSemCpf);
    }
}
