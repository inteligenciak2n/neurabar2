<?php

namespace App\Exceptions\NotaFlows;

final class NotaFlowsConexaoException extends NotaFlowsException
{
    public function ehTransitoria(): bool
    {
        return true;
    }
}
