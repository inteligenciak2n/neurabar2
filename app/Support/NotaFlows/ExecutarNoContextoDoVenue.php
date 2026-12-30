<?php

namespace App\Support\NotaFlows;

use App\Models\Tenant\Venue;
use App\Services\TenantConnectionResolver;
use Closure;

/**
 * Define o contexto do venue para execução de jobs/comandos e restaura o
 * contexto anterior ao final, inclusive em exceção (D11, T5.5).
 */
final class ExecutarNoContextoDoVenue
{
    public function __construct(private readonly TenantConnectionResolver $resolver) {}

    public function executar(Venue $venue, Closure $fn): mixed
    {
        $chaves = ['tenant', 'operational_connection', 'operational_is_dedicated'];
        $tinha = [];
        $anteriores = [];

        foreach ($chaves as $chave) {
            $tinha[$chave] = app()->bound($chave);

            if ($tinha[$chave]) {
                $anteriores[$chave] = app($chave);
            }
        }

        try {
            $venue->loadMissing('corporation');

            app()->instance('tenant', $venue);
            app()->instance('operational_connection', $this->resolver->resolve($venue));
            app()->instance('operational_is_dedicated', (bool) $venue->corporation?->is_dedicated);

            return $fn();
        } finally {
            foreach ($chaves as $chave) {
                if ($tinha[$chave]) {
                    app()->instance($chave, $anteriores[$chave]);
                } else {
                    app()->forgetInstance($chave);
                }
            }
        }
    }
}
