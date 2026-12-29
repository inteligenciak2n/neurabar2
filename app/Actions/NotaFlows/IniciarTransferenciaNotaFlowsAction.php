<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use App\Services\NotaFlows\NotaFlowsTransferenciasApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use ValueError;

/**
 * Cria/retoma o pedido de transferência e traduz o POST /v1/transferencias (T9.4).
 *
 * Um pedido aberto por venue (venue_aberta_id); re-POST só com a mesma chave
 * persistida; novo pedido (nova tentativa/chave) apenas após estado final.
 */
final class IniciarTransferenciaNotaFlowsAction
{
    public const MOTIVOS_RECUSA = [
        'pendencias_contratuais',
        'contrato_em_vigor',
        'solicitacao_indevida',
        'outro',
    ];

    public function __construct(
        private readonly NotaFlowsTransferenciasApi $api,
        private readonly NotaFlowsOrganizacoesApi $organizacoes,
    ) {}

    public function execute(Venue $venue, string $documento): NotaFlowsTransferencia
    {
        $lock = Cache::lock('notaflows:transferencia:'.$venue->id, 60);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                throw new NotaFlowsProvisionamentoException(
                    'Transferência NotaFlows já está em andamento.',
                    'provisionamento_em_andamento',
                );
            }

            $transferencia = NotaFlowsTransferencia::query()
                ->where('venue_id', $venue->id)
                ->whereNotNull('venue_aberta_id')
                ->first();

            if ($transferencia !== null) {
                if (! $this->deveRepostar($transferencia)) {
                    return $transferencia;
                }
            } else {
                $transferencia = $this->criarPedido($venue, $documento);

                if ($transferencia === null) {
                    $transferencia = NotaFlowsTransferencia::query()
                        ->where('venue_id', $venue->id)
                        ->whereNotNull('venue_aberta_id')
                        ->first();

                    if ($transferencia === null) {
                        throw new NotaFlowsProvisionamentoException(
                            'Transferência NotaFlows indisponível.',
                            'transferencia_indisponivel',
                        );
                    }

                    if (! $this->deveRepostar($transferencia)) {
                        return $transferencia;
                    }
                }
            }

            return $this->enviarPedido($venue, $transferencia);
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }
    }

    private function deveRepostar(NotaFlowsTransferencia $transferencia): bool
    {
        $repostaveis = [
            NotaFlowsTransferenciaEstado::Pendente,
            NotaFlowsTransferenciaEstado::AguardandoCota,
            NotaFlowsTransferenciaEstado::AguardandoConversaoManual,
        ];

        if (! in_array($transferencia->estado, $repostaveis, true)) {
            return false;
        }

        return $transferencia->proxima_consulta_em === null
            || $transferencia->proxima_consulta_em->lessThanOrEqualTo(now());
    }

    private function criarPedido(Venue $venue, string $documento): ?NotaFlowsTransferencia
    {
        $tentativa = NotaFlowsTransferencia::query()
            ->where('venue_id', $venue->id)
            ->where('documento', $documento)
            ->count() + 1;

        $chave = $this->montarChave($venue, $documento, $tentativa);

        $escopos = $this->escoposDoVinculo();

        try {
            $webhookHabilitado = trim((string) config('notaflows.webhook.base_url')) !== '';

            return DB::connection('saas')->transaction(static fn (): NotaFlowsTransferencia => NotaFlowsTransferencia::query()->create([
                'venue_id' => $venue->id,
                'venue_aberta_id' => $venue->id,
                'documento' => $documento,
                'tentativa' => $tentativa,
                'chave_idempotencia' => $chave,
                'estado' => NotaFlowsTransferenciaEstado::Pendente,
                'escopos' => $escopos,
                'falhas_consecutivas' => 0,
                'webhook_habilitado' => $webhookHabilitado,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function montarChave(Venue $venue, string $documento, int $tentativa): string
    {
        return sprintf('neurabar:transf:%s:%s:%d', $venue->id, $documento, $tentativa);
    }

    private function enviarPedido(Venue $venue, NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia
    {
        $chaveTrocada = false;

        while (true) {
            $webhookUrl = $this->webhookUrlDa($transferencia);

            try {
                $resultado = $this->api->solicitar(
                    $transferencia->chave_idempotencia,
                    $transferencia->documento,
                    $this->escoposDa($transferencia),
                    $webhookUrl,
                );

                return $this->persistirAceite($venue, $transferencia, $resultado);
            } catch (NotaFlowsConflitoException $e) {
                $codigo = $e->codigo();

                if ($codigo === 'chave_idempotencia_reutilizada' && ! $chaveTrocada) {
                    $chaveTrocada = true;
                    $transferencia = $this->trocarChave($venue, $transferencia);

                    continue;
                }

                if ($codigo === 'organizacao_em_varejo') {
                    return $this->aguardar(
                        $venue,
                        $transferencia,
                        NotaFlowsTransferenciaEstado::AguardandoConversaoManual,
                        'organizacao_em_varejo',
                        $this->intervalo('intervalo_conversao_manual', 21600),
                    );
                }

                if ($codigo === 'transferencia_ja_solicitada') {
                    return $this->adotarJaSolicitada($venue, $transferencia);
                }

                if ($codigo === 'organizacao_ja_vinculada') {
                    return $this->adotarJaVinculada($venue, $transferencia);
                }

                if ($codigo === 'organizacao_inativa') {
                    return $this->bloquear($transferencia, 'organizacao_inativa');
                }

                return $this->falharComBackoff($transferencia, $e);
            } catch (NotaFlowsLimiteException $e) {
                $minimo = $this->intervalo('intervalo_cota_minimo', 3600);
                $segundos = max($e->retryAfter() ?? $minimo, $minimo);
                $segundos = min($segundos, 32 * 86400);
                $codigo = $e->codigo() ?? 'limite_requisicoes';

                $transferencia->forceFill([
                    'estado' => NotaFlowsTransferenciaEstado::AguardandoCota,
                    'ultimo_erro_codigo' => $this->limitar($codigo, 64),
                    'falhas_consecutivas' => 0,
                    'proxima_consulta_em' => now()->addSeconds($segundos),
                ])->save();
                $transferencia->refresh();

                Log::warning('notaflows.transferencia.erro', [
                    'venue_id' => $venue->id,
                    'etapa' => 'iniciar',
                    'codigo' => $codigo,
                    'principal' => 'revendedor',
                ]);

                return $transferencia;
            } catch (NotaFlowsNaoEncontradoException $e) {
                if ($e->codigo() === 'organizacao_nao_encontrada') {
                    return $this->bloquear($transferencia, 'organizacao_nao_encontrada');
                }

                return $this->falharComBackoff($transferencia, $e);
            } catch (NotaFlowsValidacaoException $e) {
                if ($e->codigo() === 'escopo_nao_permitido') {
                    return $this->bloquear($transferencia, 'escopo_nao_permitido');
                }

                return $this->falharComBackoff($transferencia, $e);
            } catch (NotaFlowsProtocoloException $e) {
                return $this->falharComBackoff($transferencia, $e);
            } catch (ValueError) {
                return $this->falharComBackoff($transferencia, new NotaFlowsProtocoloException(
                    'NotaFlows resposta_invalida: estado de transferência desconhecido.',
                    202,
                    'resposta_invalida',
                    'resposta_invalida',
                ));
            } catch (Throwable $e) {
                return $this->falharComBackoff($transferencia, $e);
            }
        }
    }

    /**
     * @param  array{uuid: string, estado: string, motivo_recusa: ?string, expira_em: ?string, criada_em: ?string, encerrada_em: ?string, segredo_assinatura?: ?string}  $resultado
     */
    private function persistirAceite(Venue $venue, NotaFlowsTransferencia $transferencia, array $resultado): NotaFlowsTransferencia
    {
        $estado = NotaFlowsTransferenciaEstado::deProvedor($resultado['estado']);
        $final = in_array($estado, [
            NotaFlowsTransferenciaEstado::Recusada,
            NotaFlowsTransferenciaEstado::Expirada,
            NotaFlowsTransferenciaEstado::Cancelada,
        ], true);

        $dados = [
            'transferencia_uuid' => $resultado['uuid'],
            'estado' => $estado,
            'motivo_recusa' => $this->sanitizarMotivo($resultado['motivo_recusa']),
            'expira_em' => $resultado['expira_em'],
            'solicitada_em' => $resultado['criada_em'],
            'encerrada_em' => $resultado['encerrada_em'],
            'ultimo_erro_codigo' => null,
            'falhas_consecutivas' => 0,
            'proxima_consulta_em' => now()->addSeconds($this->intervaloDoEstado($estado)),
            'venue_aberta_id' => $final ? null : $transferencia->venue_aberta_id,
        ];

        $segredo = $resultado['segredo_assinatura'] ?? null;

        if (is_string($segredo) && $segredo !== ''
            && (! is_string($transferencia->webhook_segredo) || $transferencia->webhook_segredo === '')) {
            $dados['webhook_segredo'] = $segredo;
        }

        $transferencia->forceFill($dados)->save();
        $transferencia->refresh();

        AuditLogger::record('notaflows.transferencia.solicitada', $transferencia, null, [
            'estado' => $transferencia->estado->value,
            'tentativa' => $transferencia->tentativa,
        ]);

        if ($estado === NotaFlowsTransferenciaEstado::Concluida) {
            app(RetomarProvisionamentoPosTransferenciaNotaFlowsAction::class)->execute($transferencia);
            $transferencia->refresh();
        }

        return $transferencia;
    }

    private function aguardar(
        Venue $venue,
        NotaFlowsTransferencia $transferencia,
        NotaFlowsTransferenciaEstado $estado,
        string $codigo,
        int $segundos,
    ): NotaFlowsTransferencia {
        $transferencia->forceFill([
            'estado' => $estado,
            'ultimo_erro_codigo' => $this->limitar($codigo, 64),
            'falhas_consecutivas' => 0,
            'proxima_consulta_em' => now()->addSeconds($segundos),
        ])->save();
        $transferencia->refresh();

        Log::warning('notaflows.transferencia.erro', [
            'venue_id' => $venue->id,
            'etapa' => 'iniciar',
            'codigo' => $codigo,
            'principal' => 'revendedor',
        ]);

        return $transferencia;
    }

    private function bloquear(NotaFlowsTransferencia $transferencia, string $codigo): NotaFlowsTransferencia
    {
        $transferencia->forceFill([
            'estado' => NotaFlowsTransferenciaEstado::Bloqueada,
            'venue_aberta_id' => null,
            'ultimo_erro_codigo' => $this->limitar($codigo, 64),
            'proxima_consulta_em' => null,
        ])->save();
        $transferencia->refresh();

        Log::warning('notaflows.transferencia.erro', [
            'venue_id' => $transferencia->venue_id,
            'etapa' => 'iniciar',
            'codigo' => $codigo,
            'principal' => 'revendedor',
        ]);

        return $transferencia;
    }

    private function adotarJaSolicitada(Venue $venue, NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia
    {
        foreach (['solicitada', 'consentida', 'em_arbitragem'] as $estadoRemoto) {
            foreach ($this->api->listar($estadoRemoto) as $item) {
                $documentoItem = preg_replace('/\D+/', '', (string) ($item['documento'] ?? '')) ?? '';

                if ($documentoItem !== $transferencia->documento) {
                    continue;
                }

                return $this->persistirAceite($venue, $transferencia, [
                    'uuid' => $item['uuid'],
                    'estado' => $item['estado'],
                    'motivo_recusa' => $item['motivo_recusa'] ?? null,
                    'expira_em' => $item['expira_em'] ?? null,
                    'criada_em' => $item['criada_em'] ?? null,
                    'encerrada_em' => $item['encerrada_em'] ?? null,
                    'segredo_assinatura' => null,
                ]);
            }
        }

        return $this->falharComBackoff($transferencia, new NotaFlowsProtocoloException(
            'NotaFlows resposta_invalida: pedido aberto não encontrado na listagem.',
            409,
            'resposta_invalida',
            'resposta_invalida',
        ));
    }

    private function adotarJaVinculada(Venue $venue, NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia
    {
        $organizacaoUuid = $this->resolverOrganizacaoDoDocumento($transferencia->documento, $venue->id);

        if ($organizacaoUuid === null) {
            return $this->bloquear($transferencia, 'organizacao_ja_vinculada_nao_resolvida');
        }

        $transferencia->forceFill([
            'estado' => NotaFlowsTransferenciaEstado::Concluida,
            'ultimo_erro_codigo' => null,
            'falhas_consecutivas' => 0,
            'encerrada_em' => now(),
            'proxima_consulta_em' => now()->addSeconds($this->intervalo('intervalo_retomada', 600)),
        ])->save();
        $transferencia->refresh();

        AuditLogger::record('notaflows.transferencia.solicitada', $transferencia, null, [
            'estado' => $transferencia->estado->value,
            'tentativa' => $transferencia->tentativa,
        ]);

        app(RetomarProvisionamentoPosTransferenciaNotaFlowsAction::class)->execute($transferencia);

        return $transferencia->refresh();
    }

    private function resolverOrganizacaoDoDocumento(string $documento, string $venueId): ?string
    {
        $alvo = preg_replace('/\D+/', '', $documento) ?? '';
        $correspondencias = [];

        foreach ($this->organizacoes->listarOrganizacoes() as $item) {
            if (! is_array($item)) {
                continue;
            }

            $documentoItem = preg_replace('/\D+/', '', (string) ($item['documento'] ?? '')) ?? '';
            $uuid = $item['uuid'] ?? null;

            if ($documentoItem === $alvo && ($item['estado'] ?? null) === 'ativa' && is_string($uuid) && Str::isUuid($uuid)) {
                $correspondencias[] = $uuid;
            }
        }

        $correspondencias = array_values(array_unique($correspondencias));

        if (count($correspondencias) !== 1) {
            return null;
        }

        $uuid = $correspondencias[0];

        $pertenceAOutro = NotaFlowsOrganizacao::query()
            ->where('organizacao_uuid', $uuid)
            ->where('venue_id', '!=', $venueId)
            ->exists();

        return $pertenceAOutro ? null : $uuid;
    }

    private function webhookUrlDa(NotaFlowsTransferencia $transferencia): ?string
    {
        if (! $transferencia->webhook_habilitado) {
            return null;
        }

        $base = rtrim(trim((string) config('notaflows.webhook.base_url')), '/');

        if ($base === '') {
            return null;
        }

        return $base.'/api/notaflows/webhooks/transferencias/'.$transferencia->id;
    }

    private function trocarChave(Venue $venue, NotaFlowsTransferencia $transferencia): NotaFlowsTransferencia
    {
        $novaTentativa = $transferencia->tentativa + 1;

        $transferencia->forceFill([
            'tentativa' => $novaTentativa,
            'chave_idempotencia' => $this->montarChave($venue, $transferencia->documento, $novaTentativa),
        ])->save();
        $transferencia->refresh();

        return $transferencia;
    }

    private function falharComBackoff(NotaFlowsTransferencia $transferencia, Throwable $e): NotaFlowsTransferencia
    {
        $codigo = $this->codigoDe($e);
        $falhas = (int) $transferencia->falhas_consecutivas;

        if ($e instanceof NotaFlowsLimiteException && $e->retryAfter() !== null) {
            $segundos = max($e->retryAfter(), 60);
        } else {
            $maximo = $this->intervalo('backoff_max', 3600);
            $segundos = (int) min(60 * (2 ** $falhas), $maximo);
        }

        $transferencia->forceFill([
            'falhas_consecutivas' => $falhas + 1,
            'ultimo_erro_codigo' => $this->limitar($codigo, 64),
            'proxima_consulta_em' => now()->addSeconds($segundos),
        ])->save();
        $transferencia->refresh();

        Log::warning('notaflows.transferencia.erro', [
            'venue_id' => $transferencia->venue_id,
            'etapa' => 'iniciar',
            'codigo' => $codigo,
            'principal' => 'revendedor',
        ]);

        throw $e;
    }

    private function codigoDe(Throwable $e): string
    {
        if ($e instanceof NotaFlowsException || $e instanceof NotaFlowsProvisionamentoException) {
            return $e->codigo() ?? 'erro_desconhecido';
        }

        return 'erro_desconhecido';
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
            NotaFlowsTransferenciaEstado::AguardandoConversaoManual => $this->intervalo('intervalo_conversao_manual', 21600),
            NotaFlowsTransferenciaEstado::Concluida => $this->intervalo('intervalo_retomada', 600),
            NotaFlowsTransferenciaEstado::AguardandoCota => $this->intervalo('intervalo_cota_minimo', 3600),
            default => $this->intervalo('intervalo_solicitada', 300),
        };
    }

    private function intervalo(string $chave, int $padrao): int
    {
        $valor = config('notaflows.transferencia.'.$chave, $padrao);

        return is_numeric($valor) ? (int) $valor : $padrao;
    }

    /**
     * @return list<string>
     */
    private function escoposDoVinculo(): array
    {
        $escopos = config('notaflows.escopos_vinculo', []);

        if (! is_array($escopos)) {
            return [];
        }

        return array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos));
    }

    /**
     * @return list<string>
     */
    private function escoposDa(NotaFlowsTransferencia $transferencia): array
    {
        $escopos = $transferencia->escopos;

        if (! is_array($escopos)) {
            return $this->escoposDoVinculo();
        }

        return array_values(array_map(static fn ($escopo): string => (string) $escopo, $escopos));
    }

    private function limitar(string $valor, int $limite): string
    {
        return mb_substr($valor, 0, $limite);
    }
}
