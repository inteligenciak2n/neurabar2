<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Models\Settings\VenueSettings;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Selo somente leitura da NFC-e na tela de pagamento (T5.8, D9).
 *
 * Referência do plano: PaymentFiscalSeloTest.
 */
class PaymentFiscalSeloTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_pagamento_show_expoe_estado_da_nota_somente_leitura(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Attendant);
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        $atendimento = $this->criarComandaFechadaPaga($venue, ['code' => 'A1']);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::BloqueadaProvedor,
            'motivo_codigo' => 'emissao_bloqueada_por_inadimplencia',
        ]);

        $this->get(route('payment.show', $atendimento->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payment/Index')
                ->where('fiscalNote.estado', 'bloqueada_provedor')
                ->where('fiscalNote.mensagem', 'Issuance is blocked by the fiscal provider due to an open invoice.')
                ->missing('fiscalNote.referencia')
                ->missing('fiscalNote.payload')
                ->missing('fiscalNote.chave_idempotencia'));

        $conteudo = (string) $this->get(route('payment.show', $atendimento->id))->getContent();
        $this->assertStringNotContainsString($nota->chave_idempotencia, $conteudo);
    }
}
