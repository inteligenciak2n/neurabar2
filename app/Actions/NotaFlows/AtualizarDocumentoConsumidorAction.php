<?php

namespace App\Actions\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Services\Audit\AuditLogger;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;

/**
 * Corrige/limpa o CPF/CNPJ do consumidor de uma nota rejeitada mais recente (T11.4, D6, D7).
 *
 * A auditoria guarda apenas flags (`tem_documento`, `tipo`), nunca o número.
 */
final class AtualizarDocumentoConsumidorAction
{
    public function execute(FiscalNote $nota, ?string $documento, string $usuarioId): void
    {
        DB::connection(OperationalConnection::current())->transaction(function () use ($nota, $documento): void {
            $referencia = FiscalNote::query()->whereKey($nota->id)->first();

            if ($referencia === null) {
                throw new EmissaoNfceNaoPermitidaException('documento_nao_editavel');
            }

            $attendance = Attendance::query()
                ->whereKey($referencia->attendance_id)
                ->lockForUpdate()
                ->first();

            if ($attendance === null) {
                throw new EmissaoNfceNaoPermitidaException('documento_nao_editavel');
            }

            $notas = FiscalNote::query()
                ->where('attendance_id', $attendance->id)
                ->lockForUpdate()
                ->get();

            $locked = $notas->firstWhere('id', $referencia->id);

            if ($locked === null || $locked->estado !== FiscalNoteEstado::Rejeitada) {
                throw new EmissaoNfceNaoPermitidaException('documento_nao_editavel');
            }

            if ((int) $locked->tentativa !== (int) $notas->max('tentativa')) {
                throw new EmissaoNfceNaoPermitidaException('documento_nao_editavel');
            }

            if ($notas->contains(static fn (FiscalNote $existente): bool => (string) $existente->id !== (string) $locked->id
                && $existente->estado->viva())) {
                throw new EmissaoNfceNaoPermitidaException('documento_nao_editavel');
            }

            $anterior = $attendance->customer_document;

            $attendance->customer_document = $documento;
            $attendance->save();

            AuditLogger::record('notaflows.nfce.documento_consumidor_atualizado', $attendance, [
                'tem_documento' => $anterior !== null,
                'tipo' => self::tipo($anterior),
            ], [
                'tem_documento' => $attendance->customer_document !== null,
                'tipo' => self::tipo($attendance->customer_document),
            ]);
        });
    }

    private static function tipo(?string $documento): ?string
    {
        return match (strlen((string) $documento)) {
            11 => 'cpf',
            14 => 'cnpj',
            default => null,
        };
    }
}
