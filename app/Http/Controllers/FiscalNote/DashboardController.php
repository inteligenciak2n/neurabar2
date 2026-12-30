<?php

namespace App\Http\Controllers\FiscalNote;

use App\Enums\AttendanceStatus;
use App\Enums\FiscalNoteEstado;
use App\Http\Controllers\Controller;
use App\Http\Resources\FiscalNoteResource;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Settings\VenueFiscalSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $venueId = (string) app('tenant')->id;
        $estadoQuery = $request->query('estado');
        $validos = array_map(static fn (FiscalNoteEstado $estado): string => $estado->value, FiscalNoteEstado::cases());
        $filtro = is_string($estadoQuery) && in_array($estadoQuery, $validos, true) ? $estadoQuery : null;

        $query = FiscalNote::query()
            ->with([
                'attendance:id,code,venue_id,customer_document',
                'attendance.orders:id,attendance_id,order_number',
                'attendance.fiscalNotes:id,attendance_id,tentativa,estado',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($filtro !== null) {
            $query->where('estado', $filtro);
        }

        $notas = $query->paginate(25)->withQueryString();

        $contagensBrutas = FiscalNote::query()
            ->selectRaw('estado, count(*) as total')
            ->groupBy('estado')
            ->pluck('total', 'estado');

        $contagens = [];

        foreach (FiscalNoteEstado::cases() as $estado) {
            $contagens[$estado->value] = (int) ($contagensBrutas[$estado->value] ?? 0);
        }

        $settings = VenueFiscalSettings::query()->where('venue_id', $venueId)->first();

        return Inertia::render('FiscalNote/Index', [
            'notas' => FiscalNoteResource::collection($notas),
            'semNota' => $this->semNota($venueId),
            'contagens' => $contagens,
            'filtro' => $filtro,
            'certificadoAlerta' => $settings?->certificado_alerta_vencimento_em?->toIso8601String(),
        ]);
    }

    /**
     * @return list<array{id: string, codigo_comanda: ?string, canal: string, grand_total: string, closed_at: ?string}>
     */
    private function semNota(string $venueId): array
    {
        $limite = now()->subDays(30);

        $atendimentos = Attendance::query()
            ->where('venue_id', $venueId)
            ->where('status', AttendanceStatus::Closed->value)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $limite)
            ->whereNotIn('id', FiscalNote::query()->select('attendance_id'))
            ->whereHas('payment', function ($query): void {
                $query->whereRaw(
                    'COALESCE((SELECT SUM(pi.amount) FROM payment_items pi WHERE pi.payment_id = payments.id), 0) >= payments.grand_total - 0.01',
                );
            })
            ->with(['payment', 'deliveryOrder', 'orders:id,attendance_id,order_number'])
            ->orderByDesc('closed_at')
            ->limit(25)
            ->get();

        return $atendimentos->map(function (Attendance $atendimento): array {
            $codigo = $atendimento->code;

            if ($codigo === null || trim((string) $codigo) === '') {
                $numero = $atendimento->orders->first()?->order_number;
                $codigo = $numero !== null ? (string) $numero : null;
            }

            return [
                'id' => (string) $atendimento->id,
                'codigo_comanda' => $codigo,
                'canal' => $atendimento->deliveryOrder !== null ? 'delivery' : 'salao',
                'grand_total' => (string) ($atendimento->payment?->grand_total ?? '0.00'),
                'closed_at' => $atendimento->closed_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
