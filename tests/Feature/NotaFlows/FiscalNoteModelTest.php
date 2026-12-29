<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Model FiscalNote: mass assignment, unicidade e escopo por venue (T5.1, D2, D4).
 *
 * Referência do plano: FiscalNoteModelTest.
 */
class FiscalNoteModelTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_mass_assignment_ignorado(): void
    {
        $venue = Venue::factory()->create();
        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        $nota = new FiscalNote;

        try {
            $nota->fill([
                'venue_id' => $venue->id,
                'attendance_id' => $attendance->id,
                'estado' => 'pendente',
                'payload' => ['x' => 1],
                'referencia' => (string) Str::uuid(),
                'motivo_codigo' => 'comanda_nao_fechada',
            ]);
        } catch (MassAssignmentException) {
            // Em ambientes com preventSilentlyDiscardingAttributes o fill() lança.
        }

        $this->assertSame([], $nota->getFillable());
        $this->assertSame([], $nota->getAttributes());
        $this->assertNull($nota->estado);
        $this->assertNull($nota->payload);
        $this->assertNull($nota->referencia);
        $this->assertNull($nota->motivo_codigo);
    }

    public function test_unique_attendance_tentativa(): void
    {
        $venue = Venue::factory()->create();
        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 1,
        ]);

        $this->expectException(QueryException::class);

        FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 1,
        ]);
    }

    public function test_scope_de_venue_filtra_notas_de_outro_venue(): void
    {
        $venueA = Venue::factory()->create();
        $venueB = Venue::factory()->create();

        $notaA = FiscalNote::factory()->create(['venue_id' => $venueA->id]);
        FiscalNote::factory()->count(2)->create(['venue_id' => $venueB->id]);

        app()->instance('tenant', $venueA);
        app()->instance('operational_connection', 'operation_default_1');
        app()->instance('operational_is_dedicated', false);

        $ids = FiscalNote::query()->pluck('id')->all();

        $this->assertSame([$notaA->id], $ids);
    }

    public function test_estado_viva_cobre_os_cinco_estados(): void
    {
        $vivos = [
            FiscalNoteEstado::Aguardando,
            FiscalNoteEstado::Enviando,
            FiscalNoteEstado::Pendente,
            FiscalNoteEstado::BloqueadaProvedor,
            FiscalNoteEstado::Falhou,
        ];

        foreach (FiscalNoteEstado::cases() as $estado) {
            $this->assertSame(
                in_array($estado, $vivos, true),
                $estado->viva(),
                "viva() errado para {$estado->value}",
            );
        }

        $this->assertTrue(FiscalNoteEstado::Pendente->terminalNestaFase());
        $this->assertTrue(FiscalNoteEstado::Recusada->terminalNestaFase());
        $this->assertTrue(FiscalNoteEstado::Bloqueada->terminalNestaFase());
        $this->assertFalse(FiscalNoteEstado::Falhou->terminalNestaFase());
    }
}
