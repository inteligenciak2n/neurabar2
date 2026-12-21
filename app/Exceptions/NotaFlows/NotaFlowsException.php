<?php

namespace App\Exceptions\NotaFlows;

use RuntimeException;

/**
 * Base das exceções tipadas da integração NotaFlows.
 *
 * A mensagem nunca contém corpo da requisição, Authorization, secret, token
 * nem PFX; detalhe do problem+json entra apenas pelo getter `detalhe()`
 * (já truncado pelo leitor).
 */
class NotaFlowsException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $erros
     */
    public function __construct(
        string $message = '',
        private readonly ?int $status = null,
        private readonly ?string $codigo = null,
        private readonly ?string $titulo = null,
        private readonly ?string $detalhe = null,
        private readonly array $erros = [],
        private readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function codigo(): ?string
    {
        return $this->codigo;
    }

    public function titulo(): ?string
    {
        return $this->titulo;
    }

    public function detalhe(): ?string
    {
        return $this->detalhe;
    }

    /**
     * @return array<string, mixed>
     */
    public function erros(): array
    {
        return $this->erros;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function ehTransitoria(): bool
    {
        return false;
    }
}
