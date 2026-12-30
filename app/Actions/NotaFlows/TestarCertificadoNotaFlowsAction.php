<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsException;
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
 * Teste do certificado A1 ativo do venue contra a SEFAZ de homologação (T10.3).
 *
 * Não persiste `testado_em` localmente (D1) e não repete automaticamente
 * falhas transitórias: o retry é manual na UI (D5).
 */
final class TestarCertificadoNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
    ) {}

    /**
     * @return array{aprovado: bool, disponivel: ?bool, codigo_status: ?int, testado_em: ?string, certificado_referencia: string}
     */
    public function execute(Venue $venue): array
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

            $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();
            $referencia = $settings?->certificado_referencia;

            if (! is_string($referencia) || ! Str::isUuid($referencia)) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_sem_referencia', 409);
            }

            $principal = $this->resolver->principalDoVenue($venue);

            try {
                $resultado = $this->api->testarCertificado($principal, $referencia);
            } catch (NotaFlowsException $e) {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
            }

            $aprovado = $resultado['disponivel'] === true && $resultado['testado_em'] !== null;

            if (! $aprovado) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('certificado_nao_aprovado', 422);
            }

            AuditLogger::record('notaflows.fiscal.certificado_testado', $settings, null, [
                'certificado_referencia' => $referencia,
                'disponivel' => $resultado['disponivel'],
                'codigo_status' => $resultado['codigo_status'],
                'testado_em' => $resultado['testado_em'],
            ]);

            Log::info('notaflows.fiscal.certificado_testado', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado_teste',
                'codigo' => 'ok',
            ]);

            return [
                'aprovado' => true,
                'disponivel' => $resultado['disponivel'],
                'codigo_status' => $resultado['codigo_status'],
                'testado_em' => $resultado['testado_em'],
                'certificado_referencia' => $referencia,
            ];
        } catch (NotaFlowsProvisionamentoException $e) {
            Log::warning('notaflows.fiscal.certificado_teste_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado_teste',
                'codigo' => $e->codigo(),
            ]);

            throw $e;
        } catch (NotaFlowsException $e) {
            Log::warning('notaflows.fiscal.certificado_teste_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'certificado_teste',
                'codigo' => $e->codigo() ?? 'erro_desconhecido',
            ]);

            throw $e;
        } finally {
            if ($adquiriu) {
                $lock->release();
            }
        }
    }
}
