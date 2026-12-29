<?php

namespace App\Actions\NotaFlows;

use App\Enums\CanalFiscal;
use App\Enums\GatilhoEmissao;
use App\Enums\ModuleCode;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\Orders\Attendance;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\Billing\ModuleAccessService;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gatilho automático por canal no fechamento da comanda (T5.6, D8, RD4).
 *
 * Nunca lança: problema fiscal jamais bloqueia o caixa/fechamento.
 */
class AgendarEmissaoAutomaticaNfceAction
{
    public function __construct(
        private readonly ModuleAccessService $moduleAccess,
        private readonly NotaFlowsCredencialResolver $credencialResolver,
        private readonly SolicitarEmissaoNfceAction $solicitar,
    ) {}

    public function execute(Attendance $attendance): void
    {
        try {
            $this->agendar($attendance);
        } catch (Throwable $e) {
            report($e);

            Log::warning('notaflows.emissao.agendamento_falhou', [
                'venue_id' => (string) $attendance->venue_id,
                'attendance_id' => (string) $attendance->id,
                'codigo' => $e instanceof EmissaoNfceNaoPermitidaException ? $e->codigo() : null,
            ]);
        }
    }

    private function agendar(Attendance $attendance): void
    {
        $atendimento = Attendance::query()
            ->whereKey($attendance->id)
            ->with(['payment.paymentItems', 'deliveryOrder'])
            ->first();

        if ($atendimento === null) {
            return;
        }

        $venue = Venue::query()->find($atendimento->venue_id);

        if ($venue === null || ! $this->moduleAccess->allows($venue, ModuleCode::FiscalNote)) {
            return;
        }

        $payment = $atendimento->payment;

        if ($payment === null || ! $payment->isSettled()) {
            return;
        }

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();
        $canal = $atendimento->deliveryOrder !== null ? CanalFiscal::Delivery : CanalFiscal::Salao;
        $gatilho = $canal === CanalFiscal::Delivery
            ? $settings?->nfce_gatilho_delivery
            : $settings?->nfce_gatilho_salao;

        if ($gatilho !== GatilhoEmissao::Automatico) {
            return;
        }

        if (! $this->venuePronto($venue, $settings)) {
            $this->solicitar->criarBloqueada($atendimento, 'automatica', 'venue_fiscal_incompleto');

            return;
        }

        $this->solicitar->execute($atendimento, 'automatica');
    }

    private function venuePronto(Venue $venue, ?VenueFiscalSettings $settings): bool
    {
        if ($settings === null) {
            return false;
        }

        $emitente = $settings->emitente_referencia;
        $certificado = $settings->certificado_referencia;

        if (! is_string($emitente) || trim($emitente) === ''
            || ! is_string($certificado) || trim($certificado) === ''
            || $settings->csc_configurado_em === null) {
            return false;
        }

        try {
            $this->credencialResolver->principalDoVenue($venue);
        } catch (NotaFlowsProvisionamentoException) {
            return false;
        }

        return true;
    }
}
