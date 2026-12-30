<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\EncerrarVinculoNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Tenant\Venue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Encerra o vínculo NotaFlows do venue (T2.9). Nunca imprime segredo.
 */
class NotaFlowsEncerrarVinculoCommand extends Command
{
    protected $signature = 'notaflows:encerrar-vinculo
                            {venue : UUID do venue}
                            {--force : Não pede confirmação}';

    protected $description = 'Encerra o vínculo NotaFlows de um venue e descarta a credencial local.';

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

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Use --force in non-interactive mode.');

                return self::FAILURE;
            }

            if (! $this->confirm('Encerrar o vínculo NotaFlows deste venue?', false)) {
                $this->error('Operation aborted.');

                return self::FAILURE;
            }
        }

        try {
            $vinculo = $this->laravel->make(EncerrarVinculoNotaFlowsAction::class)->execute($venue);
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
