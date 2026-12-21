<?php

namespace App\Exceptions\NotaFlows;

final class NotaFlowsLimiteException extends NotaFlowsException
{
    public function ehTransitoria(): bool
    {
        return true;
    }
}
