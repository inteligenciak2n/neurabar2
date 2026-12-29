<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Models\Fiscal\FiscalNote;

/**
 * Sincronização manual pelo painel (T6.5, D8).
 */
final class SincronizarFiscalNoteManualAction
{
    public function __construct(private readonly SincronizarFiscalNoteAction $sincronizar) {}

    public function execute(FiscalNote $nota, string $usuarioId): FiscalNote
    {
        if (! $nota->estado->podeSincronizarManual() || $nota->referencia === null) {
            throw new EmissaoNfceNaoPermitidaException('sincronizacao_nao_permitida');
        }

        try {
            $resultado = $this->sincronizar->execute((string) $nota->referencia, 'manual');
        } catch (NotaFlowsException $e) {
            if ($e->ehTransitoria()) {
                throw new EmissaoNfceNaoPermitidaException('provedor_indisponivel');
            }

            throw $e;
        }

        if ($resultado === null) {
            throw new EmissaoNfceNaoPermitidaException('sincronizacao_nao_permitida');
        }

        return $resultado;
    }
}
