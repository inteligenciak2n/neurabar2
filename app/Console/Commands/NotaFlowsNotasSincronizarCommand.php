<?php

namespace App\Console\Commands;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Jobs\NotaFlows\SincronizarNotasDoVenueJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Polling de reconciliação por venue usando a dica em saas (T6.7, D9).
 */
class NotaFlowsNotasSincronizarCommand extends Command
{
    protected $signature = 'notaflows:notas:sincronizar {--reindexar : Recalcula a dica de sincronização sem consultar o provedor}';

    protected $description = 'Enfileira a sincronização das notas dos venues com dica vencida.';

    public function handle(): int
    {
        if ($this->option('reindexar')) {
            return $this->reindexar();
        }

        $agora = now();
        $lote = max(1, (int) config('notaflows.sincronizacao.lote_venues', 20));

        $vinculos = NotaFlowsOrganizacao::query()
            ->where('estado', NotaFlowsVinculoEstado::Ativo->value)
            ->whereNotNull('proxima_sincronizacao_em')
            ->where('proxima_sincronizacao_em', '<=', $agora)
            ->orderBy('proxima_sincronizacao_em')
            ->orderBy('id')
            ->limit($lote)
            ->get();

        foreach ($vinculos as $vinculo) {
            SincronizarNotasDoVenueJob::dispatch((string) $vinculo->venue_id);
        }

        $this->line($vinculos->count().' venues enfileirados');

        return self::SUCCESS;
    }

    private function reindexar(): int
    {
        $agora = now();
        $total = 0;

        $vinculos = NotaFlowsOrganizacao::query()
            ->where('estado', NotaFlowsVinculoEstado::Ativo->value)
            ->orderBy('id')
            ->get();

        foreach ($vinculos as $vinculo) {
            $venue = Venue::query()->find($vinculo->venue_id);

            if ($venue === null) {
                continue;
            }

            app(ExecutarNoContextoDoVenue::class)->executar($venue, function () use ($vinculo, $agora): void {
                $base = FiscalNote::query()
                    ->whereNotNull('referencia')
                    ->whereNull('sincronizacao_expirada_em')
                    ->where(function ($consulta): void {
                        $consulta->whereIn('estado', [
                            FiscalNoteEstado::Pendente->value,
                            FiscalNoteEstado::EmContingencia->value,
                            FiscalNoteEstado::Indeterminada->value,
                        ])->orWhere(function ($cancelamento): void {
                            $cancelamento->where('estado', FiscalNoteEstado::Autorizada->value)
                                ->whereIn('cancelamento_estado', [
                                    FiscalNoteCancelamentoEstado::Solicitando->value,
                                    FiscalNoteCancelamentoEstado::Solicitado->value,
                                ]);
                        });
                    });

                (clone $base)->whereNull('proxima_sincronizacao_em')
                    ->update(['proxima_sincronizacao_em' => $agora]);

                $minimo = (clone $base)->whereNotNull('proxima_sincronizacao_em')->min('proxima_sincronizacao_em');

                NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update([
                    'proxima_sincronizacao_em' => $minimo !== null ? Carbon::parse((string) $minimo) : null,
                ]);
            });

            $total++;
        }

        $this->line($total.' vínculos reindexados');

        return self::SUCCESS;
    }
}
