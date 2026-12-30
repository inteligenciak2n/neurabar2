<?php

namespace App\Services\NotaFlows;

/**
 * Documento binário baixado da NotaFlows (XML/PDF) em memória (T6.1, D6).
 *
 * Nunca é persistido no Neurabar: o controller devolve o conteúdo ao operador.
 */
final readonly class NotaFlowsArquivo
{
    public function __construct(
        public string $conteudo,
        public string $contentType,
    ) {}
}
