<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\GatilhoEmissao;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Smoke de ativação de produção em homologação (T10.9, D11).
 *
 * Referência do plano: NotaFlowsSmokeAtivacaoCommandTest.
 */
class NotaFlowsSmokeAtivacaoCommandTest extends TestCase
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

    private function responderPatch(Venue $venue, string $ambiente): void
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

    /**
     * @return list<array{principal: string, metodo: string, caminho: string, corpo: array<string, mixed>, chaveIdempotencia: ?string, consulta: array<string, mixed>, multipart: bool}>
     */
    private function patches(): array
    {
        return array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'PATCH',
        ));
    }

    public function test_recusa_producao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->app->detectEnvironment(fn () => 'production');

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--testar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ambiente_proibido', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_ida_volta_exige_confirmacao(): void
    {
        $venue = $this->criarVenueComFiscal();

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--ida-volta' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('confirmacao_ausente', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_recusa_com_gatilho_automatico(): void
    {
        $venue = $this->criarVenueComFiscal();
        $settings = $this->settings($venue);
        $settings->forceFill(['nfce_gatilho_delivery' => GatilhoEmissao::Automatico])->save();

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--ida-volta' => true,
            '--confirmo-chave-global-desligada' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('gatilho_automatico_ativo', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_recusa_com_notas_pendentes_de_envio(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        FiscalNote::factory()->create([
            'venue_id' => $venue->id,
            'attendance_id' => $atendimento->id,
            'tentativa' => 1,
            'chave_idempotencia' => $venue->id.':'.$atendimento->id.':1',
            'estado' => FiscalNoteEstado::Aguardando,
        ]);

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--ida-volta' => true,
            '--confirmo-chave-global-desligada' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('notas_pendentes_de_envio', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_falha_na_volta_sinaliza(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao');
        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'producao');
        $this->responderSituacao($venue, 'producao');
        $this->responderSituacao($venue, 'producao');

        $settings = $this->settings($venue);
        $this->fake->responder('PATCH', '/v1/emitentes/'.$settings->emitente_referencia, new NotaFlowsServidorException(
            'NotaFlows 503 sefaz_indisponivel.',
            503,
            'sefaz_indisponivel',
            'sefaz_indisponivel',
        ));

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--ida-volta' => true,
            '--confirmo-chave-global-desligada' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(2, $exit, $saida);
        $this->assertStringContainsString('restauracao_falhou', $saida);
        $this->assertStringContainsString('homologacao', $saida);
        $this->assertCount(2, $this->patches());
    }

    public function test_fluxo_completo_com_fake(): void
    {
        $venue = $this->criarVenueComFiscal();
        $settings = $this->settings($venue);

        $this->fake->responder(
            'POST',
            '/v1/certificados/'.$settings->certificado_referencia.'/testar',
            new NotaFlowsResposta(200, [
                'dados' => [
                    'disponivel' => true,
                    'codigo_status' => 100,
                    'testado_em' => self::TESTADO_EM,
                ],
            ]),
        );

        $this->responderSituacao($venue, 'homologacao');
        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'producao');
        $this->responderSituacao($venue, 'producao');
        $this->responderSituacao($venue, 'producao');
        $this->responderPatch($venue, 'homologacao');
        $this->responderSituacao($venue, 'homologacao');

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--testar' => true,
            '--ida-volta' => true,
            '--confirmo-chave-global-desligada' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringContainsString('testado_em: '.self::TESTADO_EM, $saida);
        $this->assertStringContainsString('ambiente_anterior: homologacao', $saida);
        $this->assertStringContainsString('ambiente: producao', $saida);
        $this->assertStringContainsString('ambiente_final: homologacao', $saida);
        $this->assertStringNotContainsString('SEGREDO-VINCULO-XYZ', $saida);
        $this->assertStringNotContainsString($settings->emitente_referencia, $saida);
        $this->assertStringNotContainsString($settings->certificado_referencia, $saida);

        $patches = $this->patches();
        $this->assertCount(2, $patches);
        $this->assertSame(['ambiente' => 'producao'], $patches[0]['corpo']);
        $this->assertSame(['ambiente' => 'homologacao'], $patches[1]['corpo']);

        $posts = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(1, $posts);
        $this->assertSame([], $posts[0]['corpo']);
        $this->assertNull($posts[0]['chaveIdempotencia']);
    }

    public function test_restaura_homologacao_apos_excecao_na_ida(): void
    {
        $venue = $this->criarVenueComFiscal();
        $settings = $this->settings($venue);

        // Leitura inicial do comando e leitura da Action: situação em homologação.
        $this->responderSituacao($venue, 'homologacao');
        // Ida: situação em homologação; o PATCH responde com ambiente divergente e a Action lança após o PATCH.
        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'homologacao');

        // Finally: lê a situação (agora produção), faz PATCH de volta e confirma por GET.
        $this->responderSituacao($venue, 'producao');
        $this->responderPatch($venue, 'homologacao');
        $this->responderSituacao($venue, 'homologacao');

        $exit = Artisan::call('notaflows:smoke-ativacao', [
            'venue' => $venue->id,
            '--ida-volta' => true,
            '--confirmo-chave-global-desligada' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit, $saida);
        $this->assertStringContainsString('ida: falhou(resposta_invalida)', $saida);
        $this->assertStringContainsString('ambiente_final: homologacao', $saida);

        $patches = $this->patches();
        $this->assertCount(2, $patches);
        $this->assertSame(['ambiente' => 'producao'], $patches[0]['corpo']);
        $this->assertSame(['ambiente' => 'homologacao'], $patches[1]['corpo']);
    }
}
