<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsOrganizacoesApi;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Encerramento do vínculo NotaFlows e descarte da credencial local (T2.6, D10).
 */
final class EncerrarVinculoNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsOrganizacoesApi $api,
        private readonly NotaFlowsTokenManager $tokens,
    ) {}

    public function execute(Venue $venue): NotaFlowsOrganizacao
    {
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
                throw new NotaFlowsProvisionamentoException(
                    'Vínculo NotaFlows não existe para este venue.',
                    'vinculo_inexistente',
                );
            }

            if ($vinculo->estado === NotaFlowsVinculoEstado::Encerrado) {
                return $vinculo;
            }

            $organizacaoUuid = $vinculo->organizacao_uuid;

            if (! is_string($organizacaoUuid) || ! Str::isUuid($organizacaoUuid)) {
                throw new NotaFlowsProvisionamentoException(
                    'Vínculo NotaFlows não possui organização remota.',
                    'vinculo_inexistente',
                );
            }

            $clientId = $vinculo->credencial_client_id;
            $haviaCredencial = is_string($clientId) && $clientId !== '';

            $principalAntigo = $haviaCredencial
                ? NotaFlowsPrincipal::delegado($clientId, (string) ($vinculo->credencial_secret ?? ''), $vinculo->escopos)
                : null;

            try {
                $this->api->encerrarVinculo($organizacaoUuid);
            } catch (NotaFlowsException $e) {
                $codigo = $e->codigo() ?? 'erro_desconhecido';
                NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update([
                    'ultimo_erro_codigo' => mb_substr($codigo, 0, 64),
                ]);
                $vinculo->ultimo_erro_codigo = $codigo;

                Log::warning('notaflows.vinculo.erro', [
                    'venue_id' => $venue->id,
                    'etapa' => 'encerramento',
                    'codigo' => $codigo,
                    'principal' => 'revendedor',
                ]);

                throw $e;
            }

            $vinculo->forceFill([
                'estado' => NotaFlowsVinculoEstado::Encerrado,
                'encerrado_em' => now(),
                'credencial_secret' => null,
                'credencial_client_id' => null,
                'rotacao_chave' => null,
                'webhook_estado' => NotaFlowsWebhookEstado::Ausente,
                'webhook_segredo' => null,
                'webhook_referencia' => null,
                'proxima_sincronizacao_em' => null,
            ])->save();

            if ($principalAntigo !== null) {
                $this->tokens->invalidar($principalAntigo);
            }

            $vinculo->refresh();

            AuditLogger::record('notaflows.vinculo.encerrado', $vinculo, null, [
                'estado' => $vinculo->estado->value,
                'organizacao_uuid' => $vinculo->organizacao_uuid,
                'credencial_client_id' => $vinculo->credencial_client_id,
            ]);

            Log::info('notaflows.vinculo.encerrado', [
                'venue_id' => $venue->id,
                'etapa' => 'encerramento',
                'codigo' => 'ok',
                'principal' => 'revendedor',
            ]);

            return $vinculo;
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }
    }
}
