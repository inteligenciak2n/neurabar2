<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsTransferenciasApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use ValueError;

/**
 * Polling do pedido de transferência com backoff por estado (T9.5/D7/D8/D9).
 */
final class AcompanharTransferenciaNotaFlowsAction
{
    public const MOTIVOS_RECUSA = [
        'pendencias_contratuais',
        'contrato_em_vigor',
        'solicitacao_indevida',
        'outro',
    ];

    public function __construct(
        private readonly NotaFlowsTransferenciasApi $api,
        private readonly IniciarTransferenciaNotaFlowsAction $iniciar,
        private readonly RetomarProvisionamentoPosTransferenciaNotaFlowsAction $retomar,
    ) {}

    public function execute(NotaFlowsTransferencia $transferencia, int $esperaSegundos = 0): NotaFlowsTransferencia
    {
        $lock = Cache::lock('notaflows:transferencia:'.$transferencia->venue_id, 60);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block($esperaSegundos);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                return $transferencia;
            }

            $atual = NotaFlowsTransferencia::query()->find($transferencia->id);

            if ($atual === null) {
                return $transferencia;
            }

            $transferencia = $atual;
            $precisaRetomar = false;

            if (in_array($transferencia->estado, [
                NotaFlowsTransferenciaEstado::Pendente,
                NotaFlowsTransferenciaEstado::AguardandoCota,
                NotaFlowsTransferenciaEstado::AguardandoConversaoManual,
            ], true)) {
                $venue = Venue::query()->find($transferencia->venue_id);

                if ($venue === null) {
                    throw new NotaFlowsProvisionamentoException(
                        'NotaFlows transfer is unavailable.',
                        'transferencia_indisponivel',
                    );
                }

                // Iniciar adquire o mesmo lock; solta o atual antes de delegar.
                $lock->release();
                $adquiriu = false;

                $transferencia = $this->iniciar->execute($venue, $transferencia->documento)->refresh();

                if ($transferencia->estado === NotaFlowsTransferenciaEstado::Concluida
                    && $transferencia->retomada_em === null) {
                    $precisaRetomar = true;
                }
            } elseif ($transferencia->estado->aguardaTitularOuOrigem()) {
                $precisaRetomar = $this->consultar($transferencia);
            } elseif ($transferencia->estado === NotaFlowsTransferenciaEstado::Concluida
                && $transferencia->retomada_em === null) {
                $precisaRetomar = true;
            }
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }

        if ($precisaRetomar) {
            $transferencia = $this->retomarForaDoLock($transferencia);
        }

        return $transferencia;
    }

    /**
     * Consulta o provedor e persiste a transição; retorna true quando a
     * conclusão exige retomada fora do lock de transferência.
     */
    private function consultar(NotaFlowsTransferencia $transferencia): bool
    {
        $uuid = $transferencia->transferencia_uuid;

        if (! is_string($uuid) || ! Str::isUuid($uuid)) {
            $this->falharComBackoff(
                $transferencia,
                new NotaFlowsProtocoloException(
                    'NotaFlows resposta_invalida: pedido sem transferencia_uuid válido.',
                    null,
                    'resposta_invalida',
                    'resposta_invalida',
                ),
                'resposta_invalida',
            );
        }

        try {
            $resultado = $this->api->consultar($uuid);
        } catch (NotaFlowsNaoEncontradoException $e) {
            if ($e->codigo() === 'transferencia_nao_encontrada') {
                $this->falharComBackoff(
                    $transferencia,
                    new NotaFlowsProtocoloException(
                        'NotaFlows resposta_invalida: transferência não encontrada.',
                        404,
                        'resposta_invalida',
                        'resposta_invalida',
                    ),
                    'resposta_invalida',
                );
            }

            $this->falharComBackoff($transferencia, $e, $e->codigo() ?? 'erro_desconhecido');
        } catch (NotaFlowsLimiteException $e) {
            $segundos = max($e->retryAfter() ?? 60, 60);
            $falhas = (int) $transferencia->falhas_consecutivas;

            $transferencia->forceFill([
                'falhas_consecutivas' => $falhas + 1,
                'ultimo_erro_codigo' => $this->limitar($e->codigo() ?? 'limite_requisicoes', 64),
                'proxima_consulta_em' => now()->addSeconds($segundos),
            ])->save();
            $transferencia->refresh();

            Log::warning('notaflows.transferencia.erro', [
                'venue_id' => $transferencia->venue_id,
                'etapa' => 'acompanhar',
                'codigo' => $e->codigo() ?? 'limite_requisicoes',
                'principal' => 'revendedor',
            ]);

            throw $e;
        } catch (NotaFlowsException $e) {
            $this->falharComBackoff($transferencia, $e, $e->codigo() ?? 'erro_desconhecido');
        } catch (Throwable $e) {
            $this->falharComBackoff($transferencia, $e, 'erro_desconhecido');
        }

        try {
            $novoEstado = NotaFlowsTransferenciaEstado::deProvedor($resultado['estado']);
        } catch (ValueError) {
            $this->falharComBackoff(
                $transferencia,
                new NotaFlowsProtocoloException(
                    'NotaFlows resposta_invalida: estado de transferência desconhecido.',
                    200,
                    'resposta_invalida',
                    'resposta_invalida',
                ),
                'resposta_invalida',
            );
        }

        $anterior = $transferencia->estado;
        $final = in_array($novoEstado, [
            NotaFlowsTransferenciaEstado::Recusada,
            NotaFlowsTransferenciaEstado::Expirada,
            NotaFlowsTransferenciaEstado::Cancelada,
        ], true);

        $transferencia->forceFill([
            'estado' => $novoEstado,
            'motivo_recusa' => $this->sanitizarMotivo($resultado['motivo_recusa']),
            'expira_em' => $resultado['expira_em'] ?? $transferencia->expira_em,
            'solicitada_em' => $resultado['criada_em'] ?? $transferencia->solicitada_em,
            'encerrada_em' => $resultado['encerrada_em'] ?? $transferencia->encerrada_em,
            'ultima_consulta_em' => now(),
            'proxima_consulta_em' => $final
                ? null
                : now()->addSeconds($this->intervaloDoEstado($novoEstado)),
            'falhas_consecutivas' => 0,
            'ultimo_erro_codigo' => null,
            'venue_aberta_id' => $final ? null : $transferencia->venue_aberta_id,
            'webhook_segredo' => $final ? null : $transferencia->webhook_segredo,
        ])->save();
        $transferencia->refresh();

        if ($novoEstado !== $anterior) {
            AuditLogger::record('notaflows.transferencia.'.$novoEstado->value, $transferencia, null, [
                'estado' => $novoEstado->value,
                'tentativa' => $transferencia->tentativa,
            ]);
        }

        return $novoEstado === NotaFlowsTransferenciaEstado::Concluida
            && $transferencia->retomada_em === null;
    }

    private function retomarForaDoLock(NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia
    {
        try {
            $this->retomar->execute($transferencia);

            if ($transferencia->fresh()->webhook_segredo !== null) {
                $transferencia->forceFill(['webhook_segredo' => null])->save();
            }
        } catch (NotaFlowsProvisionamentoException|NotaFlowsException $e) {
            $codigo = $e->codigo() ?? 'erro_desconhecido';

            $transferencia->forceFill([
                'ultimo_erro_codigo' => $this->limitar($codigo, 64),
                'proxima_consulta_em' => now()->addSeconds($this->intervalo('intervalo_retomada', 600)),
            ])->save();
            $transferencia->refresh();

            Log::warning('notaflows.transferencia.erro', [
                'venue_id' => $transferencia->venue_id,
                'etapa' => 'retomar',
                'codigo' => $codigo,
                'principal' => 'revendedor',
            ]);
        }

        return $transferencia->refresh();
    }

    private function falharComBackoff(
        NotaFlowsTransferencia $transferencia,
        Throwable $e,
        string $codigo,
    ): never {
        $falhas = (int) $transferencia->falhas_consecutivas;
        $maximo = $this->intervalo('backoff_max', 3600);
        $segundos = (int) min(60 * (2 ** $falhas), $maximo);

        $transferencia->forceFill([
            'falhas_consecutivas' => $falhas + 1,
            'ultimo_erro_codigo' => $this->limitar($codigo, 64),
            'proxima_consulta_em' => now()->addSeconds($segundos),
        ])->save();
        $transferencia->refresh();

        Log::warning('notaflows.transferencia.erro', [
            'venue_id' => $transferencia->venue_id,
            'etapa' => 'acompanhar',
            'codigo' => $codigo,
            'principal' => 'revendedor',
        ]);

        throw $e;
    }

    private function sanitizarMotivo(?string $motivo): ?string
    {
        return is_string($motivo) && in_array($motivo, self::MOTIVOS_RECUSA, true) ? $motivo : null;
    }

    private function intervaloDoEstado(NotaFlowsTransferenciaEstado $estado): int
    {
        return match ($estado) {
            NotaFlowsTransferenciaEstado::Solicitada => $this->intervalo('intervalo_solicitada', 300),
            NotaFlowsTransferenciaEstado::Consentida,
            NotaFlowsTransferenciaEstado::Aprovada => $this->intervalo('intervalo_consentida', 1800),
            NotaFlowsTransferenciaEstado::EmArbitragem => $this->intervalo('intervalo_arbitragem', 21600),
            NotaFlowsTransferenciaEstado::Concluida => $this->intervalo('intervalo_retomada', 600),
            default => $this->intervalo('intervalo_solicitada', 300),
        };
    }

    private function intervalo(string $chave, int $padrao): int
    {
        $valor = config('notaflows.transferencia.'.$chave, $padrao);

        return is_numeric($valor) ? (int) $valor : $padrao;
    }

    private function limitar(string $valor, int $limite): string
    {
        return mb_substr($valor, 0, $limite);
    }
}
