<?php

namespace Tests\Feature\NotaFlows;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Model operacional `VenueFiscalSettings` (T3.2, D1, D7).
 *
 * Referência do plano: VenueFiscalSettingsModelTest.
 */
class VenueFiscalSettingsModelTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_isolamento_por_tenant(): void
    {
        $venueA = Venue::factory()->create();
        $venueB = Venue::factory()->create();

        $settingsA = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venueA->id]);
        $settingsB = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venueB->id]);

        app()->instance('tenant', $venueA);
        $visiveisA = VenueFiscalSettings::query()->get();
        $this->assertCount(1, $visiveisA);
        $this->assertSame($settingsA->id, $visiveisA->first()->id);

        app()->instance('tenant', $venueB);
        $visiveisB = VenueFiscalSettings::query()->get();
        $this->assertCount(1, $visiveisB);
        $this->assertSame($settingsB->id, $visiveisB->first()->id);

        app()->forgetInstance('tenant');
        $this->assertSame(2, VenueFiscalSettings::query()->count());
    }

    public function test_campos_de_estado_nao_sao_fillable(): void
    {
        $venue = Venue::factory()->create();
        app()->instance('tenant', $venue);

        $emitenteRef = (string) Str::uuid();
        $certificadoRef = (string) Str::uuid();

        $settings = VenueFiscalSettings::query()->create([
            'razao_social' => 'Bar Fiscal Ltda',
            'nome_fantasia' => 'Bar Fiscal',
            'inscricao_estadual' => '123456789',
            'crt' => 1,
            'regime_pis_cofins' => 'nao_cumulativo',
            'uf' => 'SP',
            'codigo_municipio' => '3550308',
            'municipio' => 'São Paulo',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'complemento' => 'Sala 1',
            'cep' => '01001000',
            'telefone' => '11999999999',
            'serie_nfce' => 1,
            'ultimo_numero_nfce' => 0,
            'venue_id' => (string) Str::uuid(),
            'emitente_referencia' => $emitenteRef,
            'emitente_cadastrado_em' => now(),
            'certificado_referencia' => $certificadoRef,
            'certificado_titular_cnpj' => '11222333000181',
            'certificado_valido_ate' => '2030-01-01',
            'certificado_enviado_em' => now(),
            'csc_id' => '123',
            'csc_configurado_em' => now(),
        ]);

        $cru = DB::connection('operation_default_1')
            ->table('venue_fiscal_settings')
            ->where('id', $settings->id)
            ->first();

        $this->assertNotNull($cru);
        $this->assertSame($venue->id, $cru->venue_id);
        $this->assertSame('Bar Fiscal Ltda', $cru->razao_social);
        $this->assertSame(1, (int) $cru->serie_nfce);
        $this->assertNull($cru->emitente_referencia);
        $this->assertNull($cru->emitente_cadastrado_em);
        $this->assertNull($cru->certificado_referencia);
        $this->assertNull($cru->certificado_titular_cnpj);
        $this->assertNull($cru->certificado_valido_ate);
        $this->assertNull($cru->certificado_enviado_em);
        $this->assertNull($cru->csc_id);
        $this->assertNull($cru->csc_configurado_em);
    }

    public function test_factory_completo_e_sem_emitente(): void
    {
        $completo = VenueFiscalSettings::factory()->completo()->create();
        $this->assertNotNull($completo->emitente_referencia);
        $this->assertNotNull($completo->emitente_cadastrado_em);
        $this->assertSame('SP', $completo->uf);
        $this->assertSame('3550308', $completo->codigo_municipio);
        $this->assertSame(1, $completo->crt);
        $this->assertSame('01001000', $completo->cep);

        $semEmitente = VenueFiscalSettings::factory()->semEmitente()->create();
        $this->assertNull($semEmitente->emitente_referencia);
        $this->assertNull($semEmitente->emitente_cadastrado_em);
        $this->assertSame('Bar Fiscal Ltda', $semEmitente->razao_social);
        $this->assertNotNull($semEmitente->razao_social);
    }

    public function test_relacao_venue_fiscal_settings(): void
    {
        $venue = Venue::factory()->create();
        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);

        $this->assertSame('operation_default_1', $settings->getConnectionName());
        $this->assertNotNull($venue->fresh()->fiscalSettings);
        $this->assertSame($settings->id, $venue->fresh()->fiscalSettings->id);
    }

    public function test_certificado_valido_ate_e_cast_de_data(): void
    {
        $settings = VenueFiscalSettings::factory()->completo()->create();
        $settings->forceFill(['certificado_valido_ate' => '2031-05-10'])->save();

        $this->assertInstanceOf(Carbon::class, $settings->fresh()->certificado_valido_ate);
        $this->assertSame('2031-05-10', $settings->fresh()->certificado_valido_ate->toDateString());
    }
}
