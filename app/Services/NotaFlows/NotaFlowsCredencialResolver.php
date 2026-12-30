<?php

namespace App\Services\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;

/**
 * Ponto único de leitura do segredo delegado (D8): fases seguintes obtêm o
 * principal do venue por aqui, sem tocar em `credencial_secret`.
 */
final class NotaFlowsCredencialResolver
{
    public function principalDoVenue(Venue $venue): NotaFlowsPrincipal
    {
        $vinculo = NotaFlowsOrganizacao::query()
            ->where('venue_id', $venue->id)
            ->first();

        if ($vinculo === null) {
            throw new NotaFlowsProvisionamentoException(
                'Vínculo NotaFlows não existe para este venue.',
                'vinculo_inexistente',
            );
        }

        $clientId = $vinculo->credencial_client_id;
        $clientSecret = $vinculo->credencial_secret;

        if (! $vinculo->estado->operavel()
            || ! is_string($clientId)
            || $clientId === ''
            || ! is_string($clientSecret)
            || $clientSecret === '') {
            throw new NotaFlowsProvisionamentoException(
                'Vínculo NotaFlows não está operacional.',
                'vinculo_em_estado_invalido',
            );
        }

        $escopos = config('notaflows.escopos_credencial_delegada', []);

        if (! is_array($escopos)) {
            $escopos = [];
        }

        $escopos = array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos));

        return NotaFlowsPrincipal::delegado($clientId, $clientSecret, $escopos);
    }
}
