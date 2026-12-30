<?php

namespace App\Jobs\NotaFlows;

use App\Actions\NotaFlows\EmitirNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoReagendadaException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job idempotente de emissão de NFC-e (T5.5, D3, D10, D12).
 */
class EmitirNfceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 6;

    public function __construct(
        public readonly string $venueId,
        public readonly string $fiscalNoteId,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900, 1800];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->fiscalNoteId))->releaseAfter(60)->expireAfter(300),
        ];
    }

    public function handle(EmitirNfceAction $action): void
    {
        $venue = Venue::query()->find($this->venueId);

        if ($venue === null) {
            Log::warning('notaflows.emissao.venue_inexistente', ['venue_id' => $this->venueId]);

            return;
        }

        $sync = $this->emConexaoSync();

        try {
            app(ExecutarNoContextoDoVenue::class)->executar($venue, function () use ($action): void {
                $action->execute($this->fiscalNoteId);
            });
        } catch (EmissaoReagendadaException $e) {
            if ($sync) {
                return;
            }

            $this->release($e->segundos());

            return;
        } catch (NotaFlowsException $e) {
            if ($sync) {
                return;
            }

            throw $e;
        } catch (Throwable $e) {
            if ($sync) {
                return;
            }

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $venue = Venue::query()->find($this->venueId);

        if ($venue === null) {
            Log::warning('notaflows.emissao.venue_inexistente', ['venue_id' => $this->venueId]);

            return;
        }

        app(ExecutarNoContextoDoVenue::class)->executar($venue, function (): void {
            $nota = FiscalNote::query()->whereKey($this->fiscalNoteId)->first();

            if ($nota === null) {
                return;
            }

            if (in_array($nota->estado, [FiscalNoteEstado::Pendente, FiscalNoteEstado::Recusada], true)) {
                return;
            }

            $nota->forceFill([
                'estado' => FiscalNoteEstado::Falhou,
                'motivo_codigo' => 'emissao_esgotada',
                'motivo_detalhe' => null,
            ])->save();

            Log::warning('notaflows.emissao.falhou', [
                'venue_id' => (string) $nota->venue_id,
                'fiscal_note_id' => (string) $nota->getKey(),
                'estado' => FiscalNoteEstado::Falhou->value,
                'codigo' => 'emissao_esgotada',
                'status_http' => null,
            ]);
        });
    }

    private function emConexaoSync(): bool
    {
        if ($this->job !== null) {
            $conexao = $this->job->getConnectionName();

            if (is_string($conexao) && $conexao !== '') {
                return $conexao === 'sync';
            }
        }

        if (is_string($this->connection) && $this->connection !== '') {
            return $this->connection === 'sync';
        }

        return config('queue.default') === 'sync';
    }
}
