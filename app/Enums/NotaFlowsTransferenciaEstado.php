<?php

namespace App\Enums;

use ValueError;

/**
 * Estados locais + estados do provedor do pedido de transferência (D3).
 */
enum NotaFlowsTransferenciaEstado: string
{
    case Pendente = 'pendente';
    case Solicitada = 'solicitada';
    case Consentida = 'consentida';
    case Aprovada = 'aprovada';
    case Recusada = 'recusada';
    case Expirada = 'expirada';
    case Cancelada = 'cancelada';
    case EmArbitragem = 'em_arbitragem';
    case Concluida = 'concluida';
    case AguardandoCota = 'aguardando_cota';
    case AguardandoConversaoManual = 'aguardando_conversao_manual';
    case Bloqueada = 'bloqueada';

    /**
     * Os 8 estados que o provedor devolve (os demais são locais do Neurabar).
     *
     * @var list<string>
     */
    public const VALORES_PROVEDOR = [
        'solicitada',
        'consentida',
        'aprovada',
        'recusada',
        'expirada',
        'cancelada',
        'em_arbitragem',
        'concluida',
    ];

    public static function deProvedor(string $valor): self
    {
        if (! in_array($valor, self::VALORES_PROVEDOR, true)) {
            throw new ValueError(sprintf('Estado de transferência desconhecido no provedor [%s].', $valor));
        }

        return self::from($valor);
    }

    /**
     * Estados que encerram o ciclo local sem retomada (Concluida fica de fora:
     * só encerra após a retomada do vínculo local).
     */
    public function final(): bool
    {
        return in_array($this, [
            self::Recusada,
            self::Expirada,
            self::Cancelada,
            self::Bloqueada,
        ], true);
    }

    public function aguardaTitularOuOrigem(): bool
    {
        return in_array($this, [
            self::Solicitada,
            self::Consentida,
            self::Aprovada,
            self::EmArbitragem,
        ], true);
    }
}
