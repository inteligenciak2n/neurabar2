<?php

namespace App\Enums;

/**
 * Estado do webhook do vínculo no provedor (T6.2, D3).
 */
enum NotaFlowsWebhookEstado: string
{
    case Ausente = 'ausente';
    case Ativo = 'ativo';
    case Recriar = 'recriar';
    case BloqueadoAllowlist = 'bloqueado_allowlist';
    case Falhou = 'falhou';
}
