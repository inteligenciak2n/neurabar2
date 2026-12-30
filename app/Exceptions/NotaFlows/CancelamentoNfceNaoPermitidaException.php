<?php

namespace App\Exceptions\NotaFlows;

use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use InvalidArgumentException;
use RuntimeException;

/**
 * Regra de negócio do cancelamento de NFC-e (T7.3, D9).
 */
final class CancelamentoNfceNaoPermitidaException extends RuntimeException
{
    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'nota_nao_cancelavel',
        'nota_ja_cancelada',
        'cancelamento_em_andamento',
        'cancelamento_recusado',
        'provedor_indisponivel',
        'vinculo_indisponivel',
        'acesso_negado',
        'revendedor_suspenso',
        'revendedor_encerrado',
        'vinculo_sem_escopo',
    ];

    public function __construct(private readonly string $codigo)
    {
        if (! in_array($codigo, self::CODIGOS, true)) {
            throw new InvalidArgumentException(sprintf('Código de cancelamento desconhecido [%s].', $codigo));
        }

        parent::__construct(NotaFlowsMensagensEmissao::paraCodigo($codigo));
    }

    public function codigo(): string
    {
        return $this->codigo;
    }
}
