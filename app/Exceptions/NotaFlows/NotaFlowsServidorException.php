<?php

namespace App\Exceptions\NotaFlows;

final class NotaFlowsServidorException extends NotaFlowsException
{
    public function ehTransitoria(): bool
    {
        return in_array($this->status(), [502, 503, 504], true);
    }
}
