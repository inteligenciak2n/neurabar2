<?php

namespace App\Actions\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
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
use Throwable;

/**
 * Rotação do segredo da credencial delegada de um vínculo ativo (T2.5).
 */
final class RotacionarCredencialNotaFlowsAction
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

            $organizacaoUuid = $vinculo->organizacao_uuid;
            $clientId = $vinculo->credencial_client_id;

            if ($vinculo->estado !== NotaFlowsVinculoEstado::Ativo
                || ! is_string($organizacaoUuid)
                || ! Str::isUuid($organizacaoUuid)
                || ! is_string($clientId)
                || ! Str::isUuid($clientId)) {
                throw new NotaFlowsProvisionamentoException(
                    'Vínculo NotaFlows está em estado inválido para rotação.',
                    'vinculo_em_estado_invalido',
                );
            }

            $principalAntigo = NotaFlowsPrincipal::delegado(
                $clientId,
                (string) ($vinculo->credencial_secret ?? ''),
                $vinculo->escopos,
            );

            $chave = $vinculo->rotacao_chave;

            if (! is_string($chave) || $chave === '') {
                $chave = $this->novaChaveRotacao($venue);
                $this->persistirChaveRotacao($vinculo, $chave);
            }

            try {
                $resposta = $this->api->rotacionarCredencial($organizacaoUuid, $clientId, $chave);

                if (! $this->temSegredo($resposta)) {
                    $chave = $this->novaChaveRotacao($venue);
                    $this->persistirChaveRotacao($vinculo, $chave);

                    $resposta = $this->api->rotacionarCredencial($organizacaoUuid, $clientId, $chave);

                    if (! $this->temSegredo($resposta)) {
                        $this->gravarUltimoErro($vinculo->id, 'credencial_resposta_invalida');
                        $vinculo->ultimo_erro_codigo = 'credencial_resposta_invalida';

                        throw new NotaFlowsProvisionamentoException(
                            'Resposta de rotação de credencial sem segredo.',
                            'credencial_resposta_invalida',
                        );
                    }
                }
            } catch (NotaFlowsException $e) {
                $codigo = $e->codigo() ?? 'erro_desconhecido';
                $this->gravarUltimoErro($vinculo->id, $codigo);
                $vinculo->ultimo_erro_codigo = $codigo;

                Log::warning('notaflows.vinculo.erro', [
                    'venue_id' => $venue->id,
                    'etapa' => 'rotacao',
                    'codigo' => $codigo,
                    'principal' => 'revendedor',
                ]);

                throw $e;
            }

            $segredoNovo = (string) $resposta['client_secret'];
            $segredoAnterior = $vinculo->credencial_secret;
            $rotacionadaAnterior = $vinculo->credencial_rotacionada_em;

            try {
                $vinculo->forceFill([
                    'credencial_secret' => $segredoNovo,
                    'credencial_rotacionada_em' => now(),
                    'rotacao_chave' => null,
                    'ultimo_erro_codigo' => null,
                ])->save();
            } catch (Throwable $e) {
                $vinculo->credencial_secret = $segredoAnterior;
                $vinculo->credencial_rotacionada_em = $rotacionadaAnterior;

                throw $e;
            }

            $this->tokens->invalidar($principalAntigo);

            $vinculo->refresh();

            AuditLogger::record('notaflows.vinculo.rotacionado', $vinculo, null, [
                'estado' => $vinculo->estado->value,
                'organizacao_uuid' => $vinculo->organizacao_uuid,
                'credencial_client_id' => $vinculo->credencial_client_id,
            ]);

            Log::info('notaflows.vinculo.rotacionado', [
                'venue_id' => $venue->id,
                'etapa' => 'rotacao',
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

    /**
     * @param  array{client_secret: ?string, segredo_disponivel: bool}  $resposta
     */
    private function temSegredo(array $resposta): bool
    {
        return $resposta['segredo_disponivel'] === true
            && is_string($resposta['client_secret'] ?? null)
            && $resposta['client_secret'] !== '';
    }

    private function novaChaveRotacao(Venue $venue): string
    {
        return 'neurabar:rot:'.$venue->id.':'.(string) Str::ulid();
    }

    private function persistirChaveRotacao(NotaFlowsOrganizacao $vinculo, string $chave): void
    {
        NotaFlowsOrganizacao::query()->whereKey($vinculo->id)->update(['rotacao_chave' => $chave]);
        $vinculo->refresh();
    }

    private function gravarUltimoErro(string $vinculoId, string $codigo): void
    {
        NotaFlowsOrganizacao::query()->whereKey($vinculoId)->update([
            'ultimo_erro_codigo' => mb_substr($codigo, 0, 64),
        ]);
    }
}
