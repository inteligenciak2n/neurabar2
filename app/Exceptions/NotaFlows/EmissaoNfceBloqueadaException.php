<?php

namespace App\Exceptions\NotaFlows;

use RuntimeException;
use Throwable;

/**
 * Bloqueio local (fail-closed) da montagem da NFC-e (T5.3, D10).
 */
final class EmissaoNfceBloqueadaException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $detalhe
     */
    public function __construct(
        private readonly string $codigo,
        private readonly array $detalhe = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct('NFC-e issuance blocked: '.$codigo, 0, $previous);
    }

    public function codigo(): string
    {
        return $this->codigo;
    }

    /**
     * @return array<string, mixed>
     */
    public function detalhe(): array
    {
        return $this->detalhe;
    }
}
