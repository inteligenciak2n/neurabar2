<?php

namespace App\Actions\NotaFlows;

use App\Enums\AmbienteFiscal;
use App\Enums\FiscalNoteEstado;
use App\Enums\GatilhoEmissao;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Fiscal\FiscalNote;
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
 * Alternância de ambiente do emitente `homologacao` ⇄ `producao` (T10.4).
 *
 * A verdade é sempre lida ao vivo do provedor (D1/D2); a ida para produção
 * aplica o gate local fail-closed (D3) e exige confirmação explícita (D4);
 * a volta para homologação nunca é bloqueada pelo checklist.
 */
final class AlternarAmbienteEmitenteNotaFlowsAction
{
    public function __construct(
        private readonly NotaFlowsConfiguracaoFiscalApi $api,
        private readonly NotaFlowsCredencialResolver $resolver,
        private readonly ConsultarSituacaoFiscalNotaFlowsAction $situacao,
    ) {}

    /**
     * @return array{
     *     alterado: bool,
     *     ambiente: string,
     *     ambiente_anterior: ?string,
     *     gatilhos_automaticos: bool,
     *     notas_nao_enviadas: int
     * }
     */
    public function execute(Venue $venue, AmbienteFiscal $ambiente, bool $confirmado): array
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
            $emitenteReferencia = (string) $settings->emitente_referencia;

            $situacaoAtual = $this->situacao->execute($venue);

            if (($situacaoAtual['indisponivel'] ?? false) === true) {
                throw NotaFlowsConfiguracaoFiscalException::porCodigo('provedor_indisponivel', 503);
            }

            $ambienteBruto = $situacaoAtual['emitente']['ambiente'] ?? null;
            $ambienteAnterior = is_string($ambienteBruto) && $ambienteBruto !== '' ? $ambienteBruto : null;

            if ($ambienteAnterior === $ambiente->value) {
                return $this->resultado($venue, $settings, false, $ambiente, $ambienteAnterior);
            }

            if ($ambiente === AmbienteFiscal::Producao) {
                if (! $confirmado) {
                    throw NotaFlowsConfiguracaoFiscalException::porCodigo('ambiente_confirmacao_ausente', 422);
                }

                $pendencias = $situacaoAtual['producao']['pendencias'] ?? [];
                $bloqueantes = array_values(array_filter(
                    $pendencias,
                    static fn (mixed $pendencia): bool => $pendencia !== 'ambiente_homologacao',
                ));

                if ($bloqueantes !== []) {
                    throw NotaFlowsConfiguracaoFiscalException::porCodigo('producao_checklist_incompleto', 409);
                }
            }

            $principal = $this->resolver->principalDoVenue($venue);

            try {
                $resposta = $this->api->atualizarAmbienteEmitente($principal, $emitenteReferencia, $ambiente);
            } catch (NotaFlowsException $e) {
                throw NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($e);
            }

            if (($resposta['ambiente'] ?? null) !== $ambiente->value) {
                throw new NotaFlowsProtocoloException(
                    'NotaFlows resposta_invalida: PATCH emitente devolveu outro ambiente.',
                    200,
                    'resposta_invalida',
                    'resposta_invalida',
                );
            }

            AuditLogger::record('notaflows.fiscal.ambiente_alterado', $settings, [
                'ambiente' => $ambienteAnterior,
            ], [
                'ambiente' => $ambiente->value,
                'confirmado' => $confirmado,
            ]);

            Log::info('notaflows.fiscal.ambiente_alterado', [
                'venue_id' => $venue->id,
                'etapa' => 'ambiente',
                'codigo' => 'ok',
            ]);

            return $this->resultado($venue, $settings, true, $ambiente, $ambienteAnterior);
        } catch (NotaFlowsProvisionamentoException $e) {
            Log::warning('notaflows.fiscal.ambiente_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'ambiente',
                'codigo' => $e->codigo(),
            ]);

            throw $e;
        } catch (NotaFlowsException $e) {
            Log::warning('notaflows.fiscal.ambiente_falhou', [
                'venue_id' => $venue->id,
                'etapa' => 'ambiente',
                'codigo' => $e->codigo() ?? 'erro_desconhecido',
            ]);

            throw $e;
        } finally {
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

    /**
     * @return array{
     *     alterado: bool,
     *     ambiente: string,
     *     ambiente_anterior: ?string,
     *     gatilhos_automaticos: bool,
     *     notas_nao_enviadas: int
     * }
     */
    private function resultado(
        Venue $venue,
        VenueFiscalSettings $settings,
        bool $alterado,
        AmbienteFiscal $ambiente,
        ?string $ambienteAnterior,
    ): array {
        return [
            'alterado' => $alterado,
            'ambiente' => $ambiente->value,
            'ambiente_anterior' => $ambienteAnterior,
            'gatilhos_automaticos' => $settings->nfce_gatilho_salao === GatilhoEmissao::Automatico
                || $settings->nfce_gatilho_delivery === GatilhoEmissao::Automatico,
            'notas_nao_enviadas' => FiscalNote::query()
                ->where('venue_id', $venue->id)
                ->whereIn('estado', [
                    FiscalNoteEstado::Aguardando->value,
                    FiscalNoteEstado::Enviando->value,
                    FiscalNoteEstado::Falhou->value,
                ])
                ->count(),
        ];
    }
}
