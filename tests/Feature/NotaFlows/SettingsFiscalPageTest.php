<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Página Settings/Fiscal com os props de ativação de produção (T10.7).
 *
 * Referência do plano: SettingsFiscalPageTest.
 */
class SettingsFiscalPageTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const CNPJ_DIGITOS = '11222333000181';

    private const TESTADO_EM = '2026-12-30T12:00:00-03:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function settings(Venue $venue): VenueFiscalSettings
    {
        return VenueFiscalSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->firstOrFail();
    }

    public function test_pagina_renderiza_props_de_ativacao(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $settings = $this->settings($venue);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->emitente_referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'ambiente' => 'producao',
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true]],
            ]],
        ]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->certificado_referencia,
                'titular_cnpj' => self::CNPJ_DIGITOS,
                'valido_ate' => now()->addYear()->toDateString(),
                'estado' => 'ativo',
                'testado_em' => self::TESTADO_EM,
            ]],
        ]));

        $this->get(route('settings.fiscal.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Fiscal')
                ->where('situacao.certificado.testado_em', self::TESTADO_EM)
                ->where('situacao.producao.pronto', true)
                ->where('situacao.producao.pendencias', [])
                ->where('situacao.emitente.ambiente', 'producao'));
    }

    public function test_indisponivel_desabilita_acoes(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        $this->get(route('settings.fiscal.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Fiscal')
                ->where('situacao.indisponivel', true)
                ->where('situacao.producao.pronto', false)
                ->where('situacao.producao.pendencias', ['indisponivel']));

        $vue = (string) file_get_contents(resource_path('js/Pages/Settings/Fiscal.vue'));

        $this->assertStringContainsString('situacaoIndisponivel', $vue);
        $this->assertStringContainsString(':disabled="!podeTestarCertificado"', $vue);
        $this->assertStringContainsString(':disabled="!podeAlternarParaProducao || !confirmarProducao"', $vue);
        $this->assertStringContainsString(':disabled="!podeVoltarHomologacao"', $vue);
        $this->assertStringContainsString('situacao?.indisponivel === true', $vue);
    }
}
