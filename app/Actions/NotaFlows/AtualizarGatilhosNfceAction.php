<?php

namespace App\Actions\NotaFlows;

use App\Enums\GatilhoEmissao;
use App\Models\Settings\VenueFiscalSettings;
use App\Services\Audit\AuditLogger;

/**
 * Edição dos gatilhos de emissão por canal (T5.6, D8, D13).
 */
final class AtualizarGatilhosNfceAction
{
    public function execute(
        VenueFiscalSettings $settings,
        GatilhoEmissao $salao,
        GatilhoEmissao $delivery,
    ): VenueFiscalSettings {
        $before = $this->valores($settings);

        $settings->forceFill([
            'nfce_gatilho_salao' => $salao,
            'nfce_gatilho_delivery' => $delivery,
        ])->save();

        $settings->refresh();
        $after = $this->valores($settings);

        AuditLogger::record('notaflows.nfce.gatilhos_atualizados', $settings, $before, $after);

        return $settings;
    }

    /**
     * @return array{nfce_gatilho_salao: ?string, nfce_gatilho_delivery: ?string}
     */
    private function valores(VenueFiscalSettings $settings): array
    {
        return [
            'nfce_gatilho_salao' => $this->valor($settings, 'nfce_gatilho_salao'),
            'nfce_gatilho_delivery' => $this->valor($settings, 'nfce_gatilho_delivery'),
        ];
    }

    private function valor(VenueFiscalSettings $settings, string $campo): ?string
    {
        $valor = $settings->getAttribute($campo);

        if ($valor instanceof GatilhoEmissao) {
            return $valor->value;
        }

        return is_string($valor) ? $valor : null;
    }
}
