<?php

namespace App\Services\NotaFlows;

final class NotaFlowsCabecalhos
{
    public static function userAgent(): string
    {
        $versao = config('app.version');
        $versao = is_string($versao) && trim($versao) !== '' ? $versao : 'dev';

        return sprintf(
            'Neurabar/%s notaflows-contrato/%s',
            $versao,
            (string) config('notaflows.contract_version', '2.0.0'),
        );
    }
}
