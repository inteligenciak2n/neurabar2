<?php

namespace App\Enums;

/**
 * Estado local do cancelamento de uma NFC-e (T7.2, D3).
 *
 * Vive em coluna própria (`cancelamento_estado`) sem alterar o `estado` fiscal,
 * que continua refletindo apenas a verdade do provedor.
 */
enum FiscalNoteCancelamentoEstado: string
{
    case Solicitando = 'solicitando';
    case Solicitado = 'solicitado';
    case Confirmado = 'confirmado';
    case Recusado = 'recusado';
    case Expirado = 'expirado';

    public function pendente(): bool
    {
        return in_array($this, [self::Solicitando, self::Solicitado], true);
    }

    public function permiteNovaTentativa(): bool
    {
        return in_array($this, [self::Recusado, self::Expirado], true);
    }
}
