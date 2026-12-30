<?php

namespace App\Exceptions\NotaFlows;

use InvalidArgumentException;
use RuntimeException;

/**
 * Erros de domínio do provisionamento do vínculo NotaFlows do venue.
 */
final class NotaFlowsProvisionamentoException extends RuntimeException
{
    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'venue_inativo',
        'venue_sem_documento',
        'documento_invalido',
        'usuario_inicial_ausente',
        'provisionamento_em_andamento',
        'vinculo_em_estado_invalido',
        'vinculo_inexistente',
        'credencial_irrecuperavel',
        'credencial_resposta_invalida',
        'organizacao_resposta_invalida',
        'organizacao_nao_ativa',
        'fiscal_em_andamento',
        'organizacao_em_transferencia',
        'organizacao_nao_resolvida',
        'email_dominio_do_representante',
        'transferencia_indisponivel',
    ];

    public function __construct(string $message, private readonly string $codigo)
    {
        if (! in_array($codigo, self::CODIGOS, true)) {
            throw new InvalidArgumentException(sprintf('Código de provisionamento desconhecido [%s].', $codigo));
        }

        parent::__construct($message);
    }

    public function codigo(): string
    {
        return $this->codigo;
    }
}
