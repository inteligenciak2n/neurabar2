<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Retomada do provisionamento na conclusão da transferência (T9.6/D9).
 *
 * Resolve a organização transferida por documento + ativa + uuid inédito,
 * promove o vínculo local (pendente -> organizacao_criada) sob lock do vínculo,
 * libera o lock e chama Provisionar para emitir a credencial delegada própria.
 */
final class RetomarProvisionamentoPosTransferenciaNotaFlowsAction
{
    public function __construct(private readonly NotaFlowsOrganizacoesApi $organizacoes) {}

    public function execute(NotaFlowsTransferencia $transferencia): NotaFlowsOrganizacao
    {
        if ($transferencia->estado !== NotaFlowsTransferenciaEstado::Concluida) {
            throw new NotaFlowsProvisionamentoException(
                'Vínculo NotaFlows não pode ser retomado: pedido não está concluído.',
                'vinculo_em_estado_invalido',
            );
        }

        $organizacaoUuid = $this->resolverOrganizacaoUuid($transferencia);

        $venue = Venue::query()->find($transferencia->venue_id);

        if ($venue === null) {
            throw new NotaFlowsProvisionamentoException(
                'Vínculo NotaFlows está em estado inválido para retomada.',
                'vinculo_em_estado_invalido',
            );
        }

        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                throw new NotaFlowsProvisionamentoException(
                    'Provisionamento do vínculo NotaFlows já está em andamento.',
                    'provisionamento_em_andamento',
                );
            }

            $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->first();

            if ($vinculo === null) {
                try {
                    $vinculo = NotaFlowsOrganizacao::query()->create([
                        'venue_id' => $venue->id,
                        'estado' => NotaFlowsVinculoEstado::Pendente,
                        'escopos' => $this->escoposDoVinculo(),
                        'tentativa_credencial' => 1,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
                }
            }

            if ($vinculo->estado === NotaFlowsVinculoEstado::Ativo) {
                if ($vinculo->organizacao_uuid !== $organizacaoUuid) {
                    throw new NotaFlowsProvisionamentoException(
                        'Vínculo NotaFlows já está ativo com outra organização.',
                        'vinculo_em_estado_invalido',
                    );
                }

                $this->finalizarRetomada($transferencia);

                return $vinculo;
            }

            if ($vinculo->estado === NotaFlowsVinculoEstado::Pendente) {
                $vinculo->forceFill([
                    'organizacao_uuid' => $organizacaoUuid,
                    'estado_remoto' => 'ativa',
                    'estado' => NotaFlowsVinculoEstado::OrganizacaoCriada,
                    'provisionado_em' => now(),
                    'ultimo_erro_codigo' => null,
                ])->save();
                $vinculo->refresh();
            } elseif ($vinculo->estado === NotaFlowsVinculoEstado::OrganizacaoCriada) {
                if ($vinculo->organizacao_uuid !== null && $vinculo->organizacao_uuid !== $organizacaoUuid) {
                    throw new NotaFlowsProvisionamentoException(
                        'Vínculo NotaFlows está em estado inválido para retomada.',
                        'vinculo_em_estado_invalido',
                    );
                }
            } else {
                throw new NotaFlowsProvisionamentoException(
                    'Vínculo NotaFlows está em estado inválido para retomada.',
                    'vinculo_em_estado_invalido',
                );
            }
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }

        // Provisionar recebe Retomar no construtor; resolve-se lazy via app() no ponto de uso.
        $vinculo = app(ProvisionarOrganizacaoNotaFlowsAction::class)->execute($venue);

        $this->finalizarRetomada($transferencia);

        return $vinculo;
    }

    /**
     * D9: exatamente uma organização ativa com o documento, cujo uuid não
     * pertença a vínculo local de outro venue.
     */
    private function resolverOrganizacaoUuid(NotaFlowsTransferencia $transferencia): string
    {
        $documento = preg_replace('/\D+/', '', (string) $transferencia->documento) ?? '';
        $organizacoes = $this->organizacoes->listarOrganizacoes();
        $correspondencias = [];

        foreach ($organizacoes as $item) {
            if (! is_array($item)) {
                continue;
            }

            $documentoItem = preg_replace('/\D+/', '', (string) ($item['documento'] ?? '')) ?? '';
            $estado = $item['estado'] ?? null;
            $uuid = $item['uuid'] ?? null;

            if ($documentoItem === $documento
                && $estado === 'ativa'
                && is_string($uuid)
                && Str::isUuid($uuid)) {
                $correspondencias[] = $uuid;
            }
        }

        $correspondencias = array_values(array_unique($correspondencias));

        if (count($correspondencias) !== 1) {
            throw new NotaFlowsProvisionamentoException(
                'NotaFlows organization could not be resolved after the transfer.',
                'organizacao_nao_resolvida',
            );
        }

        $uuid = $correspondencias[0];

        $pertenceAOutroVenue = NotaFlowsOrganizacao::query()
            ->where('organizacao_uuid', $uuid)
            ->where('venue_id', '!=', $transferencia->venue_id)
            ->exists();

        if ($pertenceAOutroVenue) {
            throw new NotaFlowsProvisionamentoException(
                'NotaFlows organization could not be resolved after the transfer.',
                'organizacao_nao_resolvida',
            );
        }

        return $uuid;
    }

    private function finalizarRetomada(NotaFlowsTransferencia $transferencia): void
    {
        $transferencia->forceFill([
            'retomada_em' => $transferencia->retomada_em ?? now(),
            'venue_aberta_id' => null,
            'proxima_consulta_em' => null,
            'ultimo_erro_codigo' => null,
            'webhook_segredo' => null,
        ])->save();
        $transferencia->refresh();

        AuditLogger::record('notaflows.transferencia.retomada', $transferencia, null, [
            'estado' => $transferencia->estado->value,
            'tentativa' => $transferencia->tentativa,
        ]);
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
}
