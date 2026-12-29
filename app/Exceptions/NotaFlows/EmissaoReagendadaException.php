<?php

namespace App\Exceptions\NotaFlows;

use RuntimeException;

/**
 * Emissão deve ser reagendada pelo job (429 com Retry-After, D10/D12).
 */
final class EmissaoReagendadaException extends RuntimeException
{
    public function __construct(private readonly int $segundos)
    {
        parent::__construct('NFC-e issuance rescheduled.');
    }

    public function segundos(): int
    {
        return $this->segundos;
    }
}
