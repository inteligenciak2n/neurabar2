<?php

namespace App\Enums;

enum NotaFlowsVinculoEstado: string
{
    case Pendente = 'pendente';
    case OrganizacaoCriada = 'organizacao_criada';
    case Ativo = 'ativo';
    case Suspenso = 'suspenso';
    case Encerrado = 'encerrado';

    public function operavel(): bool
    {
        return $this === self::Ativo;
    }
}
