<?php

namespace App\Actions\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Services\Audit\AuditLogger;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;

/**
 * Reenvia a mesma tentativa/chave/payload (T5.7, D9).
 */
final class ReenviarEmissaoNfceAction
{
    public function execute(FiscalNote $nota, string $usuarioId): FiscalNote
    {
        return DB::connection(OperationalConnection::current())->transaction(function () use ($nota): FiscalNote {
            $locked = FiscalNote::query()->whereKey($nota->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->estado->podeReenviar($locked->motivo_codigo)) {
                throw new EmissaoNfceNaoPermitidaException('estado_nao_permite_reenvio');
            }

            $estadoAnterior = $locked->estado->value;

            $locked->forceFill([
                'estado' => FiscalNoteEstado::Aguardando,
                'motivo_codigo' => null,
                'motivo_detalhe' => null,
            ])->save();

            EmitirNfceJob::dispatch((string) $locked->venue_id, (string) $locked->id);

            AuditLogger::record('notaflows.nfce.reenviada', $locked, ['estado' => $estadoAnterior], [
                'attendance_id' => (string) $locked->attendance_id,
                'tentativa' => (int) $locked->tentativa,
                'estado' => FiscalNoteEstado::Aguardando->value,
            ]);

            return $locked->refresh();
        });
    }
}
