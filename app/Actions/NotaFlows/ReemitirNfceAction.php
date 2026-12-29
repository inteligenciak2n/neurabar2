<?php

namespace App\Actions\NotaFlows;

use App\Enums\CanalFiscal;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Services\Audit\AuditLogger;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;

/**
 * Cria nova tentativa com nova chave para dados corrigidos (T5.7, D4c, D9).
 */
final class ReemitirNfceAction
{
    /**
     * @var list<string>
     */
    private const MOTIVOS_RETOMAVEIS = [
        'venue_fiscal_incompleto',
        'vinculo_indisponivel',
    ];

    public function execute(FiscalNote $nota, string $usuarioId): FiscalNote
    {
        return DB::connection(OperationalConnection::current())->transaction(function () use ($nota, $usuarioId): FiscalNote {
            $referencia = FiscalNote::query()->whereKey($nota->id)->first();

            if ($referencia === null) {
                throw new EmissaoNfceNaoPermitidaException('estado_nao_permite_reemissao');
            }

            $attendance = Attendance::query()
                ->whereKey($referencia->attendance_id)
                ->lockForUpdate()
                ->first();

            if ($attendance === null) {
                throw new EmissaoNfceNaoPermitidaException('estado_nao_permite_reemissao');
            }

            $notas = FiscalNote::query()
                ->where('attendance_id', $attendance->id)
                ->lockForUpdate()
                ->get();

            $locked = $notas->firstWhere('id', $referencia->id);

            if ($locked === null) {
                throw new EmissaoNfceNaoPermitidaException('estado_nao_permite_reemissao');
            }

            if ($notas->contains(static fn (FiscalNote $existente): bool => $existente->referencia !== null
                && $existente->estado !== FiscalNoteEstado::Rejeitada)) {
                throw new EmissaoNfceNaoPermitidaException('nota_ja_existe_no_provedor');
            }

            if ($notas->contains(static fn (FiscalNote $existente): bool => $existente->estado->viva())) {
                throw new EmissaoNfceNaoPermitidaException('nota_em_andamento');
            }

            if (! $locked->estado->podeReemitir()
                || ($locked->estado === FiscalNoteEstado::Bloqueada
                    && in_array($locked->motivo_codigo, self::MOTIVOS_RETOMAVEIS, true))) {
                throw new EmissaoNfceNaoPermitidaException('estado_nao_permite_reemissao');
            }

            $attendance->loadMissing(['payment.paymentItems', 'deliveryOrder']);
            $tentativa = ((int) $notas->max('tentativa')) + 1;
            $canal = $attendance->deliveryOrder !== null ? CanalFiscal::Delivery : CanalFiscal::Salao;

            $nova = (new FiscalNote)->forceFill([
                'venue_id' => $attendance->venue_id,
                'attendance_id' => $attendance->id,
                'tentativa' => $tentativa,
                'tipo' => 'nfce',
                'estado' => FiscalNoteEstado::Aguardando,
                'origem' => 'manual',
                'canal' => $canal,
                'solicitada_por' => $usuarioId,
                'chave_idempotencia' => sprintf('%s:%s:%d', $attendance->venue_id, $attendance->id, $tentativa),
                'valor_total' => $attendance->payment?->grand_total ?? $locked->valor_total,
                'tentativas_envio' => 0,
            ]);

            $nova->save();

            EmitirNfceJob::dispatch((string) $attendance->venue_id, (string) $nova->id);

            AuditLogger::record('notaflows.nfce.reemitida', $nova, [
                'estado' => $locked->estado->value,
                'tentativa' => (int) $locked->tentativa,
            ], [
                'attendance_id' => (string) $attendance->id,
                'tentativa' => $tentativa,
                'estado' => FiscalNoteEstado::Aguardando->value,
            ]);

            return $nova->refresh();
        });
    }
}
