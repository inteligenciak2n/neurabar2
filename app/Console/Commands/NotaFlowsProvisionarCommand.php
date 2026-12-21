<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Tenant\Venue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Provisiona o vínculo NotaFlows de um venue (T2.9). Nunca imprime segredo.
 */
class NotaFlowsProvisionarCommand extends Command
{
    protected $signature = 'notaflows:provisionar
                            {venue : UUID do venue}
                            {--usuario-nome= : Nome do usuário inicial}
                            {--usuario-email= : E-mail do usuário inicial}';

    protected $description = 'Provisiona organização e credencial delegada NotaFlows para um venue.';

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

        $nome = is_string($this->option('usuario-nome')) ? trim($this->option('usuario-nome')) : '';
        $email = is_string($this->option('usuario-email')) ? trim($this->option('usuario-email')) : '';

        if (($nome === '') !== ($email === '')) {
            $this->line('Initial user is missing.');
            $this->line('codigo: usuario_inicial_ausente');

            return self::FAILURE;
        }

        $usuarioInicial = $nome !== '' ? ['nome' => $nome, 'email' => $email] : null;

        try {
            $vinculo = $this->laravel->make(ProvisionarOrganizacaoNotaFlowsAction::class)
                ->execute($venue, $usuarioInicial);
        } catch (NotaFlowsProvisionamentoException $e) {
            return $this->falharDominio($e->getMessage(), $e->codigo());
        } catch (NotaFlowsException $e) {
            return $this->falharNotaFlows($e);
        }

        $this->line('estado: '.$vinculo->estado->value);
        $this->line('organizacao_uuid: '.($vinculo->organizacao_uuid ?? '-'));
        $this->line('credencial_client_id: '.($vinculo->credencial_client_id ?? '-'));

        return self::SUCCESS;
    }

    private function falharDominio(string $mensagem, string $codigo): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }

    private function falharNotaFlows(NotaFlowsException $e): int
    {
        $this->line($e->getMessage());
        $this->line('status: '.($e->status() ?? '-'));
        $this->line('codigo: '.($e->codigo() ?? '-'));

        return self::FAILURE;
    }
}
