<?php

namespace App\Exceptions\NotaFlows;

use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use InvalidArgumentException;
use RuntimeException;

/**
 * Regra de negócio da solicitação manual/automática de emissão (T5.6, T5.7).
 */
final class EmissaoNfceNaoPermitidaException extends RuntimeException
{
    /**
     * @var list<string>
     */
    public const CODIGOS = [
        'comanda_nao_fechada',
        'pagamento_nao_liquidado',
        'nota_em_andamento',
        'modulo_indisponivel',
        'estado_nao_permite_reenvio',
        'estado_nao_permite_reemissao',
        'nota_ja_existe_no_provedor',
        'sincronizacao_nao_permitida',
        'provedor_indisponivel',
        'documento_indisponivel',
        'documento_resposta_invalida',
        'documento_temporariamente_indisponivel',
        'documento_nao_editavel',
    ];

    public function __construct(private readonly string $codigo)
    {
        if (! in_array($codigo, self::CODIGOS, true)) {
            throw new InvalidArgumentException(sprintf('Código de emissão desconhecido [%s].', $codigo));
        }

        parent::__construct(NotaFlowsMensagensEmissao::paraCodigo($codigo));
    }

    public function codigo(): string
    {
        return $this->codigo;
    }
}
