<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Enums\FiscalNoteEstado;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * LGPD: o documento do consumidor nunca aparece em log, auditoria, motivo ou painel cru (T11.5, D7).
 *
 * Referência do plano: DocumentoConsumidorNaoVazaTest.
 */
class DocumentoConsumidorNaoVazaTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const CPF = '52998224725';

    private const CPF_FORMATADO = '529.982.247-25';

    private const CPF_MASCARADO = '***.982.247-**';

    private const CNPJ = '11222333000181';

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

    public function test_documento_nao_aparece_em_log_auditoria_ou_resposta(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_salao' => 'automatico']);
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);
        $attendance = $this->criarComandaAberta($venue);

        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $referencia = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => self::CPF_FORMATADO,
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $attendance->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);

        // Painel: máscara no campo dedicado, nunca o número cru nem o formatado completo.
        $painel = $this->get(route('fiscal-note.index'));
        $painel->assertOk()->assertInertia(fn ($page) => $page
            ->where('notas.data.0.documento_consumidor_mascarado', self::CPF_MASCARADO)
            ->missing('notas.data.0.payload'));
        $conteudoPainel = (string) $painel->getContent();
        $this->assertStringNotContainsString(self::CPF, $conteudoPainel);
        $this->assertStringNotContainsString(self::CPF_FORMATADO, $conteudoPainel);

        // Rejeição do provedor via sincronização.
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'rejeitada',
                'ambiente' => 'homologacao',
                'codigo_status' => 204,
                'motivo' => 'Rejeição: CPF inválido na SEFAZ',
            ],
        ]));

        app(SincronizarFiscalNoteAction::class)->execute($referencia, 'webhook');

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Rejeitada, $nota->estado);

        // Correção do documento (auditada por flags).
        $this->patchJson(route('fiscal-note.documento-consumidor', $nota->id), [
            'customer_document' => self::CNPJ,
        ])->assertStatus(200);

        $this->assertSame(self::CNPJ, $attendance->fresh()->customer_document);

        $textoLogs = implode("\n", array_map(
            static fn ($registro): string => $registro->message.' '.json_encode($registro->context),
            $handler->getRecords(),
        ));

        $this->assertStringContainsString('notaflows.emissao.enviada', $textoLogs);

        $auditorias = AuditLog::query()->get();
        $this->assertTrue($auditorias->contains(
            static fn (AuditLog $auditoria): bool => $auditoria->action === 'notaflows.nfce.documento_consumidor_atualizado',
        ));
        $textoAuditoria = (string) json_encode($auditorias->map(
            static fn (AuditLog $auditoria): array => [$auditoria->action, $auditoria->before, $auditoria->after],
        )->all());

        $motivos = (string) json_encode([$nota->motivo_codigo, $nota->motivo_detalhe, $nota->motivo_provedor]);

        $painelFinal = $this->get(route('fiscal-note.index'));
        $painelFinal->assertOk()->assertInertia(fn ($page) => $page
            ->where('notas.data.0.documento_consumidor_mascarado', '**.***.333/0001-**')
            ->missing('notas.data.0.payload'));
        $conteudoPainelFinal = (string) $painelFinal->getContent();

        foreach ([
            'logs' => $textoLogs,
            'auditoria' => $textoAuditoria,
            'motivos' => $motivos,
        ] as $canal => $texto) {
            $this->assertStringNotContainsString(self::CPF, $texto, "CPF vazou em {$canal}.");
            $this->assertStringNotContainsString(self::CPF_FORMATADO, $texto, "CPF formatado vazou em {$canal}.");
            $this->assertStringNotContainsString(self::CPF_MASCARADO, $texto, "CPF mascarado vazou em {$canal}.");
            $this->assertStringNotContainsString(self::CNPJ, $texto, "CNPJ vazou em {$canal}.");
        }

        $this->assertStringNotContainsString(self::CPF, $conteudoPainelFinal);
        $this->assertStringNotContainsString(self::CNPJ, $conteudoPainelFinal);
    }
}
