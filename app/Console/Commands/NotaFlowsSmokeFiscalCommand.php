<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\CadastrarEmitenteNotaFlowsAction;
use App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction;
use App\Actions\NotaFlows\DefinirCscNotaFlowsAction;
use App\Actions\NotaFlows\EnviarCertificadoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\TenantConnectionResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Smoke manual da configuração fiscal em homologação (T3.9, D14).
 *
 * Usa sempre o driver real e as mesmas Actions; senha e CSC vêm apenas de
 * variáveis de ambiente; nunca imprime segredo nem corpo de resposta.
 */
class NotaFlowsSmokeFiscalCommand extends Command
{
    protected $signature = 'notaflows:smoke-fiscal
                            {venue : UUID do venue}
                            {--pfx= : Caminho do PFX de homologação}
                            {--senha-env=NOTA_FLOWS_SMOKE_PFX_SENHA : Nome da variável de ambiente com a senha do PFX}
                            {--csc-id= : ID do CSC}
                            {--csc-env=NOTA_FLOWS_SMOKE_CSC : Nome da variável de ambiente com o código do CSC}';

    protected $description = 'Smoke manual das premissas fiscais (emitente, certificado, CSC) em homologação.';

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            return $this->falharLocal('ambiente_proibido', 'Fiscal smoke cannot run in production.');
        }

        $venueId = (string) $this->argument('venue');

        if (! Str::isUuid($venueId)) {
            return $this->falharLocal('venue_invalido', 'Invalid venue UUID.');
        }

        $venue = Venue::query()->find($venueId);

        if ($venue === null) {
            return $this->falharLocal('venue_invalido', 'Venue not found.');
        }

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();

        if ($vinculo === null) {
            return $this->falharLocal('vinculo_inexistente', 'NotaFlows link not found for this venue.');
        }

        if (! $vinculo->estado->operavel()) {
            return $this->falharLocal('vinculo_em_estado_invalido', 'NotaFlows link is not active for this venue.');
        }

        $pfxConteudo = null;
        $senha = null;
        $cscCodigo = null;

        $pfxOpcao = $this->option('pfx');

        if (is_string($pfxOpcao) && trim($pfxOpcao) !== '') {
            if (! is_file($pfxOpcao) || ! is_readable($pfxOpcao)) {
                return $this->falharLocal('certificado_entrada_invalida', 'PFX file is not readable.');
            }

            $senhaNome = trim((string) $this->option('senha-env'));
            $senhaValor = $this->lerEnv($senhaNome);

            if ($senhaValor === null || $senhaValor === '') {
                return $this->falharLocal('certificado_entrada_invalida', 'PFX password environment variable is empty.');
            }

            $conteudo = @file_get_contents($pfxOpcao);

            if ($conteudo === false) {
                return $this->falharLocal('certificado_entrada_invalida', 'PFX file is not readable.');
            }

            $pfxConteudo = $conteudo;
            $senha = $senhaValor;
            unset($conteudo);
        }

        $cscId = trim((string) $this->option('csc-id'));

        if ($cscId !== '') {
            $cscEnvNome = trim((string) $this->option('csc-env'));
            $cscValor = $this->lerEnv($cscEnvNome);

            if ($cscValor === null || $cscValor === '') {
                unset($pfxConteudo, $senha);

                return $this->falharLocal('csc_entrada_invalida', 'CSC code environment variable is empty.');
            }

            $cscCodigo = $cscValor;
        }

        $tinhaConexao = app()->bound('operational_connection');
        $conexaoAnterior = $tinhaConexao ? app('operational_connection') : null;

        try {
            app()->instance(
                'operational_connection',
                $this->laravel->make(TenantConnectionResolver::class)->resolve($venue),
            );

            // Sempre driver real, ignorando notaflows.driver (fake nunca valida premissas D14).
            $this->laravel->instance(
                NotaFlowsContract::class,
                $this->laravel->make(NotaFlowsClient::class),
            );

            $situacaoAction = $this->laravel->make(ConsultarSituacaoFiscalNotaFlowsAction::class);
            $emitenteAction = $this->laravel->make(CadastrarEmitenteNotaFlowsAction::class);
            $certificadoAction = $this->laravel->make(EnviarCertificadoNotaFlowsAction::class);
            $cscAction = $this->laravel->make(DefinirCscNotaFlowsAction::class);

            try {
                $situacaoAction->execute($venue);
                $this->line('situacao_inicial: ok ja_configurado: nao replay: nao');
            } catch (Throwable $e) {
                return $this->falharEtapa('situacao_inicial', $e);
            }

            $repeticaoConfirmada = false;

            try {
                $primeiro = $emitenteAction->execute($venue);
                $this->line(sprintf(
                    'emitente: ok ja_configurado: %s replay: nao referencia: %s',
                    $primeiro['ja_configurado'] ? 'sim' : 'nao',
                    substr($primeiro['referencia'], 0, 8),
                ));

                $segundo = $emitenteAction->execute($venue);
                $repeticaoConfirmada = $segundo['ja_configurado'] === true;
                $this->line(sprintf(
                    'emitente_repeticao: %s ja_configurado: %s replay: %s',
                    $repeticaoConfirmada ? 'ok' : 'falhou(confirmacao_ausente)',
                    $segundo['ja_configurado'] ? 'sim' : 'nao',
                    $repeticaoConfirmada ? 'sim' : 'nao',
                ));
            } catch (Throwable $e) {
                return $this->falharEtapa('emitente', $e);
            }

            if ($pfxConteudo !== null && $senha !== null) {
                try {
                    $resultadoCertificado = $certificadoAction->execute($venue, $pfxConteudo, $senha);
                    $this->line(sprintf(
                        'certificado: ok ja_configurado: %s replay: nao',
                        $resultadoCertificado['ja_configurado'] ? 'sim' : 'nao',
                    ));
                } catch (Throwable $e) {
                    return $this->falharEtapa('certificado', $e);
                }
            }

            if ($cscId !== '' && $cscCodigo !== null) {
                try {
                    $cscAction->execute($venue, $cscId, $cscCodigo);
                    $this->line('csc: ok ja_configurado: nao replay: nao');
                } catch (Throwable $e) {
                    return $this->falharEtapa('csc', $e);
                }
            }

            try {
                $situacaoFinal = $situacaoAction->execute($venue);
                $this->line('situacao_final: ok ja_configurado: nao replay: nao');
            } catch (Throwable $e) {
                return $this->falharEtapa('situacao_final', $e);
            }

            $pronto = $situacaoFinal['pronto'] === true && $repeticaoConfirmada;
            $this->line('pronto: '.($pronto ? 'sim' : 'nao'));

            return $pronto ? self::SUCCESS : self::FAILURE;
        } finally {
            unset($pfxConteudo, $senha, $cscCodigo);

            if ($tinhaConexao) {
                app()->instance('operational_connection', $conexaoAnterior);
            } else {
                app()->forgetInstance('operational_connection');
            }
        }
    }

    private function lerEnv(string $nome): ?string
    {
        if ($nome === '') {
            return null;
        }

        $valor = getenv($nome);

        if (is_string($valor) && $valor !== '') {
            return $valor;
        }

        if (isset($_ENV[$nome]) && is_string($_ENV[$nome]) && $_ENV[$nome] !== '') {
            return $_ENV[$nome];
        }

        if (isset($_SERVER[$nome]) && is_string($_SERVER[$nome]) && $_SERVER[$nome] !== '') {
            return $_SERVER[$nome];
        }

        return null;
    }

    private function falharLocal(string $codigo, string $mensagem): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }

    private function falharEtapa(string $etapa, Throwable $e): int
    {
        $codigo = match (true) {
            $e instanceof NotaFlowsProvisionamentoException => $e->codigo(),
            $e instanceof NotaFlowsException => $e->codigo() ?? 'erro_desconhecido',
            default => 'erro_desconhecido',
        };

        $this->line(sprintf('%s: falhou(%s)', $etapa, $codigo));

        return self::FAILURE;
    }
}
