<?php

namespace App\Enums;

/**
 * Estado de processamento de uma entrega de webhook persistida (T6.2, D13).
 */
enum NotaFlowsWebhookEventoStatus: string
{
    case Recebido = 'recebido';
    case Processado = 'processado';
    case Ignorado = 'ignorado';
    case Falhou = 'falhou';
}
