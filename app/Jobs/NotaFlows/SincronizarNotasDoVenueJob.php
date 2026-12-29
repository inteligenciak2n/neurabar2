<?php

namespace App\Jobs\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Polling de reconciliação de um venue (T6.7, D9).
 *
 * Consulta no máximo `lote_notas` notas devidas; 429/5xx/credencial inválida
 * interrompem o venue no tick e reagendam as notas devidas com backoff.
 */
class SincronizarNotasDoVenueJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $venueId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('sinc-venue:'.$this->venueId))->releaseAfter(60)->expireAfter(300),
        ];
    }

    public function handle(SincronizarFiscalNoteAction $sincronizar): void
    {
        $venue = Venue::query()->find($this->venueId);

        if ($venue === null) {
            return;
        }

        app(ExecutarNoContextoDoVenue::class)->executar($venue, function () use ($venue, $sincronizar): void {
            $agora = now();
            $lote = max(1, (int) config('notaflows.sincronizacao.lote_notas', 15));

            $notas = $this->filtrarDevidas(
                FiscalNote::query()
                    ->whereNotNull('referencia')
                    ->whereNull('sincronizacao_expirada_em'),
            )
                ->where('proxima_sincronizacao_em', '<=', $agora)
                ->orderBy('proxima_sincronizacao_em')
                ->limit($lote)
                ->get();

            $falhas = (int) $notas->max('tentativas_sync');

            foreach ($notas as $nota) {
                try {
                    $sincronizar->execute((string) $nota->referencia, 'polling');
                } catch (NotaFlowsLimiteException|NotaFlowsServidorException|NotaFlowsConexaoException) {
                    $this->reagendarDevidas($agora, $falhas);

                    break;
                } catch (NotaFlowsAutenticacaoException|NotaFlowsProvisionamentoException $e) {
                    Log::warning('notaflows.sincronizacao.venue_interrompido', [
                        'venue_id' => (string) $venue->id,
                        'codigo' => $e instanceof NotaFlowsException
                            ? ($e->codigo() ?? 'nao_autenticado')
                            : $e->codigo(),
                    ]);

                    $this->reagendarDevidas($agora, $falhas);

                    break;
                }
            }

            $this->recalcularDica($venue);
        });
    }

    private function reagendarDevidas(Carbon $agora, int $falhas): void
    {
        $segundos = (int) min(60 * (2 ** max(0, $falhas)), 3600);

        $this->filtrarDevidas(
            FiscalNote::query()
                ->whereNotNull('referencia')
                ->whereNull('sincronizacao_expirada_em'),
        )
            ->where('proxima_sincronizacao_em', '<=', $agora)
            ->update(['proxima_sincronizacao_em' => $agora->copy()->addSeconds($segundos)]);
    }

    private function recalcularDica(Venue $venue): void
    {
        $minimo = $this->filtrarDevidas(
            FiscalNote::query()
                ->whereNotNull('referencia')
                ->whereNull('sincronizacao_expirada_em'),
        )
            ->whereNotNull('proxima_sincronizacao_em')
            ->min('proxima_sincronizacao_em');

        NotaFlowsOrganizacao::query()
            ->where('venue_id', $venue->id)
            ->update([
                'proxima_sincronizacao_em' => $minimo !== null ? Carbon::parse((string) $minimo) : null,
            ]);
    }

    /**
     * Conjunto devido do polling (T7.4, D7): estados em sincronização ou
     * `autorizada` com cancelamento pendente.
     *
     * @template TBuilder of \Illuminate\Database\Eloquent\Builder<FiscalNote>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    private function filtrarDevidas($query)
    {
        return $query->where(function ($consulta): void {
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
    }
}
