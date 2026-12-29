<?php

namespace App\Jobs\NotaFlows;

use App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction;
use App\Actions\NotaFlows\RegistrarAlertaCertificadoAction;
use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Processa uma entrega de webhook persistida (T6.6, D5, D11, D13, D14).
 *
 * Recebe só o id do evento (nunca corpo/segredo); o estado vem do GET
 * autoritativo; o contexto do venue é restaurado pelo `Executar`.
 */
class ProcessarWebhookNotaFlowsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 6;

    public function __construct(public readonly string $eventoId) {}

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
            (new WithoutOverlapping($this->eventoId))->releaseAfter(60)->expireAfter(300),
        ];
    }

    public function handle(
        SincronizarFiscalNoteAction $sincronizar,
        RegistrarAlertaCertificadoAction $alertaCertificado,
        AcompanharTransferenciaNotaFlowsAction $acompanharTransferencia,
    ): void {
        $evento = NotaFlowsWebhookEvento::query()->find($this->eventoId);

        if ($evento === null) {
            return;
        }

        if (in_array($evento->status, [
            NotaFlowsWebhookEventoStatus::Processado,
            NotaFlowsWebhookEventoStatus::Ignorado,
        ], true)) {
            return;
        }

        $evento->forceFill(['tentativas' => ((int) $evento->tentativas) + 1])->save();

        try {
            $sucesso = match ($evento->origem_tipo) {
                'vinculo' => $this->processarVinculo($evento, $sincronizar, $alertaCertificado),
                'transferencia' => $this->processarTransferencia($evento, $acompanharTransferencia),
                default => $this->ignorar($evento, 'origem_desconhecida'),
            };
        } catch (NotaFlowsException $e) {
            if ($e->ehTransitoria()) {
                throw $e;
            }

            $this->marcarFalhou($evento, $e->codigo() ?? 'erro_desconhecido');

            return;
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->marcarFalhou($evento, $e->codigo());

            return;
        } catch (QueryException|PDOException $e) {
            throw $e;
        } catch (Throwable) {
            $this->marcarFalhou($evento, 'erro_interno');

            return;
        }

        if ($sucesso) {
            $evento->forceFill([
                'status' => NotaFlowsWebhookEventoStatus::Processado,
                'erro_codigo' => null,
                'processado_em' => now(),
            ])->save();
        }
    }

    public function failed(Throwable $exception): void
    {
        $evento = NotaFlowsWebhookEvento::query()->find($this->eventoId);

        if ($evento === null) {
            return;
        }

        $codigo = 'falha_permanente';

        if ($exception instanceof NotaFlowsException) {
            $codigo = $exception->codigo() ?? 'falha_permanente';
        } elseif ($exception instanceof NotaFlowsProvisionamentoException) {
            $codigo = $exception->codigo();
        }

        $evento->forceFill([
            'status' => NotaFlowsWebhookEventoStatus::Falhou,
            'erro_codigo' => mb_substr($codigo, 0, 64),
        ])->save();

        Log::critical('notaflows.webhook.falha_permanente', [
            'evento_id' => $this->eventoId,
            'origem_tipo' => $evento->origem_tipo,
            'erro_codigo' => $codigo,
        ]);
    }

    private function processarVinculo(
        NotaFlowsWebhookEvento $evento,
        SincronizarFiscalNoteAction $sincronizar,
        RegistrarAlertaCertificadoAction $alertaCertificado,
    ): bool {
        $vinculo = NotaFlowsOrganizacao::query()->find($evento->origem_id);
        $venue = $vinculo !== null ? Venue::query()->find($vinculo->venue_id) : null;

        if ($venue === null) {
            return $this->ignorar($evento, 'venue_inexistente');
        }

        if ($evento->evento === 'certificado.vencendo') {
            $dados = is_array($evento->dados_minimos) ? $evento->dados_minimos : [];
            $validoAte = $dados['valido_ate'] ?? null;

            app(ExecutarNoContextoDoVenue::class)->executar(
                $venue,
                fn () => $alertaCertificado->execute($venue, is_string($validoAte) ? $validoAte : null),
            );

            return true;
        }

        $referencia = $evento->referencia;

        if ($referencia === null) {
            return $this->ignorar($evento, 'corpo_sem_referencia');
        }

        $resultado = app(ExecutarNoContextoDoVenue::class)->executar(
            $venue,
            fn () => $sincronizar->execute($referencia, 'webhook'),
        );

        if ($resultado === null) {
            $tentativas = (int) $evento->tentativas;

            if ($tentativas <= 4) {
                $atrasos = [30, 60, 120, 300];
                $atraso = $atrasos[min($tentativas - 1, count($atrasos) - 1)];

                if ($this->job !== null) {
                    $this->release($atraso);
                }

                return false;
            }

            Log::warning('notaflows.webhook.nota_desconhecida', [
                'evento_id' => (string) $evento->id,
                'referencia' => $referencia,
            ]);

            return $this->ignorar($evento, 'nota_desconhecida');
        }

        return true;
    }

    private function processarTransferencia(
        NotaFlowsWebhookEvento $evento,
        AcompanharTransferenciaNotaFlowsAction $acompanhar,
    ): bool {
        if (! in_array($evento->evento, ['transferencia.concluida', 'transferencia.recusada'], true)) {
            return $this->ignorar($evento, 'evento_de_outra_origem');
        }

        $transferencia = NotaFlowsTransferencia::query()->find($evento->origem_id);

        if ($transferencia === null) {
            return $this->ignorar($evento, 'transferencia_inexistente');
        }

        $transferencia->forceFill(['proxima_consulta_em' => null])->save();

        $acompanhar->execute($transferencia->refresh(), 5);

        return true;
    }

    private function ignorar(NotaFlowsWebhookEvento $evento, string $codigo): bool
    {
        $evento->forceFill([
            'status' => NotaFlowsWebhookEventoStatus::Ignorado,
            'erro_codigo' => mb_substr($codigo, 0, 64),
            'processado_em' => now(),
        ])->save();

        return false;
    }

    private function marcarFalhou(NotaFlowsWebhookEvento $evento, string $codigo): void
    {
        $evento->forceFill([
            'status' => NotaFlowsWebhookEventoStatus::Falhou,
            'erro_codigo' => mb_substr($codigo, 0, 64),
        ])->save();
    }
}
