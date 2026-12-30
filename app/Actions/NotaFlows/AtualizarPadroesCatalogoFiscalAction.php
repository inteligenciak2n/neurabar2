<?php

namespace App\Actions\NotaFlows;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\Audit\AuditLogger;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use BackedEnum;
use Illuminate\Support\Arr;

/**
 * Atualiza os 6 padrões do catálogo fiscal do venue (T4.7, D2, D13).
 *
 * Nunca toca campos de emitente/certificado/CSC da fase-3.
 */
final class AtualizarPadroesCatalogoFiscalAction
{
    /**
     * @param  array<string, mixed>  $dados
     */
    public function execute(Venue $venue, array $dados): VenueFiscalSettings
    {
        $settings = VenueFiscalSettings::query()->firstOrNew(['venue_id' => $venue->id]);

        if (! $settings->exists) {
            $settings->venue_id = $venue->id;
        }

        $before = $this->valoresPadroes($settings);

        $atributos = Arr::only($dados, CatalogoFiscalRegras::CAMPOS_PADROES);
        $settings->fill($atributos);
        $settings->save();

        $settings = $settings->refresh();
        $after = $this->valoresPadroes($settings);

        AuditLogger::record('notaflows.catalogo_fiscal.padroes_atualizados', $settings, $before, $after);

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private function valoresPadroes(VenueFiscalSettings $settings): array
    {
        $atributos = $settings->getAttributes();
        $valores = [];

        foreach (CatalogoFiscalRegras::CAMPOS_PADROES as $campo) {
            $valor = $atributos[$campo] ?? null;

            if ($valor instanceof BackedEnum) {
                $valor = $valor->value;
            }

            $valores[$campo] = $valor;
        }

        return $valores;
    }
}
