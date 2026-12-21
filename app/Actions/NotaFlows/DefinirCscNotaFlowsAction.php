<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Services\NotaFlows\NotaFlowsConfiguracaoFiscalApi;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Definição do CSC no emitente do venue (T3.6, D7).
 *
 * O código do CSC nunca é persistido/logado; localmente só ficam `csc_id`
 * (identificador) e `csc_configurado_em`.
 */
final class DefinirCscNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{csc_configurado: bool}
     */
    public function execute(Venue $venue, string $cscId, string $cscCodigo): array
    {
        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $adquiriu = false;

        try {
            try {
                $adquiriu = (bool) $lock->block(5);
            } catch (LockTimeoutException) {
                $adquiriu = false;
            }

            if (! $adquiriu) {
                throw new NotaFlowsProvisionamentoException(
                    'Configuração fiscal já está em andamento.',
                    'fiscal_em_andamento',
                );
            }

            $settings = $this->carregarSettingsComEmitente($venue);
            $principal = $this->resolver->principalDoVenue($venue);
            $referencia = (string) $settings->emitente_referencia;

            try {
                $this->api->definirCsc($principal, $referencia, $cscId, $cscCodigo);
            } catch (NotaFlowsNaoEncontradoException) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('emitente_inconsistente', 409);
            } catch (NotaFlowsException $e) {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
            }

            $agora = now();

            $settings->forceFill([
                'csc_id' => $cscId,
                'csc_configurado_em' => $agora,
            ])->save();

            AuditLogger::record('notaflows.fiscal.csc_definido', $settings, null, [
                'csc_id' => $cscId,
                'csc_configurado_em' => $agora->toIso8601String(),
            ]);

            Log::info(
                'notaflows.fiscal.csc_definido',
                [
                    'venue_id' => $venue->id,
                    'etapa' => 'csc',
                    'codigo' => 'ok',
                    'ja_configurado' => false,
                ],
            );

            return ['csc_configurado' => true];
        } catch (NotaFlowsProvisionamentoException $e) {
            Log::warning(
                'notaflows.fiscal.csc_falhou',
                [
                    'venue_id' => $venue->id,
                    'etapa' => 'csc',
                    'codigo' => $e->codigo(),
                    'ja_configurado' => false,
                ],
            );

            throw $e;
        } catch (NotaFlowsException $e) {
            Log::warning(
                'notaflows.fiscal.csc_falhou',
                [
                    'venue_id' => $venue->id,
                    'etapa' => 'csc',
                    'codigo' => $e->codigo() ?? 'erro_desconhecido',
                    'ja_configurado' => false,
                ],
            );

            throw $e;
        } finally {
            unset($cscCodigo);

            if ($adquiriu) {
                $lock->release();
            }
        }
    }

    private function carregarSettingsComEmitente(Venue $venue): VenueFiscalSettings
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings === null
            || ! is_string($settings->emitente_referencia)
            || ! Str::isUuid($settings->emitente_referencia)) {
            throw NotaFlowsConfiguracaoFiscalException::porCodigo('fiscal_emitente_ausente', 409);
        }

        return $settings;
    }
}
