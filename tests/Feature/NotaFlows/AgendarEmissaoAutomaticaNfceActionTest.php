<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AgendarEmissaoAutomaticaNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Enums\FulfillmentType;
use App\Models\Fiscal\FiscalNote;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Gatilho automático por canal no fechamento (T5.6, D8, RD4).
 *
 * Referência do plano: AgendarEmissaoAutomaticaNfceActionTest.
 */
class AgendarEmissaoAutomaticaNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_gatilho_manual_nao_cria_nota(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($atendimento);

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_gatilho_por_canal_salao_e_delivery(): void
    {
        $venueSalao = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_salao' => 'automatico']);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $salao = $this->criarComandaFechadaPaga($venueSalao);
        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($salao);

        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->where('attendance_id', $salao->id)->count());

        $deliveryOutroCanal = $this->criarComandaFechadaPaga($venueSalao, [
            'fulfillment' => FulfillmentType::Pickup,
        ]);
        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($deliveryOutroCanal);
        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->where('attendance_id', $deliveryOutroCanal->id)->count());

        $venueDelivery = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_delivery' => 'automatico']);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $entrega = $this->criarComandaFechadaPaga($venueDelivery, [
            'fulfillment' => FulfillmentType::Delivery,
        ]);
        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($entrega);

        $notaEntrega = FiscalNote::withoutGlobalScopes()->where('attendance_id', $entrega->id)->first();
        $this->assertNotNull($notaEntrega);
        $this->assertSame('delivery', $notaEntrega->canal->value);
        $this->assertSame(FiscalNoteEstado::Pendente, $notaEntrega->fresh()->estado);

        $salaoOutroCanal = $this->criarComandaFechadaPaga($venueDelivery);
        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($salaoOutroCanal);
        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->where('attendance_id', $salaoOutroCanal->id)->count());
    }

    public function test_venue_nao_pronto_cria_nota_bloqueada(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: [
            'nfce_gatilho_salao' => 'automatico',
            'emitente_referencia' => null,
            'emitente_cadastrado_em' => null,
        ]);
        $atendimento = $this->criarComandaFechadaPaga($venue);

        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($atendimento);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $atendimento->id)->first();
        $this->assertNotNull($nota);
        $this->assertSame(FiscalNoteEstado::Bloqueada, $nota->estado);
        $this->assertSame('venue_fiscal_incompleto', $nota->motivo_codigo);
        $this->assertSame('automatica', $nota->origem);
        $this->assertNull($nota->payload);
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_modulo_inativo_nao_cria_nota(): void
    {
        $venue = $this->criarVenueComFiscal(
            moduloAtivo: false,
            settingsOverrides: ['nfce_gatilho_salao' => 'automatico'],
        );
        $atendimento = $this->criarComandaFechadaPaga($venue);

        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($atendimento);

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_pagamento_nao_liquidado_nao_cria_nota(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_salao' => 'automatico']);
        $atendimento = $this->criarComandaFechadaPaga($venue, [
            'grand_total' => '10.00',
            'methods' => [['method' => 'cash', 'amount' => '5.00']],
        ]);

        app(AgendarEmissaoAutomaticaNfceAction::class)->execute($atendimento);

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }
}
