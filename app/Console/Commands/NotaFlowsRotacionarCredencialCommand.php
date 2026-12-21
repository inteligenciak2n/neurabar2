<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\RotacionarCredencialNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Tenant\Venue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Rotaciona o segredo da credencial delegada do venue (T2.9). Nunca imprime segredo.
 */
class NotaFlowsRotacionarCredencialCommand extends Command
{
    protected $signature = 'notaflows:rotacionar-credencial {venue : UUID do venue}';

    protected $description = 'Rotaciona a credencial delegada NotaFlows de um venue.';

    public function handle(): int
    {
        $venueId = (string) $this->argument('venue');

        if (! Str::isUuid($venueId)) {
            $this->error('Invalid venue UUID.');

            return self::FAILURE;
        }

        $venue = Venue::query()->find($venueId);

        if ($venue === null) {
            $this->error('Venue not found.');

            return self::FAILURE;
        }

        try {
            $vinculo = $this->laravel->make(RotacionarCredencialNotaFlowsAction::class)->execute($venue);
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->line($e->getMessage());
            $this->line('codigo: '.$e->codigo());

            return self::FAILURE;
        } catch (NotaFlowsException $e) {
            $this->line($e->getMessage());
            $this->line('status: '.($e->status() ?? '-'));
            $this->line('codigo: '.($e->codigo() ?? '-'));

            return self::FAILURE;
        }

        $this->line('estado: '.$vinculo->estado->value);
        $this->line('organizacao_uuid: '.($vinculo->organizacao_uuid ?? '-'));
        $this->line('credencial_client_id: '.($vinculo->credencial_client_id ?? '-'));

        return self::SUCCESS;
    }
}
