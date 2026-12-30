<?php

namespace App\Enums;

/**
 * Ambiente do emitente na NotaFlows (fase-10, T10.1).
 *
 * A fonte da verdade é o provedor (`GET /v1/emitentes`); o Neurabar nunca
 * persiste o ambiente localmente (D1/D2).
 */
enum AmbienteFiscal: string
{
    case Homologacao = 'homologacao';
    case Producao = 'producao';
}
