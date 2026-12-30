<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ConsultarSituacaoFiscalNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Situação fiscal ao vivo ("pronto para emitir") (T3.7, D8).
 *
 * Referência do plano: ConsultarSituacaoFiscalNotaFlowsActionTest.
 */
class ConsultarSituacaoFiscalNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_DIGITOS = '11222333000181';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): ConsultarSituacaoFiscalNotaFlowsAction
    {
        return $this->app->make(ConsultarSituacaoFiscalNotaFlowsAction::class);
    }

    private function criarVenue(array $atributos = []): Venue
    {
        return Venue::factory()->create(array_merge([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ], $atributos));
    }

    private function criarVinculoAtivo(Venue $venue): NotaFlowsOrganizacao
    {
        return NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ]);
    }

    private function criarSettings(Venue $venue, bool $comEmitente = true): VenueFiscalSettings
    {
        $factory = $comEmitente
            ? VenueFiscalSettings::factory()->completo()
            : VenueFiscalSettings::factory()->semEmitente();

        return $factory->create(['venue_id' => $venue->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function emitente(array $overrides = []): array
    {
        return array_merge([
            'referencia' => (string) Str::uuid(),
            'cnpj' => self::CNPJ_DIGITOS,
            'razao_social' => 'SENTINELA-RAZAO-SOCIAL',
            'inscricao_estadual' => '123456789',
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => true,
            'series' => [
                ['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 42, 'ativa' => true],
            ],
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function certificadoAtivo(array $overrides = []): array
    {
        return array_merge([
            'referencia' => (string) Str::uuid(),
            'titular' => 'SENTINELA-TITULAR',
            'titular_cnpj' => self::CNPJ_DIGITOS,
            'numero_serie' => 'SENTINELA-NUMERO-SERIE',
            'valido_ate' => now()->addYear()->toDateString(),
            'estado' => 'ativo',
            'testado_em' => null,
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $emitentes
     * @param  list<array<string, mixed>>  $certificados
     */
    private function responderListagens(array $emitentes, array $certificados): void
    {
        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['dados' => $emitentes]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, ['dados' => $certificados]));
    }

    public function test_tudo_configurado_e_pronto(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $emitente = $this->emitente(['referencia' => (string) $settings->emitente_referencia]);
        $certificado = $this->certificadoAtivo();

        $this->responderListagens([
            $this->emitente(['cnpj' => '99.999.999/0001-99']),
            $emitente,
        ], [
            ['referencia' => (string) Str::uuid(), 'titular_cnpj' => self::CNPJ_DIGITOS, 'valido_ate' => '2020-01-01', 'estado' => 'vencido'],
            $certificado,
        ]);

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['pronto']);
        $this->assertFalse($resultado['indisponivel']);
        $this->assertSame(['configurado' => true, 'ativo' => true, 'ambiente' => 'homologacao'], $resultado['emitente']);
        $this->assertSame(['configurada' => true, 'ultima' => 42], $resultado['serie_nfce']);
        $this->assertSame(['configurado' => true], $resultado['csc']);
        $this->assertSame([
            'ativo' => true,
            'titular_cnpj' => self::CNPJ_DIGITOS,
            'valido_ate' => $certificado['valido_ate'],
            'vencido' => false,
            'testado_em' => null,
        ], $resultado['certificado']);
        $this->assertSame([], $resultado['pendencias']);
        $this->assertSame([
            'pronto' => false,
            'pendencias' => ['certificado_nao_testado', 'ambiente_homologacao'],
        ], $resultado['producao']);

        $this->assertSame(
            ['pronto', 'indisponivel', 'emitente', 'serie_nfce', 'csc', 'certificado', 'producao', 'pendencias'],
            array_keys($resultado),
        );

        $texto = (string) json_encode($resultado);
        $this->assertStringNotContainsString('SENTINELA-RAZAO-SOCIAL', $texto);
        $this->assertStringNotContainsString('SENTINELA-TITULAR', $texto);
        $this->assertStringNotContainsString('SENTINELA-NUMERO-SERIE', $texto);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame(['GET', '/v1/emitentes'], [$requisicoes[0]['metodo'], $requisicoes[0]['caminho']]);
        $this->assertSame(['GET', '/v1/certificados'], [$requisicoes[1]['metodo'], $requisicoes[1]['caminho']]);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);
    }

    public function test_cada_pendencia_individual(): void
    {
        // Sem série NFC-e ativa.
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'series' => [['modelo' => 55, 'serie' => 1, 'ativa' => true]],
            ]),
        ], [$this->certificadoAtivo()]);

        $resultado = $this->action()->execute($venue);
        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['serie_nfce'], $resultado['pendencias']);

        // Sem CSC.
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'csc_configurado' => false,
            ]),
        ], [$this->certificadoAtivo()]);

        $resultado = $this->action()->execute($venue);
        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['csc'], $resultado['pendencias']);

        // Sem certificado ativo.
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente(['referencia' => (string) $settings->emitente_referencia]),
        ], []);

        $resultado = $this->action()->execute($venue);
        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['certificado'], $resultado['pendencias']);

        // Sem emitente.
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue, false);
        $this->responderListagens([], [$this->certificadoAtivo()]);

        $resultado = $this->action()->execute($venue);
        $this->assertFalse($resultado['pronto']);
        $this->assertContains('emitente', $resultado['pendencias']);
        $this->assertFalse($resultado['emitente']['configurado']);
    }

    public function test_nao_grava_estado_local(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $antes = (array) DB::connection('operation_default_1')
            ->table('venue_fiscal_settings')
            ->where('venue_id', $venue->id)
            ->first();

        $this->responderListagens([
            $this->emitente(['referencia' => (string) $settings->emitente_referencia]),
        ], [$this->certificadoAtivo()]);

        $this->action()->execute($venue);

        $depois = (array) DB::connection('operation_default_1')
            ->table('venue_fiscal_settings')
            ->where('venue_id', $venue->id)
            ->first();

        $this->assertSame($antes, $depois);
        $this->assertNull($settings->fresh()->certificado_referencia);
        $this->assertNull($settings->fresh()->certificado_valido_ate);
    }

    public function test_indisponivel_nunca_pronto(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        $falhas = [
            new NotaFlowsServidorException('NotaFlows 503 servico_indisponivel: indisponível.', 503, 'servico_indisponivel', 'servico_indisponivel'),
            new NotaFlowsConexaoException('NotaFlows conexao: falha de conexão.', null, 'conexao', 'conexao'),
            new NotaFlowsLimiteException('NotaFlows 429 limite_requisicoes: limite.', 429, 'limite_requisicoes', 'limite_requisicoes', null, [], 1),
            new NotaFlowsAutenticacaoException('NotaFlows 401 nao_autenticado: não autenticado.', 401, 'nao_autenticado', 'nao_autenticado'),
        ];

        foreach ($falhas as $falha) {
            $this->fake->responder('GET', '/v1/emitentes', $falha);

            $resultado = $this->action()->execute($venue);

            $this->assertTrue($resultado['indisponivel']);
            $this->assertFalse($resultado['pronto']);
            $this->assertSame(['indisponivel'], $resultado['pendencias']);
            $this->assertFalse($resultado['emitente']['configurado']);
            $this->assertFalse($resultado['serie_nfce']['configurada']);
            $this->assertFalse($resultado['csc']['configurado']);
            $this->assertFalse($resultado['certificado']['ativo']);
        }
    }

    public function test_vinculo_inoperavel(): void
    {
        $venueSemVinculo = $this->criarVenue();
        $this->criarSettings($venueSemVinculo);

        $resultado = $this->action()->execute($venueSemVinculo);

        $this->assertTrue($resultado['indisponivel'] === false);
        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['vinculo'], $resultado['pendencias']);
        $this->assertSame([], $this->fake->requisicoes());

        $venueSuspenso = $this->criarVenue();
        NotaFlowsOrganizacao::factory()->suspenso()->create(['venue_id' => $venueSuspenso->id]);
        $this->criarSettings($venueSuspenso);

        $resultado = $this->action()->execute($venueSuspenso);

        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['vinculo'], $resultado['pendencias']);
    }

    public function test_certificado_vencido(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente(['referencia' => (string) $settings->emitente_referencia]),
        ], [
            $this->certificadoAtivo(['valido_ate' => now()->subDay()->toDateString()]),
        ]);

        $resultado = $this->action()->execute($venue);

        $this->assertFalse($resultado['pronto']);
        $this->assertTrue($resultado['certificado']['ativo']);
        $this->assertTrue($resultado['certificado']['vencido']);
        $this->assertSame(['certificado_vencido'], $resultado['pendencias']);
    }

    public function test_fase3_ambiente_producao_deixou_de_ser_inesperado(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'producao',
            ]),
        ], [$this->certificadoAtivo()]);

        $resultado = $this->action()->execute($venue);

        $this->assertFalse($resultado['pronto']);
        $this->assertSame('producao', $resultado['emitente']['ambiente']);
        $this->assertSame(['certificado_nao_testado'], $resultado['pendencias']);
        $this->assertNotContains('ambiente_inesperado', $resultado['pendencias']);
    }

    public function test_ambiente_producao_bloqueia(): void
    {
        // Nome legado da fase-3 mantido para rastreabilidade (T10.5): produção
        // deixou de ser `ambiente_inesperado`, mas sem certificado testado o
        // checklist continua bloqueando a emissão no ambiente vigente.
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'producao',
            ]),
        ], [$this->certificadoAtivo(['testado_em' => null])]);

        $resultado = $this->action()->execute($venue);

        $this->assertFalse($resultado['pronto']);
        $this->assertSame('producao', $resultado['emitente']['ambiente']);
        $this->assertSame(['certificado_nao_testado'], $resultado['pendencias']);
        $this->assertNotContains('ambiente_inesperado', $resultado['pendencias']);
        $this->assertFalse($resultado['producao']['pronto']);
    }

    public function test_producao_completa_e_pronta(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $testadoEm = '2026-12-30T10:00:00-03:00';

        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'producao',
            ]),
        ], [$this->certificadoAtivo(['testado_em' => $testadoEm])]);

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['pronto']);
        $this->assertSame([], $resultado['pendencias']);
        $this->assertSame('producao', $resultado['emitente']['ambiente']);
        $this->assertSame($testadoEm, $resultado['certificado']['testado_em']);
        $this->assertSame(['pronto' => true, 'pendencias' => []], $resultado['producao']);
    }

    public function test_producao_sem_testado_em_nao_e_pronto(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'producao',
            ]),
        ], [$this->certificadoAtivo(['testado_em' => null])]);

        $resultado = $this->action()->execute($venue);

        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['certificado_nao_testado'], $resultado['pendencias']);
        $this->assertNull($resultado['certificado']['testado_em']);
        $this->assertSame(
            ['pronto' => false, 'pendencias' => ['certificado_nao_testado']],
            $resultado['producao'],
        );
    }

    public function test_homologacao_pronta_mas_producao_pendente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'homologacao',
            ]),
        ], [$this->certificadoAtivo(['testado_em' => null])]);

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['pronto']);
        $this->assertSame([], $resultado['pendencias']);
        $this->assertSame(
            ['pronto' => false, 'pendencias' => ['certificado_nao_testado', 'ambiente_homologacao']],
            $resultado['producao'],
        );
    }

    public function test_ambiente_desconhecido_inesperado(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'staging',
            ]),
        ], [$this->certificadoAtivo(['testado_em' => '2026-12-30T10:00:00-03:00'])]);

        $resultado = $this->action()->execute($venue);

        $this->assertFalse($resultado['pronto']);
        $this->assertSame(['ambiente_inesperado'], $resultado['pendencias']);
        $this->assertFalse($resultado['producao']['pronto']);
        $this->assertNotEmpty($resultado['producao']['pendencias']);
    }

    public function test_indisponivel_nunca_pronto_producao(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['indisponivel']);
        $this->assertFalse($resultado['pronto']);
        $this->assertNull($resultado['certificado']['testado_em']);
        $this->assertSame(['pronto' => false, 'pendencias' => ['indisponivel']], $resultado['producao']);
    }

    public function test_testado_em_do_certificado_do_cnpj_do_venue(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->responderListagens([
            $this->emitente([
                'referencia' => (string) $settings->emitente_referencia,
                'ambiente' => 'producao',
            ]),
        ], [
            $this->certificadoAtivo([
                'titular_cnpj' => '99.999.999/0001-99',
                'testado_em' => '2026-01-01T00:00:00-03:00',
            ]),
            $this->certificadoAtivo([
                'titular_cnpj' => self::CNPJ_DIGITOS,
                'testado_em' => '2026-12-30T10:00:00-03:00',
            ]),
        ]);

        $resultado = $this->action()->execute($venue);

        $this->assertSame('2026-12-30T10:00:00-03:00', $resultado['certificado']['testado_em']);
        $this->assertTrue($resultado['pronto']);
        $this->assertTrue($resultado['producao']['pronto']);
    }

    public function test_localiza_por_cnpj_quando_referencia_local_ausente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue, false);
        $this->responderListagens([
            $this->emitente(['cnpj' => '99.999.999/0001-99']),
            $this->emitente(['cnpj' => '11.222.333/0001-81']),
        ], [$this->certificadoAtivo()]);

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['emitente']['configurado']);
        $this->assertTrue($resultado['pronto']);
        $this->assertSame([], $resultado['pendencias']);
    }
}
