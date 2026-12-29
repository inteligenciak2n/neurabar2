<?php

namespace App\Console\Commands;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Actions\NotaFlows\SolicitarCancelamentoNfceAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteCancelamentoEstado;
use App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Smoke manual do cancelamento de NFC-e em homologação (T7.7, D-6, D-7).
 *
 * Só console; exige --confirmar; só cancela nota em homologação; imprime
 * apenas estados, status HTTP, código de erro e as chaves de `dados` — nunca
 * justificativa, chave de idempotência, segredo ou valores do corpo.
 */
class NotaFlowsSmokeCancelamentoCommand extends Command
{
    private const USUARIO_SMOKE = '00000000-0000-0000-0000-000000000000';

    private const JUSTIFICATIVA_PADRAO = 'Cancelamento solicitado via smoke de homologacao';

    protected $signature = 'notaflows:smoke-cancelamento
                            {venue : UUID do venue}
                            {referencia : UUID da referência da NFC-e no provedor}
                            {--justificativa= : Justificativa (15–255 caracteres, sem quebra de linha)}
                            {--confirmar : Confirma o cancelamento em homologação}';

    protected $description = 'Smoke manual do cancelamento de NFC-e em homologação.';

    public function handle(): int
    {
        $venueId = (string) $this->argument('venue');
        $venue = Str::isUuid($venueId) ? Venue::query()->find($venueId) : null;

        if ($venue === null) {
            return $this->falharLocal('nota_inexistente', 'Venue or fiscal note not found.');
        }

        return (int) app(ExecutarNoContextoDoVenue::class)->executar(
            $venue,
            fn (): int => $this->executarNoVenue($venue),
        );
    }

    private function executarNoVenue(Venue $venue): int
    {
        $referencia = (string) $this->argument('referencia');
        $nota = Str::isUuid($referencia)
            ? FiscalNote::query()->where('referencia', $referencia)->first()
            : null;

        if ($nota === null) {
            return $this->falharLocal('nota_inexistente', 'Fiscal note not found for this venue.');
        }

        if ($nota->ambiente !== 'homologacao') {
            return $this->falharLocal(
                'ambiente_nao_homologacao',
                'The fiscal note is not in homologation; refusing to cancel.',
            );
        }

        $justificativa = $this->justificativaValida();

        if ($justificativa === null) {
            return $this->falharLocal(
                'justificativa_invalida',
                'Invalid justification: use 15 to 255 characters without line breaks.',
            );
        }

        if (! $this->option('confirmar')) {
            $this->line('plano: cancelar NFC-e em homologacao');
            $this->line('estado: '.($nota->estado?->value ?? '-'));
            $this->line('cancelamento_estado: '.($nota->cancelamento_estado?->value ?? '-'));
            $this->line('justificativa_tamanho: '.mb_strlen($justificativa));
            $this->line('reenvie com --confirmar para executar');

            return 2;
        }

        $contratoReal = app(NotaFlowsContract::class);
        $gravador = new class($contratoReal) implements NotaFlowsContract
        {
            public ?NotaFlowsResposta $ultimaResposta = null;

            public ?NotaFlowsResposta $ultimaGet = null;

            public ?NotaFlowsException $ultimoErro = null;

            public function __construct(private readonly NotaFlowsContract $real) {}

            public function status(): array
            {
                return $this->real->status();
            }

            public function listarOrganizacoesDoRevendedor(): array
            {
                return $this->real->listarOrganizacoesDoRevendedor();
            }

            public function baixar(NotaFlowsPrincipal $principal, string $caminho, array $tiposAceitos, int $maxBytes): NotaFlowsArquivo
            {
                return $this->real->baixar($principal, $caminho, $tiposAceitos, $maxBytes);
            }

            public function enviar(
                NotaFlowsPrincipal $principal,
                string $metodo,
                string $caminho,
                array $corpo = [],
                ?string $chaveIdempotencia = null,
                array $consulta = [],
                array $multipart = [],
            ): NotaFlowsResposta {
                try {
                    $resposta = $this->real->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
                } catch (NotaFlowsException $e) {
                    $this->ultimoErro = $e;

                    throw $e;
                }

                $this->ultimaResposta = $resposta;

                if (strtoupper($metodo) === 'GET' && preg_match('#^/v1/nfce/[0-9a-fA-F-]+$#', $caminho) === 1) {
                    $this->ultimaGet = $resposta;
                }

                return $resposta;
            }
        };

        $this->laravel->instance(NotaFlowsContract::class, $gravador);
        $codigoErro = null;

        try {
            try {
                $nota = app(SolicitarCancelamentoNfceAction::class)->execute(
                    $nota,
                    $justificativa,
                    self::USUARIO_SMOKE,
                );
            } catch (CancelamentoNfceNaoPermitidaException $e) {
                $codigoErro = $e->codigo();
            }

            if ($codigoErro === null) {
                $nota = $nota->fresh() ?? $nota;
                $consultas = 0;

                while ($consultas < 3
                    && $nota->cancelamento_estado !== FiscalNoteCancelamentoEstado::Confirmado
                    && $nota->cancelamento_estado !== FiscalNoteCancelamentoEstado::Recusado) {
                    $consultas++;

                    try {
                        $sincronizada = app(SincronizarFiscalNoteAction::class)->execute($referencia, 'smoke');

                        if ($sincronizada !== null) {
                            $nota = $sincronizada;
                        }
                    } catch (NotaFlowsException|NotaFlowsProvisionamentoException $e) {
                        $codigoErro = $e->codigo();
                        break;
                    }
                }
            }
        } finally {
            $this->laravel->instance(NotaFlowsContract::class, $contratoReal);
        }

        $resposta = $gravador->ultimaGet ?? $gravador->ultimaResposta;
        $status = $resposta?->status() ?? $gravador->ultimoErro?->status();
        $chaves = $this->chavesDoDados($resposta?->json() ?? []);
        $codigo = $codigoErro ?? $gravador->ultimoErro?->codigo();

        $this->line('estado: '.($nota->estado?->value ?? '-'));
        $this->line('cancelamento_estado: '.($nota->cancelamento_estado?->value ?? '-'));
        $this->line('status_http: '.($status ?? '-'));
        $this->line('chaves_dados: '.($chaves !== [] ? implode(',', $chaves) : '-'));

        if ($codigo !== null) {
            $this->line('codigo: '.$codigo);
        }

        $confirmado = $codigoErro === null
            && $nota->cancelamento_estado === FiscalNoteCancelamentoEstado::Confirmado;

        return $confirmado ? self::SUCCESS : self::FAILURE;
    }

    private function justificativaValida(): ?string
    {
        $opcao = $this->option('justificativa');
        $justificativa = is_string($opcao) && trim($opcao) !== '' ? trim($opcao) : self::JUSTIFICATIVA_PADRAO;
        $tamanho = mb_strlen($justificativa);

        if ($tamanho < 15 || $tamanho > 255 || preg_match('/[\r\n]/', $justificativa) === 1) {
            return null;
        }

        return $justificativa;
    }

    /**
     * @param  array<string, mixed>  $json
     * @return list<string>
     */
    private function chavesDoDados(array $json): array
    {
        $dados = $json['dados'] ?? null;

        if (is_array($dados)) {
            return array_values(array_map('strval', array_keys($dados)));
        }

        return array_values(array_map('strval', array_keys($json)));
    }

    private function falharLocal(string $codigo, string $mensagem): int
    {
        $this->line($mensagem);
        $this->line('codigo: '.$codigo);

        return self::FAILURE;
    }
}
