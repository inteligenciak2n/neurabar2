<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class NotaFlowsTransferenciaModelTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_scopes_abertas_e_devidas(): void
    {
        $venue = Venue::factory()->create();
        $outroVenue = Venue::factory()->create();
        $agora = now();

        // Negativo: final (venue_aberta_id NULL).
        NotaFlowsTransferencia::factory()->recusada()->create([
            'venue_id' => $venue->id,
            'tentativa' => 1,
        ]);

        // Negativo: aberta mas com proxima_consulta_em futura.
        $futura = NotaFlowsTransferencia::factory()->create([
            'venue_id' => Venue::factory()->create()->id,
            'tentativa' => 1,
            'proxima_consulta_em' => $agora->copy()->addMinutes(10),
        ]);

        // Positivo: aberta, próxima nula.
        $abertaSemProxima = NotaFlowsTransferencia::factory()->create([
            'venue_id' => Venue::factory()->create()->id,
            'tentativa' => 1,
            'proxima_consulta_em' => null,
        ]);

        // Positivo: aberta, próxima vencida (com ruído de outro venue).
        $abertaVencida = NotaFlowsTransferencia::factory()->create([
            'venue_id' => $outroVenue->id,
            'tentativa' => 1,
            'proxima_consulta_em' => $agora->copy()->subMinute(),
        ]);

        $abertas = NotaFlowsTransferencia::query()->abertas()->pluck('id')->all();

        $this->assertContains($futura->id, $abertas);
        $this->assertContains($abertaSemProxima->id, $abertas);
        $this->assertContains($abertaVencida->id, $abertas);
        $this->assertCount(3, $abertas);

        $devidas = NotaFlowsTransferencia::query()->devidas($agora)->pluck('id')->all();

        $this->assertNotContains($futura->id, $devidas);
        $this->assertContains($abertaSemProxima->id, $devidas);
        $this->assertContains($abertaVencida->id, $devidas);
        $this->assertCount(2, $devidas);
    }

    public function test_casts_e_relacao_venue(): void
    {
        $venue = Venue::factory()->create();

        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $venue->id,
            'escopos' => ['notas:emitir', 'webhooks:gerir'],
            'expira_em' => now()->addHours(72),
            'proxima_consulta_em' => now()->addMinutes(5),
        ])->fresh();

        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame(['notas:emitir', 'webhooks:gerir'], $transferencia->escopos);
        $this->assertSame(1, $transferencia->tentativa);
        $this->assertNotNull($transferencia->expira_em);
        $this->assertNotNull($transferencia->proxima_consulta_em);
        $this->assertSame($venue->id, $transferencia->venue->id);
    }
}
