<?php

namespace App\Exceptions\NotaFlows;

use RuntimeException;
use Throwable;

/**
 * Item sem dados fiscais suficientes para emissão (T4.3, D7, fail-closed).
 */
final class CatalogoFiscalIncompletoException extends RuntimeException
{
    /**
     * @param  list<array{origem: 'produto'|'combo'|'venue'|'item', id: ?string, nome: ?string, campos: list<string>}>  $pendencias
     */
    public function __construct(
        private readonly array $pendencias,
        ?Throwable $previous = null,
    ) {
        parent::__construct('The fiscal catalog has incomplete data.', 0, $previous);
    }

    public function codigo(): string
    {
        return 'catalogo_fiscal_incompleto';
    }

    /**
     * @return list<array{origem: 'produto'|'combo'|'venue'|'item', id: ?string, nome: ?string, campos: list<string>}>
     */
    public function pendencias(): array
    {
        return $this->pendencias;
    }
}
