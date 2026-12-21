<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Validação dos dados fiscais locais (T3.3, D1, D9).
 *
 * Referência do plano: UpdateVenueFiscalSettingsRequestTest.
 */
class UpdateVenueFiscalSettingsRequestTest extends TestCase
{
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function ownerComModuloFiscal(array $atributos = []): array
    {
        $venue = Venue::factory()->create(array_merge([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ], $atributos));

        $user = $this->loginAs(UserRole::Owner, $venue);

        CorporationModule::factory()->create([
            'corporation_id' => $venue->corporation_id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);
        VenueModule::factory()->create([
            'venue_id' => $venue->id,
            'module_code' => ModuleCode::FiscalNote->value,
            'status' => ModuleStatus::Active,
        ]);

        Cache::flush();

        return [$venue, $user];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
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
        ], $overrides);
    }

    public function test_payload_valido_passa(): void
    {
        [$venue] = $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();

        $this->assertSame('Bar Fiscal Ltda', $settings->razao_social);
        $this->assertSame('Bar Fiscal', $settings->nome_fantasia);
        $this->assertSame('123456789', $settings->inscricao_estadual);
        $this->assertSame(1, $settings->crt);
        $this->assertSame('SP', $settings->uf);
        $this->assertSame('3550308', $settings->codigo_municipio);
        $this->assertSame('São Paulo', $settings->municipio);
        $this->assertSame('Rua A', $settings->logradouro);
        $this->assertSame('100', $settings->numero);
        $this->assertSame('Centro', $settings->bairro);
        $this->assertSame('01001000', $settings->cep);
        $this->assertSame('11999999999', $settings->telefone);
        $this->assertSame(1, $settings->serie_nfce);
        $this->assertSame(0, $settings->ultimo_numero_nfce);
    }

    public function test_ie_aceita_isento_e_digitos(): void
    {
        [$venue] = $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload(['inscricao_estadual' => 'ISENTO']))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            'ISENTO',
            VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->value('inscricao_estadual'),
        );

        $this->put(route('settings.fiscal.update'), $this->payload(['inscricao_estadual' => '123456789']))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            '123456789',
            VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->value('inscricao_estadual'),
        );

        $this->put(route('settings.fiscal.update'), $this->payload(['inscricao_estadual' => 'NAO-VALIDO!']))
            ->assertSessionHasErrors('inscricao_estadual');
    }

    public function test_cep_com_mascara_e_normalizado(): void
    {
        [$venue] = $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload(['cep' => '12.345-678']))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            '12345678',
            VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->value('cep'),
        );
    }

    public function test_uf_invalida(): void
    {
        $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload(['uf' => 'XX']))
            ->assertSessionHasErrors('uf');
    }

    public function test_venue_id_do_request_e_ignorado(): void
    {
        [$venue] = $this->ownerComModuloFiscal();
        $outroVenue = Venue::factory()->create();

        $this->put(route('settings.fiscal.update'), $this->payload([
            'venue_id' => $outroVenue->id,
            'emitente_referencia' => (string) Str::uuid(),
        ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('venue_fiscal_settings', [
            'venue_id' => $venue->id,
            'razao_social' => 'Bar Fiscal Ltda',
        ]);
        $this->assertDatabaseMissing('venue_fiscal_settings', ['venue_id' => $outroVenue->id]);

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertNull($settings->emitente_referencia);
    }

    public function test_municipio_incompativel_com_uf(): void
    {
        $this->ownerComModuloFiscal();

        // 3550308 é São Paulo/SP; RJ tem código IBGE 33.
        $this->put(route('settings.fiscal.update'), $this->payload([
            'uf' => 'RJ',
            'codigo_municipio' => '3550308',
        ]))->assertSessionHasErrors('codigo_municipio');

        $this->put(route('settings.fiscal.update'), $this->payload([
            'uf' => 'RJ',
            'codigo_municipio' => '3304557',
            'municipio' => 'Rio de Janeiro',
        ]))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_regime_pis_cofins_exigido_no_crt_3(): void
    {
        $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload([
            'crt' => 3,
            'regime_pis_cofins' => null,
        ]))->assertSessionHasErrors('regime_pis_cofins');

        $this->put(route('settings.fiscal.update'), $this->payload([
            'crt' => 3,
            'regime_pis_cofins' => 'nao_cumulativo',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->put(route('settings.fiscal.update'), $this->payload([
            'crt' => 2,
        ]))->assertSessionHasErrors('crt');
    }

    public function test_limites_de_serie_e_campos_obrigatorios(): void
    {
        $this->ownerComModuloFiscal();

        $this->put(route('settings.fiscal.update'), $this->payload(['serie_nfce' => 890]))
            ->assertSessionHasErrors('serie_nfce');

        $this->put(route('settings.fiscal.update'), $this->payload(['ultimo_numero_nfce' => 1000000000]))
            ->assertSessionHasErrors('ultimo_numero_nfce');

        $this->put(route('settings.fiscal.update'), $this->payload(['razao_social' => '']))
            ->assertSessionHasErrors('razao_social');

        $this->put(route('settings.fiscal.update'), $this->payload(['codigo_municipio' => '35503']))
            ->assertSessionHasErrors('codigo_municipio');
    }
}
