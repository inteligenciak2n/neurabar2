<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
use App\Models\NotaFlowsOrganizacao;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Reconciliação do estado local dos vínculos com GET /v1/revendedor/organizacoes (T2.8, D9).
 */
final class ReconciliarOrganizacoesNotaFlowsAction
{
    private const ESTADOS_REMOTOS_CONHECIDOS = ['ativa', 'suspensa', 'encerrada'];

    public function __construct(private readonly NotaFlowsOrganizacoesApi $api) {}

    /**
     * @return array{atualizadas: int, divergencias: list<array{tipo: string, organizacao_uuid: ?string, venue_id: ?string}>}
     */
    public function execute(): array
    {
        $remotas = $this->api->listarOrganizacoes();

        /** @var array<string, ?string> $remotasPorUuid */
        $remotasPorUuid = [];

        foreach ($remotas as $item) {
            if (! is_array($item)) {
                continue;
            }

            $uuid = $item['uuid'] ?? null;

            if (! is_string($uuid) || $uuid === '') {
                continue;
            }

            $estado = $item['estado'] ?? null;
            $remotasPorUuid[$uuid] = is_string($estado) ? $estado : null;
        }

        $locais = NotaFlowsOrganizacao::query()->get();

        /** @var array<string, true> $locaisPorUuid */
        $locaisPorUuid = [];

        foreach ($locais as $local) {
            if (is_string($local->organizacao_uuid) && $local->organizacao_uuid !== '') {
                $locaisPorUuid[$local->organizacao_uuid] = true;
            }
        }

        $atualizadas = 0;
        /** @var list<array{tipo: string, organizacao_uuid: ?string, venue_id: ?string}> $divergencias */
        $divergencias = [];
        /** @var list<Throwable> $erros */
        $erros = [];

        foreach ($locais as $linha) {
            $estadoLocal = $linha->estado;

            if ($estadoLocal === NotaFlowsVinculoEstado::Pendente || $estadoLocal === NotaFlowsVinculoEstado::Encerrado) {
                continue;
            }

            $uuid = $linha->organizacao_uuid;

            if (! is_string($uuid) || $uuid === '') {
                continue;
            }

            if ($estadoLocal === NotaFlowsVinculoEstado::OrganizacaoCriada) {
                if (! array_key_exists($uuid, $remotasPorUuid)) {
                    $divergencias[] = [
                        'tipo' => 'vinculo_sem_remota',
                        'organizacao_uuid' => $uuid,
                        'venue_id' => $linha->venue_id,
                    ];
                }

                continue;
            }

            $lock = Cache::lock('notaflows:vinculo:'.$linha->venue_id, 60);

            try {
                $lock->block(0);
            } catch (LockTimeoutException) {
                continue;
            }

            try {
                $atual = NotaFlowsOrganizacao::query()->find($linha->id);

                if ($atual === null) {
                    continue;
                }

                $estadoAtual = $atual->estado;

                if ($estadoAtual !== NotaFlowsVinculoEstado::Ativo && $estadoAtual !== NotaFlowsVinculoEstado::Suspenso) {
                    continue;
                }

                $uuidAtual = $atual->organizacao_uuid;

                if (! is_string($uuidAtual) || $uuidAtual === '') {
                    continue;
                }

                if (! array_key_exists($uuidAtual, $remotasPorUuid)) {
                    $divergencias[] = [
                        'tipo' => 'vinculo_sem_remota',
                        'organizacao_uuid' => $uuidAtual,
                        'venue_id' => $atual->venue_id,
                    ];

                    continue;
                }

                $estadoRemoto = $remotasPorUuid[$uuidAtual];

                if ($estadoRemoto === null || ! in_array($estadoRemoto, self::ESTADOS_REMOTOS_CONHECIDOS, true)) {
                    $atual->forceFill([
                        'estado_remoto' => $estadoRemoto === null ? null : mb_substr($estadoRemoto, 0, 24),
                        'ultima_reconciliacao_em' => now(),
                    ])->save();

                    $atualizadas++;
                    $divergencias[] = [
                        'tipo' => 'estado_remoto_desconhecido',
                        'organizacao_uuid' => $uuidAtual,
                        'venue_id' => $atual->venue_id,
                    ];

                    Log::warning('notaflows.vinculo.reconciliado', [
                        'venue_id' => $atual->venue_id,
                        'etapa' => 'reconciliacao',
                        'codigo' => 'estado_remoto_desconhecido',
                        'principal' => 'revendedor',
                    ]);

                    continue;
                }

                $novoEstado = match ($estadoRemoto) {
                    'ativa' => NotaFlowsVinculoEstado::Ativo,
                    'suspensa' => NotaFlowsVinculoEstado::Suspenso,
                    'encerrada' => NotaFlowsVinculoEstado::Encerrado,
                };

                $mudou = $atual->estado !== $novoEstado || $atual->estado_remoto !== $estadoRemoto;

                if (! $mudou) {
                    continue;
                }

                $atual->forceFill([
                    'estado' => $novoEstado,
                    'estado_remoto' => $estadoRemoto,
                    'ultima_reconciliacao_em' => now(),
                ]);

                if ($novoEstado === NotaFlowsVinculoEstado::Encerrado) {
                    $atual->limparCredencialLocal();

                    if ($atual->encerrado_em === null) {
                        $atual->encerrado_em = now();
                    }
                }

                $atual->save();
                $atualizadas++;

                AuditLogger::record('notaflows.vinculo.reconciliado', $atual, null, [
                    'estado' => $atual->estado->value,
                    'organizacao_uuid' => $atual->organizacao_uuid,
                    'credencial_client_id' => $atual->credencial_client_id,
                ]);

                Log::info('notaflows.vinculo.reconciliado', [
                    'venue_id' => $atual->venue_id,
                    'etapa' => 'reconciliacao',
                    'codigo' => $novoEstado->value,
                    'principal' => 'revendedor',
                ]);
            } catch (Throwable $e) {
                $erros[] = $e;
            } finally {
                $lock->release();
            }
        }

        foreach (array_keys($remotasPorUuid) as $uuidRemota) {
            if (! isset($locaisPorUuid[$uuidRemota])) {
                $divergencias[] = [
                    'tipo' => 'remota_sem_vinculo',
                    'organizacao_uuid' => $uuidRemota,
                    'venue_id' => null,
                ];
            }
        }

        if ($erros !== []) {
            throw new RuntimeException(
                sprintf('Falha ao reconciliar %d vínculo(s).', count($erros)),
                0,
                $erros[0],
            );
        }

        return [
            'atualizadas' => $atualizadas,
            'divergencias' => $divergencias,
        ];
    }
}
