<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsTransferencia;
use Illuminate\Console\Command;
use Throwable;

/**
 * Polling agendado dos pedidos de transferência devedores (T9.5/D7).
 *
 * Um erro em um pedido não interrompe os demais; exit 1 se algum falhou.
 */
class NotaFlowsTransferenciasAcompanharCommand extends Command
{
    protected $signature = 'notaflows:transferencias:acompanhar';

    protected $description = 'Acompanha os pedidos de transferência abertos (polling com backoff).';

    public function handle(): int
    {
        $lote = (int) config('notaflows.transferencia.lote', 50);
        $lote = $lote > 0 ? $lote : 50;

        $pedidos = NotaFlowsTransferencia::query()
            ->abertas()
            ->devidas(now())
            ->orderBy('proxima_consulta_em')
            ->limit($lote)
            ->get();

        $acao = $this->laravel->make(AcompanharTransferenciaNotaFlowsAction::class);
        $falhou = false;

        foreach ($pedidos as $pedido) {
            try {
                $resultado = $acao->execute($pedido);
                $this->line(sprintf('%s %s ok', $resultado->venue_id, $resultado->estado->value));
            } catch (NotaFlowsProvisionamentoException $e) {
                $falhou = true;
                $this->linhaDeErro($pedido, $e->codigo());
            } catch (NotaFlowsException $e) {
                $falhou = true;
                $this->linhaDeErro($pedido, $e->codigo() ?? 'erro_desconhecido');
            } catch (Throwable) {
                $falhou = true;
                $this->linhaDeErro($pedido, 'erro_desconhecido');
            }
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }

    private function linhaDeErro(NotaFlowsTransferencia $pedido, string $codigo): void
    {
        $estado = $pedido->fresh()?->estado?->value ?? $pedido->estado?->value ?? '-';

        $this->line(sprintf('%s %s %s', $pedido->venue_id, $estado, $codigo));
    }
}
