<?php

namespace App\Exceptions\NotaFlows;

use RuntimeException;

/**
 * Segunda gravação do snapshot fiscal sem substituição explícita (T4.5, D6).
 */
final class SnapshotFiscalJaGravadoException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The fiscal snapshot was already recorded for this order item.');
    }

    public function codigo(): string
    {
        return 'snapshot_fiscal_ja_gravado';
    }
}
