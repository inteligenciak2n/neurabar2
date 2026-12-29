<?php

namespace App\Actions\NotaFlows;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Log;

/**
 * Sinaliza o vencimento de certificado no painel do venue (T6.6, D11).
 *
 * Não renova o certificado: apenas marca o alerta e, quando o provedor
 * informa `dados.valido_ate` válido (Y-m-d), atualiza a data exibida.
 */
final class RegistrarAlertaCertificadoAction
{
    public function execute(Venue $venue, ?string $validoAte): void
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings === null) {
            Log::warning('notaflows.certificado.sem_settings', [
                'venue_id' => (string) $venue->id,
            ]);

            return;
        }

        $dados = ['certificado_alerta_vencimento_em' => now()];

        if (is_string($validoAte) && self::dataValida($validoAte)) {
            $dados['certificado_valido_ate'] = $validoAte;
        }

        $settings->forceFill($dados)->save();
    }

    private static function dataValida(string $valor): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1) {
            return false;
        }

        [$ano, $mes, $dia] = array_map('intval', explode('-', $valor));

        return checkdate($mes, $dia, $ano);
    }
}
