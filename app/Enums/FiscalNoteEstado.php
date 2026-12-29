<?php

namespace App\Enums;

enum FiscalNoteEstado: string
{
    case Aguardando = 'aguardando';
    case Enviando = 'enviando';
    case Pendente = 'pendente';
    case Bloqueada = 'bloqueada';
    case BloqueadaProvedor = 'bloqueada_provedor';
    case Recusada = 'recusada';
    case Falhou = 'falhou';

    /**
     * Estados que bloqueiam nova emissão da mesma comanda (D4b).
     */
    public function viva(): bool
    {
        return in_array($this, [
            self::Aguardando,
            self::Enviando,
            self::Pendente,
            self::BloqueadaProvedor,
            self::Falhou,
        ], true);
    }

    /**
     * Reenvio usa a mesma tentativa/chave/payload (D9).
     */
    public function podeReenviar(?string $motivo = null): bool
    {
        return match ($this) {
            self::Falhou, self::BloqueadaProvedor => true,
            self::Bloqueada => in_array($motivo, ['venue_fiscal_incompleto', 'vinculo_indisponivel'], true),
            default => false,
        };
    }

    /**
     * Reemissão cria nova tentativa/chave (D9); a action valida o motivo de bloqueio.
     */
    public function podeReemitir(): bool
    {
        return in_array($this, [self::Bloqueada, self::Recusada], true);
    }

    /**
     * Estados terminais nesta fase (pendente, recusada, bloqueada).
     */
    public function terminalNestaFase(): bool
    {
        return in_array($this, [self::Pendente, self::Recusada, self::Bloqueada], true);
    }
}
