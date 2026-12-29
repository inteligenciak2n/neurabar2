<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\GatilhoEmissao;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Settings\VenueFiscalSettings;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Configuração dos gatilhos de NFC-e por canal (T5.6, D8, D13).
 *
 * Referência do plano: GatilhosNfceTest.
 */
class GatilhosNfceTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_put_gatilhos_grava_e_audita(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->put(route('settings.fiscal.gatilhos'), [
            'nfce_gatilho_salao' => 'automatico',
            'nfce_gatilho_delivery' => 'manual',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(GatilhoEmissao::Automatico, $settings->nfce_gatilho_salao);
        $this->assertSame(GatilhoEmissao::Manual, $settings->nfce_gatilho_delivery);

        $audit = AuditLog::query()->where('action', 'notaflows.nfce.gatilhos_atualizados')->first();
        $this->assertNotNull($audit);
        $this->assertSame([
            'nfce_gatilho_salao' => 'automatico',
            'nfce_gatilho_delivery' => 'manual',
        ], $audit->after);
    }

    public function test_somente_owner_e_gerente(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Attendant);
        $payload = ['nfce_gatilho_salao' => 'automatico', 'nfce_gatilho_delivery' => 'automatico'];

        $this->put(route('settings.fiscal.gatilhos'), $payload)->assertForbidden();
        $this->assertSame(GatilhoEmissao::Manual, VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail()->nfce_gatilho_salao);

        $venueSecao = $this->criarVenueComFiscal(UserRole::SectionManager);
        $this->put(route('settings.fiscal.gatilhos'), $payload)->assertForbidden();
        $this->assertSame(GatilhoEmissao::Manual, VenueFiscalSettings::query()->where('venue_id', $venueSecao->id)->firstOrFail()->nfce_gatilho_salao);

        $venueGerente = $this->criarVenueComFiscal(UserRole::GeneralManager);
        $this->put(route('settings.fiscal.gatilhos'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(GatilhoEmissao::Automatico, VenueFiscalSettings::query()->where('venue_id', $venueGerente->id)->firstOrFail()->nfce_gatilho_salao);
    }

    public function test_update_fiscal_da_fase_3_preserva_gatilhos(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->put(route('settings.fiscal.gatilhos'), [
            'nfce_gatilho_salao' => 'automatico',
            'nfce_gatilho_delivery' => 'automatico',
        ])->assertSessionHasNoErrors();

        $this->put(route('settings.fiscal.update'), [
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
        ])->assertSessionHasNoErrors();

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(GatilhoEmissao::Automatico, $settings->nfce_gatilho_salao);
        $this->assertSame(GatilhoEmissao::Automatico, $settings->nfce_gatilho_delivery);
    }
}
