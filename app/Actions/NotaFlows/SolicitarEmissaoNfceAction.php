<?php

namespace App\Actions\NotaFlows;

use App\Enums\AttendanceStatus;
use App\Enums\CanalFiscal;
use App\Enums\FiscalNoteEstado;
use App\Enums\ModuleCode;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\Billing\ModuleAccessService;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cria a tentativa de emissão de NFC-e de uma comanda fechada (T5.6, D1, D3, D4).
 */
final class SolicitarEmissaoNfceAction
{
    public function __construct(
        private readonly ModuleAccessService $moduleAccess,
    ) {}

    public function execute(Attendance $attendance, string $origem, ?string $usuarioId = null): FiscalNote
    {
        return $this->solicitar($attendance, $origem, $usuarioId, true, null);
    }

    /**
     * Cria a nota já bloqueada (venue não pronto no gatilho automático), sem job.
     */
    public function criarBloqueada(Attendance $attendance, string $origem, string $motivoCodigo): FiscalNote
    {
        return $this->solicitar($attendance, $origem, null, false, $motivoCodigo);
    }

    /**
     * Cria a nota aguardando sem despachar job (usado pelo smoke síncrono).
     */
    public function criarSemDespacho(Attendance $attendance, string $origem, ?string $usuarioId = null): FiscalNote
    {
        return $this->solicitar($attendance, $origem, $usuarioId, false, null);
    }

    private function solicitar(
        Attendance $attendance,
        string $origem,
        ?string $usuarioId,
        bool $despachar,
        ?string $motivoCodigo,
    ): FiscalNote {
        if (! in_array($origem, ['manual', 'automatica'], true)) {
            throw new InvalidArgumentException('Origem inválida para emissão de NFC-e.');
        }

        $nota = DB::connection(OperationalConnection::current())->transaction(function () use (
            $attendance,
            $origem,
            $usuarioId,
            $despachar,
            $motivoCodigo,
        ): FiscalNote {
            $venue = Venue::query()->find($attendance->venue_id);

            if ($venue === null || ! $this->moduleAccess->allows($venue, ModuleCode::FiscalNote)) {
                throw new EmissaoNfceNaoPermitidaException('modulo_indisponivel');
            }

            $locked = Attendance::query()->whereKey($attendance->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new EmissaoNfceNaoPermitidaException('comanda_nao_fechada');
            }

            $locked->load(['payment.paymentItems', 'deliveryOrder']);

            if ($locked->status !== AttendanceStatus::Closed) {
                throw new EmissaoNfceNaoPermitidaException('comanda_nao_fechada');
            }

            $payment = $locked->payment;

            if ($payment === null || ! $payment->isSettled()) {
                throw new EmissaoNfceNaoPermitidaException('pagamento_nao_liquidado');
            }

            $notasDaComanda = FiscalNote::query()
                ->where('attendance_id', $locked->id)
                ->get();

            if ($notasDaComanda->contains(static fn (FiscalNote $existente): bool => $existente->estado->viva())) {
                throw new EmissaoNfceNaoPermitidaException('nota_em_andamento');
            }

            $tentativa = ((int) $notasDaComanda->max('tentativa')) + 1;
            $canal = $locked->deliveryOrder !== null ? CanalFiscal::Delivery : CanalFiscal::Salao;
            $estadoInicial = $motivoCodigo === null ? FiscalNoteEstado::Aguardando : FiscalNoteEstado::Bloqueada;

            $nova = (new FiscalNote)->forceFill([
                'venue_id' => $locked->venue_id,
                'attendance_id' => $locked->id,
                'tentativa' => $tentativa,
                'tipo' => 'nfce',
                'estado' => $estadoInicial,
                'origem' => $origem,
                'canal' => $canal,
                'solicitada_por' => $usuarioId,
                'chave_idempotencia' => sprintf('%s:%s:%d', $locked->venue_id, $locked->id, $tentativa),
                'motivo_codigo' => $motivoCodigo,
                'valor_total' => $payment->grand_total,
                'tentativas_envio' => 0,
            ]);

            $nova->save();

            if ($despachar && $estadoInicial === FiscalNoteEstado::Aguardando) {
                EmitirNfceJob::dispatch((string) $locked->venue_id, (string) $nova->id);
            }

            return $nova->refresh();
        });

        if ($origem === 'manual' && $motivoCodigo === null) {
            AuditLogger::record('notaflows.nfce.solicitada', $nota, null, [
                'attendance_id' => (string) $nota->attendance_id,
                'tentativa' => (int) $nota->tentativa,
                'estado' => $nota->estado->value,
            ]);
        }

        return $nota;
    }
}
