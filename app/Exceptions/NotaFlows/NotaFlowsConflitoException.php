<?php

namespace App\Exceptions\NotaFlows;

final class NotaFlowsConflitoException extends NotaFlowsException
{
    public function ehTransitoria(): bool
    {
        return $this->codigo() === 'operacao_em_andamento';
    }
}
