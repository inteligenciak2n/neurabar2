<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlowsMensagensFiscais;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Rotas HTTP de ativação de produção do Settings fiscal (T10.6, D4/D6).
 *
 * Referência do plano: VenueFiscalAtivacaoControllerTest.
 */
class VenueFiscalAtivacaoControllerTest extends TestCase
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

    private function responderSituacao(
        Venue $venue,
        string $ambiente = 'homologacao',
        ?string $testadoEm = self::TESTADO_EM,
    ): void {
        $settings = $this->settings($venue);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->emitente_referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'ambiente' => $ambiente,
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
                'testado_em' => $testadoEm,
            ]],
        ]));
    }

    private function responderTesteOk(Venue $venue): void
    {
        $settings = $this->settings($venue);

        $this->fake->responder('POST', '/v1/certificados/'.$settings->certificado_referencia.'/testar', new NotaFlowsResposta(200, [
            'dados' => [
                'disponivel' => true,
                'codigo_status' => 100,
                'testado_em' => self::TESTADO_EM,
            ],
        ]));
    }

    private function responderPatchOk(Venue $venue, string $ambiente): void
    {
        $settings = $this->settings($venue);

        $this->fake->responder('PATCH', '/v1/emitentes/'.$settings->emitente_referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $settings->emitente_referencia,
                'ambiente' => $ambiente,
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [],
            ],
        ]));
    }

    public function test_owner_testa_certificado(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $this->responderTesteOk($venue);

        $this->post(route('settings.fiscal.certificado.testar'))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Fiscal certificate tested.');

        $this->assertTrue(AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->exists());

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame(
            '/v1/certificados/'.$this->settings($venue)->certificado_referencia.'/testar',
            $requisicoes[0]['caminho'],
        );
        $this->assertSame([], $requisicoes[0]['corpo']);
        $this->assertNull($requisicoes[0]['chaveIdempotencia']);
    }

    public function test_general_manager_alterna_ambiente(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::GeneralManager);
        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatchOk($venue, 'producao');

        $this->put(route('settings.fiscal.ambiente'), [
            'ambiente' => 'producao',
            'confirmar' => true,
        ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Fiscal environment updated.')
            ->assertSessionHas('ambiente_aviso', [
                'gatilhos_automaticos' => false,
                'notas_nao_enviadas' => 0,
            ]);

        $this->assertSame([
            'gatilhos_automaticos' => false,
            'notas_nao_enviadas' => 0,
        ], session('inertia.flash_data.ambiente_aviso'));

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->firstOrFail();
        $this->assertSame(auth()->id(), (string) $auditoria->actor_id);
        $this->assertEquals(['ambiente' => 'homologacao'], $auditoria->before);
        $this->assertEquals(['ambiente' => 'producao', 'confirmado' => true], $auditoria->after);

        $patches = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'PATCH',
        ));
        $this->assertCount(1, $patches);
        $this->assertSame(['ambiente' => 'producao'], $patches[0]['corpo']);
    }

    public function test_volta_para_homologacao(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $this->responderSituacao($venue, 'producao', testadoEm: null);
        $this->responderPatchOk($venue, 'homologacao');

        $this->put(route('settings.fiscal.ambiente'), ['ambiente' => 'homologacao'])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Fiscal environment updated.')
            ->assertSessionMissing('ambiente_aviso');

        $patches = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'PATCH',
        ));
        $this->assertCount(1, $patches);
        $this->assertSame(['ambiente' => 'homologacao'], $patches[0]['corpo']);
    }

    public function test_producao_recusada_mostra_erro_de_checklist(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $this->responderSituacao($venue, 'homologacao', testadoEm: null);

        $this->put(route('settings.fiscal.ambiente'), [
            'ambiente' => 'producao',
            'confirmar' => true,
        ])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'fiscal' => NotaFlowsMensagensFiscais::paraCodigo('producao_checklist_incompleto'),
            ]);

        $patches = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'PATCH',
        ));
        $this->assertSame([], $patches);
    }

    public function test_papeis_sem_permissao_recebem_403(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::SectionManager);

        // Ruído: um owner de outro venue não deve conceder acesso ao papel restrito.
        $outroVenue = Venue::factory()->create(['tax_id' => '99.999.999/0001-99', 'active' => true]);
        $this->loginAs(UserRole::Owner, $outroVenue);
        $this->loginAs(UserRole::SectionManager, $venue);

        $this->post(route('settings.fiscal.certificado.testar'))->assertStatus(403);
        $this->put(route('settings.fiscal.ambiente'), [
            'ambiente' => 'producao',
            'confirmar' => true,
        ])->assertStatus(403);

        $this->assertSame([], $this->fake->requisicoes());
    }

    /**
     * @return array<string, array{0: UserRole}>
     */
    public static function papeisRestritosProvider(): array
    {
        return [
            'section_manager' => [UserRole::SectionManager],
            'attendant' => [UserRole::Attendant],
        ];
    }

    #[DataProvider('papeisRestritosProvider')]
    public function test_papeis_restritos_recebem_403(UserRole $papel): void
    {
        $venue = $this->criarVenueComFiscal($papel);

        $this->post(route('settings.fiscal.certificado.testar'))->assertStatus(403);
        $this->put(route('settings.fiscal.ambiente'), [
            'ambiente' => 'producao',
            'confirmar' => true,
        ])->assertStatus(403);

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_modulo_desativado_bloqueia(): void
    {
        $this->criarVenueComFiscal(UserRole::Owner, moduloAtivo: false);

        $this->post(route('settings.fiscal.certificado.testar'))->assertStatus(403);
        $this->put(route('settings.fiscal.ambiente'), [
            'ambiente' => 'producao',
            'confirmar' => true,
        ])->assertStatus(403);

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_ambiente_invalido(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);

        $this->put(route('settings.fiscal.ambiente'), ['ambiente' => 'foo'])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'ambiente' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_invalido'),
            ]);

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_producao_sem_confirmar(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);

        $this->put(route('settings.fiscal.ambiente'), ['ambiente' => 'producao'])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'confirmar' => NotaFlowsMensagensFiscais::paraCodigo('ambiente_confirmacao_ausente'),
            ]);

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_testar_503_mostra_mensagem_com_retry(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $settings = $this->settings($venue);

        $this->fake->responder(
            'POST',
            '/v1/certificados/'.$settings->certificado_referencia.'/testar',
            new NotaFlowsServidorException(
                'NotaFlows 503 sefaz_indisponivel.',
                503,
                'sefaz_indisponivel',
                'sefaz_indisponivel',
            ),
        );

        $mensagem = NotaFlowsMensagensFiscais::paraCodigo('sefaz_indisponivel');

        $this->post(route('settings.fiscal.certificado.testar'))
            ->assertRedirect()
            ->assertSessionHasErrors(['fiscal' => $mensagem]);

        $this->assertStringContainsStringIgnoringCase('try again', $mensagem);
        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->exists());
    }

    public function test_throttle_testar(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner, settingsOverrides: [
            'certificado_referencia' => null,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('settings.fiscal.certificado.testar'))->assertRedirect();
        }

        $this->post(route('settings.fiscal.certificado.testar'))->assertStatus(429);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_edit_expoe_situacao_com_testado_em_e_producao(): void
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $this->responderSituacao($venue, 'producao', testadoEm: self::TESTADO_EM);

        $this->get(route('settings.fiscal.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Fiscal')
                ->where('situacao.certificado.testado_em', self::TESTADO_EM)
                ->where('situacao.producao.pronto', true)
                ->where('situacao.producao.pendencias', [])
                ->where('situacao.emitente.ambiente', 'producao')
                ->where('situacao.pronto', true));
    }
}
