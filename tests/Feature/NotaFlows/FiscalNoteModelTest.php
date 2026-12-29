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

    public function test_estado_viva_cobre_os_estados_vivos(): void
    {
        $naoVivos = [
            FiscalNoteEstado::Rejeitada,
            FiscalNoteEstado::Recusada,
            FiscalNoteEstado::Bloqueada,
        ];

        foreach (FiscalNoteEstado::cases() as $estado) {
            $this->assertSame(
                ! in_array($estado, $naoVivos, true),
                $estado->viva(),
                "viva() errado para {$estado->value}",
            );
        }
    }

    public function test_cancelamento_fora_do_fillable_e_hidden(): void
    {
        $venue = Venue::factory()->create();
        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        $nota = new FiscalNote;

        try {
            $nota->fill([
                'cancelamento_estado' => 'solicitando',
                'cancelamento_tentativa' => 1,
                'cancelamento_justificativa' => 'Texto de justificativa qualquer',
                'cancelamento_chave_idempotencia' => 'venue:nota:cancel:1',
            ]);
        } catch (MassAssignmentException) {
            // Em ambientes com preventSilentlyDiscardingAttributes o fill() lança.
        }

        $this->assertSame([], $nota->getAttributes());

        $nota = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'cancelamento_estado' => 'recusado',
            'cancelamento_tentativa' => 1,
            'cancelamento_justificativa' => 'Texto de justificativa secreto',
            'cancelamento_chave_idempotencia' => 'venue:nota:cancel:1',
        ]);

        $array = $nota->toArray();
        $this->assertArrayNotHasKey('cancelamento_justificativa', $array);
        $this->assertArrayNotHasKey('cancelamento_chave_idempotencia', $array);
    }

    public function test_pode_sincronizar_manual_com_cancelamento_pendente(): void
    {
        $venue = Venue::factory()->create();
        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        $comSolicitado = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'solicitado',
        ]);
        $comSolicitando = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'solicitando',
        ]);
        $comExpirado = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 3,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'expirado',
        ]);
        $comRecusado = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 4,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'recusado',
        ]);
        $comum = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 5,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => null,
        ]);
        $cancelada = FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $attendance->id,
            'tentativa' => 6,
            'estado' => FiscalNoteEstado::Cancelada,
            'referencia' => (string) Str::uuid(),
            'cancelamento_estado' => 'confirmado',
        ]);

        $this->assertTrue($comSolicitado->podeSincronizarManual());
        $this->assertTrue($comSolicitando->podeSincronizarManual());
        $this->assertTrue($comExpirado->podeSincronizarManual());
        $this->assertFalse($comRecusado->podeSincronizarManual());
        $this->assertFalse($comum->podeSincronizarManual());
        $this->assertFalse($cancelada->podeSincronizarManual());
    }

    public function test_terminal_nesta_fase(): void
    {
        $this->assertFalse(FiscalNoteEstado::Pendente->terminalNestaFase());
        $this->assertTrue(FiscalNoteEstado::Recusada->terminalNestaFase());
        $this->assertTrue(FiscalNoteEstado::Bloqueada->terminalNestaFase());
        $this->assertFalse(FiscalNoteEstado::Falhou->terminalNestaFase());

        foreach ([
            FiscalNoteEstado::Autorizada,
            FiscalNoteEstado::Rejeitada,
            FiscalNoteEstado::Denegada,
            FiscalNoteEstado::Cancelada,
            FiscalNoteEstado::Erro,
        ] as $estado) {
            $this->assertTrue($estado->terminalNestaFase(), 'terminalNestaFase esperado true para '.$estado->value);
        }

        foreach ([
            FiscalNoteEstado::EmContingencia,
            FiscalNoteEstado::Indeterminada,
        ] as $estado) {
            $this->assertFalse($estado->terminalNestaFase());
        }
    }
}
