<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Models\Settings\VenueSettings;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Selo da NFC-e na comanda com estado do cancelamento (T7.5, D3).
 *
 * Referência do plano: PaymentControllerFiscalNoteTest.
 */
class PaymentControllerFiscalNoteTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_selo_traz_cancelamento_estado(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Attendant);
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        $atendimentoSolicitado = $this->criarComandaFechadaPaga($venue, ['code' => 'C1']);
        $this->criarNota($venue, $atendimentoSolicitado, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'solicitado',
            'cancelamento_solicitada_em' => now(),
        ]);

        $this->get(route('payment.show', $atendimentoSolicitado->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fiscalNote.estado', 'autorizada')
                ->where('fiscalNote.cancelamento_estado', 'solicitado'));

        $atendimentoConfirmado = $this->criarComandaFechadaPaga($venue, ['code' => 'C2']);
        $this->criarNota($venue, $atendimentoConfirmado, [
            'estado' => FiscalNoteEstado::Cancelada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'confirmado',
            'cancelada_em' => now(),
        ]);

        $this->get(route('payment.show', $atendimentoConfirmado->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fiscalNote.estado', 'cancelada')
                ->where('fiscalNote.cancelamento_estado', 'confirmado'));
    }
}
