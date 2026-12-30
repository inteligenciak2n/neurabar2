<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\AlternarAmbienteEmitenteNotaFlowsAction;
use App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction;
use App\Actions\NotaFlows\TestarCertificadoNotaFlowsAction;
use App\Enums\AmbienteFiscal;
use App\Enums\FiscalNoteEstado;
use App\Enums\GatilhoEmissao;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Smoke manual da ativação de produção em homologação (T10.9, D11).
 *
 * Usa as mesmas Actions por HTTP/CLI; `--ida-volta` só roda com confirmação
 * escrita de que a chave global está desligada, gatilhos manuais e nenhuma
 * nota pendente de envio; sempre restaura homologação no `finally`.
 */
class NotaFlowsSmokeAtivacaoCommand extends Command
{
    protected $signature = 'notaflows:smoke-ativacao
                            {venue : UUID do venue}
                            {--testar : Executa o teste do certificado}
                            {--ida-volta : Alterna para produção e volta para homologação}
                            {--confirmo-chave-global-desligada : Confirma que FISCAL_PRODUCAO_HABILITADA está desligada na NotaFlows}';

    protected $description = 'Smoke manual da ativação de produção em homologação (testar certificado + PATCH ida/volta).';

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            return $this->falharLocal('ambiente_proibido', 'Activation smoke cannot run in production.');
        }

        $venueId = (string) $this->argument('venue');

        if (! Str::isUuid($venueId)) {
            return $this->falharLocal('venue_invalido', 'Invalid venue UUID.');
        }

        $venue = Venue::query()->find($venueId);

        if ($venue === null) {
            return $this->falharLocal('venue_invalido', 'Venue not found.');
        }

        if (! $this->option('testar') && ! $this->option('ida-volta')) {
            return $this->falharLocal('opcao_ausente', 'Pass --testar and/or --ida-volta.');
        }

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();

        if ($vinculo === null) {
            return $this->falharLocal('vinculo_inexistente', 'NotaFlows link not found for this venue.');
        }

        if (! $vinculo->estado->operavel()) {
            return $this->falharLocal('vinculo_em_estado_invalido', 'NotaFlows link is not active for this venue.');
        }

        return (int) app(ExecutarNoContextoDoVenue::class)->executar(
            $venue,
            fn (): int => $this->executarNoVenue($venue),
        );
    }

    private function executarNoVenue(Venue $venue): int
    {
        if ($this->option('ida-volta')) {
            if (! $this->option('confirmo-chave-global-desligada')) {
                return $this->falharLocal(
                    'confirmacao_ausente',
                    'Pass --confirmo-chave-global-desligada only after NotaFlows confirms FISCAL_PRODUCAO_HABILITADA is off.',
                );
            }

            $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

            if ($settings !== null
                && ($settings->nfce_gatilho_salao === GatilhoEmissao::Automatico
                    || $settings->nfce_gatilho_delivery === GatilhoEmissao::Automatico)) {
                return $this->falharLocal(
                    'gatilho_automatico_ativo',
                    'Automatic NFC-e triggers must be manual before the production round trip.',
                );
            }

            $pendentes = FiscalNote::query()
                ->where('venue_id', $venue->id)
                ->whereIn('estado', [
                    FiscalNoteEstado::Aguardando->value,
                    FiscalNoteEstado::Enviando->value,
                    FiscalNoteEstado::Falhou->value,
                ])
                ->count();

            if ($pendentes > 0) {
                return $this->falharLocal(
                    'notas_pendentes_de_envio',
                    'There are notes waiting to be sent; finish them before the production round trip.',
                );
            }
        }

        if ($this->option('testar')) {
            try {
                $resultado = app(TestarCertificadoNotaFlowsAction::class)->execute($venue);
            } catch (Throwable $e) {
                return $this->falharEtapa('testar', $e);
            }

            $this->line('testar: ok');
            $this->line('testado_em: '.($resultado['testado_em'] ?? '-'));
        }

        if (! $this->option('ida-volta')) {
            return self::SUCCESS;
        }

        $situacao = app(ConsultarSituacaoFiscalNotaFlowsAction::class);
        $alternar = app(AlternarAmbienteEmitenteNotaFlowsAction::class);

        $inicial = $situacao->execute($venue);
        $ambienteAnterior = $inicial['emitente']['ambiente'] ?? null;
        $this->line('ambiente_anterior: '.($ambienteAnterior ?? '-'));

        $exit = self::SUCCESS;

        try {
            try {
                $alternar->execute($venue, AmbienteFiscal::Producao, true);

                $confirmacao = $situacao->execute($venue);
                $ambienteConfirmado = $confirmacao['emitente']['ambiente'] ?? null;

                if ($ambienteConfirmado !== AmbienteFiscal::Producao->value) {
                    $this->line('ida: falhou(ambiente_nao_confirmado)');
                    $exit = self::FAILURE;
                } else {
                    $this->line('ambiente: producao');
                }
            } catch (Throwable $e) {
                $exit = $this->falharEtapa('ida', $e);
            }
        } finally {
            $restaurado = false;

            try {
                $alternar->execute($venue, AmbienteFiscal::Homologacao, false);

                $final = $situacao->execute($venue);
                $restaurado = ($final['emitente']['ambiente'] ?? null) === AmbienteFiscal::Homologacao->value;
            } catch (Throwable $e) {
                $this->line('restauracao: falhou('.$this->codigoDe($e).')');
            }

            if (! $restaurado) {
                $this->line('codigo: restauracao_falhou');
                $this->line('volte a homologacao manualmente em Settings > Fiscal.');
                $exit = 2;
            } else {
                $this->line('ambiente_final: homologacao');
            }
        }

        return $exit;
    }

    private function falharLocal(string $codigo, string $mensagem): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }

    private function falharEtapa(string $etapa, Throwable $e): int
    {
        $this->line(sprintf('%s: falhou(%s)', $etapa, $this->codigoDe($e)));

        return self::FAILURE;
    }

    private function codigoDe(Throwable $e): string
    {
        return match (true) {
            $e instanceof NotaFlowsProvisionamentoException => $e->codigo(),
            $e instanceof NotaFlowsException => $e->codigo() ?? 'erro_desconhecido',
            default => 'erro_desconhecido',
        };
    }
}
