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
    case Autorizada = 'autorizada';
    case Rejeitada = 'rejeitada';
    case Denegada = 'denegada';
    case Cancelada = 'cancelada';
    case Erro = 'erro';
    case EmContingencia = 'em_contingencia';
    case Indeterminada = 'indeterminada';

    /**
     * Estados que bloqueiam nova emissão da mesma comanda (D4b/D8).
     */
    public function viva(): bool
    {
        return in_array($this, [
            self::Aguardando,
            self::Enviando,
            self::Pendente,
            self::BloqueadaProvedor,
            self::Falhou,
            self::Autorizada,
            self::Denegada,
            self::Cancelada,
            self::Erro,
            self::EmContingencia,
            self::Indeterminada,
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
     * Reemissão cria nova tentativa/chave (D9, D8 da fase-6).
     */
    public function podeReemitir(): bool
    {
        return in_array($this, [self::Bloqueada, self::Recusada, self::Rejeitada], true);
    }

    /**
     * Estados terminais nesta fase (recusada/bloqueada locais e terminais do provedor).
     */
    public function terminalNestaFase(): bool
    {
        return in_array($this, [
            self::Autorizada,
            self::Rejeitada,
            self::Denegada,
            self::Cancelada,
            self::Erro,
            self::Recusada,
            self::Bloqueada,
        ], true);
    }

    /**
     * Ranque monotônico das transições do provedor (D8, fase-6).
     */
    public function ranque(): int
    {
        return match ($this) {
            self::Pendente => 1,
            self::EmContingencia => 2,
            self::Indeterminada => 3,
            self::Autorizada, self::Rejeitada, self::Denegada, self::Erro => 4,
            self::Cancelada => 5,
            default => 0,
        };
    }

    public function terminalDoProvedor(): bool
    {
        return in_array($this, [
            self::Autorizada,
            self::Rejeitada,
            self::Denegada,
            self::Cancelada,
            self::Erro,
        ], true);
    }

    public function emSincronizacao(): bool
    {
        return in_array($this, [
            self::Pendente,
            self::EmContingencia,
            self::Indeterminada,
        ], true);
    }

    public function podeSincronizarManual(): bool
    {
        return $this->emSincronizacao() || $this === self::Erro;
    }

    /**
     * Só nota autorizada é cancelável localmente (T7.2, D4).
     */
    public function podeCancelar(): bool
    {
        return $this === self::Autorizada;
    }

    /**
     * Mapeamento fail-closed do estado do provedor (D7); desconhecido => null.
     */
    public static function doProvedor(string $valor): ?self
    {
        return match (strtolower(trim($valor))) {
            'pendente', 'em_processamento' => self::Pendente,
            'autorizada' => self::Autorizada,
            'rejeitada' => self::Rejeitada,
            'denegada' => self::Denegada,
            'cancelada' => self::Cancelada,
            'erro' => self::Erro,
            'em_contingencia' => self::EmContingencia,
            'indeterminada' => self::Indeterminada,
            default => null,
        };
    }
}
