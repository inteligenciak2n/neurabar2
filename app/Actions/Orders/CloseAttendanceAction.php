<?php

namespace App\Actions\Orders;

use App\Actions\NotaFlows\AgendarEmissaoAutomaticaNfceAction;
use App\Enums\AttendanceStatus;
use App\Models\Orders\Attendance;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class CloseAttendanceAction
{
    public function execute(Attendance $attendance, bool $requirePayment = true): Attendance
    {
        if ($attendance->status !== AttendanceStatus::Open) {
            throw ValidationException::withMessages([
                'attendance' => 'Only open attendances can be closed.',
            ]);
        }

        if ($requirePayment && ! $attendance->payment()->exists()) {
            throw ValidationException::withMessages([
                'payment' => 'A payment must be registered before closing the attendance.',
            ]);
        }

        if ($requirePayment) {
            $this->assertTableHasNoUnlinkedItems($attendance);
        }

        $attendance->update([
            'status' => AttendanceStatus::Closed,
            'closed_at' => now(),
            // reset the claim so the next guest at this location can be picked up by anyone.
            'claimed_by_user_id' => null,
        ]);

        $fechada = $attendance->fresh();

        if ($requirePayment) {
            try {
                app(AgendarEmissaoAutomaticaNfceAction::class)->execute($fechada);
            } catch (Throwable $e) {
                report($e);

                Log::warning('notaflows.emissao.agendamento_falhou', [
                    'venue_id' => (string) $fechada->venue_id,
                    'attendance_id' => (string) $fechada->id,
                    'codigo' => null,
                ]);
            }
        }

        return $fechada;
    }

    public function assertTableHasNoUnlinkedItems(Attendance $attendance): void
    {
        if ($attendance->service_location_id === null) {
            return;
        }

        $hasUnlinkedItems = Attendance::query()
            ->open()
            ->where('venue_id', $attendance->venue_id)
            ->where('service_location_id', $attendance->service_location_id)
            ->needingTabLink()
            ->whereHas('orders.items')
            ->exists();

        if ($hasUnlinkedItems) {
            throw ValidationException::withMessages([
                'attendance' => 'Link a tab before closing this table.',
            ]);
        }
    }
}
