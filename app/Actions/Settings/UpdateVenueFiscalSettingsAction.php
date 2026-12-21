<?php

namespace App\Actions\Settings;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Arr;

/**
 * Persiste os dados fiscais locais do venue na conexão operacional (T3.3).
 */
final class UpdateVenueFiscalSettingsAction
{
    /**
     * @var list<string>
     */
    private const CAMPOS_LOCAIS = [
        'razao_social',
        'nome_fantasia',
        'inscricao_estadual',
        'crt',
        'regime_pis_cofins',
        'uf',
        'codigo_municipio',
        'municipio',
        'logradouro',
        'numero',
        'bairro',
        'complemento',
        'cep',
        'telefone',
        'serie_nfce',
        'ultimo_numero_nfce',
    ];

    /**
     * @param  array<string, mixed>  $dados
     */
    public function execute(Venue $venue, array $dados): VenueFiscalSettings
    {
        $atributos = Arr::only($dados, self::CAMPOS_LOCAIS);

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->first();

        if ($settings === null) {
            $settings = new VenueFiscalSettings;
            $settings->venue_id = $venue->id;
        }

        $settings->fill($atributos);
        $settings->save();

        return $settings;
    }
}
