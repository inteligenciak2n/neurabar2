<?php

namespace Database\Factories\Settings;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<VenueFiscalSettings>
 */
class VenueFiscalSettingsFactory extends Factory
{
    protected $model = VenueFiscalSettings::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'serie_nfce' => 1,
            'ultimo_numero_nfce' => 0,
        ];
    }

    public function completo(): static
    {
        return $this->state(fn (): array => [
            'razao_social' => 'Bar Fiscal Ltda',
            'nome_fantasia' => 'Bar Fiscal',
            'inscricao_estadual' => '123456789',
            'crt' => 1,
            'regime_pis_cofins' => null,
            'uf' => 'SP',
            'codigo_municipio' => '3550308',
            'municipio' => 'São Paulo',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'complemento' => null,
            'cep' => '01001000',
            'telefone' => '11999999999',
            'serie_nfce' => 1,
            'ultimo_numero_nfce' => 0,
            'emitente_referencia' => (string) Str::uuid(),
            'emitente_cadastrado_em' => now(),
        ]);
    }

    public function semEmitente(): static
    {
        return $this->completo()->state(fn (): array => [
            'emitente_referencia' => null,
            'emitente_cadastrado_em' => null,
        ]);
    }

    public function comPadroesDoCatalogo(?string $ncm = '21069090'): static
    {
        return $this->state(fn (): array => [
            'ncm_padrao' => $ncm,
            'cfop_padrao' => '5102',
            'unidade_padrao' => 'UN',
            'origem_padrao' => 0,
            'csosn_padrao' => '102',
            'perfil_tributario_padrao' => 'padrao',
        ]);
    }
}
