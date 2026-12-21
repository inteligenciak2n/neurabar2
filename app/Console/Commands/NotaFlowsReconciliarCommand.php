<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\ReconciliarOrganizacoesNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reconciliação dos vínculos locais com a listagem do revendedor (T2.8).
 *
 * Exit 0 = sucesso sem divergências; 2 = divergências estruturais; 1 = erro.
 */
class NotaFlowsReconciliarCommand extends Command
{
    protected $signature = 'notaflows:reconciliar';

    protected $description = 'Reconcilia os vínculos NotaFlows locais com GET /v1/revendedor/organizacoes.';

    public function handle(): int
    {
        try {
            $resultado = $this->laravel->make(ReconciliarOrganizacoesNotaFlowsAction::class)->execute();
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->line($e->getMessage());
            $this->line('codigo: '.$e->codigo());

            return self::FAILURE;
        } catch (NotaFlowsException $e) {
            $this->line($e->getMessage());
            $this->line('status: '.($e->status() ?? '-'));
            $this->line('codigo: '.($e->codigo() ?? '-'));

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->line($e->getMessage());

            return self::FAILURE;
        }

        $this->line('atualizadas: '.$resultado['atualizadas']);
        $this->line('divergencias: '.count($resultado['divergencias']));

        foreach ($resultado['divergencias'] as $divergencia) {
            $this->line(sprintf(
                '%s organizacao_uuid=%s venue_id=%s',
                $divergencia['tipo'],
                $divergencia['organizacao_uuid'] ?? '-',
                $divergencia['venue_id'] ?? '-',
            ));
        }

        return $resultado['divergencias'] === [] ? self::SUCCESS : 2;
    }
}
