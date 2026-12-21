<?php

namespace Tests\Feature\NotaFlows;

use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Smoke manual das premissas fiscais com driver real + Http::fake (T3.9, D14).
 *
 * Referência do plano: NotaFlowsSmokeFiscalCommandTest.
 */
class NotaFlowsSmokeFiscalCommandTest extends TestCase
{
    use RefreshAllDatabases;

    private const BASE_URL = 'https://api.nota-flows.com';

    private const CNPJ_DIGITOS = '11222333000181';

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    /**
     * @var list<string>
     */
    private array $envNomes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => self::BASE_URL,
            'notaflows.token_url' => self::BASE_URL.'/oauth/token',
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-revendedor-smoke',
            'notaflows.client_secret' => 'segredo-revendedor-smoke',
            'notaflows.oauth_scope' => null,
            'notaflows.timeout_segundos' => 30,
            'notaflows.connect_timeout_segundos' => 5,
            'notaflows.retry_tentativas' => 1,
            'notaflows.retry_base_ms' => 1,
            'notaflows.retry_max_ms' => 1,
            'notaflows.token_margem_segundos' => 60,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $arquivo) {
            if (is_file($arquivo)) {
                @unlink($arquivo);
            }
        }

        foreach ($this->envNomes as $nome) {
            putenv($nome);
            unset($_ENV[$nome], $_SERVER[$nome]);
        }

        parent::tearDown();
    }

    private function definirEnv(string $valor): string
    {
        $nome = 'SMOKE_FISCAL_'.strtoupper(Str::random(8));
        putenv($nome.'='.$valor);
        $_ENV[$nome] = $valor;
        $_SERVER[$nome] = $valor;
        $this->envNomes[] = $nome;

        return $nome;
    }

    private function criarArquivoTemporario(string $conteudo): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'smoke_fiscal_');
        file_put_contents($caminho, $conteudo);
        $this->tempFiles[] = $caminho;

        return $caminho;
    }

    private function criarVenueComVinculo(): Venue
    {
        $venue = Venue::factory()->create([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);

        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-SMOKE-XYZ',
        ]);

        VenueFiscalSettings::factory()->semEmitente()->create(['venue_id' => $venue->id]);

        return $venue;
    }

    /**
     * @return array{venue: Venue, emitente_ref: string, certificado_ref: string, pfx: string, senha_env: string, senha: string, csc_env: string, csc: string, contadores: array<string, int>}
     */
    private function prepararFluxoCompleto(): array
    {
        $venue = $this->criarVenueComVinculo();
        $emitenteRef = (string) Str::uuid();
        $certificadoRef = (string) Str::uuid();
        $validoAte = now()->addYear()->toDateString();

        $pfx = 'PFXSENTINELA-SMOKE';
        $senha = 'SenhaSentinela!';
        $csc = 'CSCSENTINELA';
        $pfxPath = $this->criarArquivoTemporario($pfx);
        $senhaEnv = $this->definirEnv($senha);
        $cscEnv = $this->definirEnv($csc);

        $contadores = (object) [
            'token' => 0,
            'get_emitentes' => 0,
            'get_certificados' => 0,
            'post_emitentes' => 0,
            'post_certificados' => 0,
            'put_csc' => 0,
        ];

        $emitentePayload = fn (bool $cscConfigurado): array => [
            'referencia' => $emitenteRef,
            'cnpj' => self::CNPJ_DIGITOS,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => $cscConfigurado,
            'series' => [['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true]],
        ];

        Http::fake(function (Request $request) use (
            $contadores,
            $venue,
            $emitenteRef,
            $certificadoRef,
            $validoAte,
            $emitentePayload,
        ) {
            $url = $request->url();
            $metodo = $request->method();

            if ($url === self::BASE_URL.'/oauth/token') {
                $contadores->token++;

                return Http::response([
                    'access_token' => 'token-delegado-smoke',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            if ($url === self::BASE_URL.'/api/v1/emitentes' && $metodo === 'GET') {
                $contadores->get_emitentes++;

                if ($contadores->get_emitentes === 1) {
                    return Http::response(['dados' => []], 200);
                }

                return Http::response(['dados' => [$emitentePayload($contadores->get_emitentes >= 3)]], 200);
            }

            if ($url === self::BASE_URL.'/api/v1/emitentes' && $metodo === 'POST') {
                $contadores->post_emitentes++;
                $chave = $request->header('Idempotency-Key')[0] ?? '';
                $this->assertMatchesRegularExpression('/^neurabar:emit:'.preg_quote($venue->id, '/').':[0-9a-f]{12}$/', $chave);

                return Http::response($emitentePayload(false), 201);
            }

            if ($url === self::BASE_URL.'/api/v1/emitentes/'.$emitenteRef.'/csc' && $metodo === 'PUT') {
                $contadores->put_csc++;
                $this->assertFalse($request->hasHeader('Idempotency-Key'));

                return Http::response('', 204);
            }

            if ($url === self::BASE_URL.'/api/v1/certificados' && $metodo === 'GET') {
                $contadores->get_certificados++;

                if ($contadores->get_certificados === 1) {
                    return Http::response(['dados' => []], 200);
                }

                return Http::response(['dados' => [[
                    'referencia' => $certificadoRef,
                    'titular_cnpj' => self::CNPJ_DIGITOS,
                    'valido_ate' => $validoAte,
                    'estado' => 'ativo',
                ]]], 200);
            }

            if ($url === self::BASE_URL.'/api/v1/certificados' && $metodo === 'POST') {
                $contadores->post_certificados++;
                $chave = $request->header('Idempotency-Key')[0] ?? '';
                $this->assertMatchesRegularExpression('/^neurabar:cert:'.preg_quote($venue->id, '/').':[0-9a-f]{32}$/', $chave);
                $this->assertStringStartsWith('multipart/form-data', $request->header('Content-Type')[0] ?? '');

                return Http::response(['dados' => [
                    'referencia' => $certificadoRef,
                    'titular_cnpj' => self::CNPJ_DIGITOS,
                    'valido_ate' => $validoAte,
                    'estado' => 'ativo',
                ]], 201);
            }

            $this->fail('URL inesperada: '.$metodo.' '.$url);
        });

        return [
            'venue' => $venue,
            'emitente_ref' => $emitenteRef,
            'certificado_ref' => $certificadoRef,
            'pfx' => $pfxPath,
            'senha_env' => $senhaEnv,
            'senha' => $senha,
            'csc_env' => $cscEnv,
            'csc' => $csc,
            'contadores' => $contadores,
        ];
    }

    public function test_fluxo_completo_com_fake_de_driver_real_mockado(): void
    {
        $cenario = $this->prepararFluxoCompleto();

        $exit = Artisan::call('notaflows:smoke-fiscal', [
            'venue' => $cenario['venue']->id,
            '--pfx' => $cenario['pfx'],
            '--senha-env' => $cenario['senha_env'],
            '--csc-id' => '123456',
            '--csc-env' => $cenario['csc_env'],
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertMatchesRegularExpression(
            '/situacao_inicial: ok ja_configurado: nao replay: nao\s+emitente: ok ja_configurado: nao replay: nao referencia: [0-9a-f]{8}\s+emitente_repeticao: ok ja_configurado: sim replay: sim\s+certificado: ok ja_configurado: nao replay: nao\s+csc: ok ja_configurado: nao replay: nao\s+situacao_final: ok ja_configurado: nao replay: nao\s+pronto: sim\s*$/',
            $saida,
        );

        $this->assertStringContainsString(substr($cenario['emitente_ref'], 0, 8), $saida);
        $this->assertStringNotContainsString($cenario['emitente_ref'], $saida);

        $contadores = $cenario['contadores'];
        $this->assertSame(1, $contadores->post_emitentes);
        $this->assertSame(3, $contadores->get_emitentes);
        $this->assertSame(1, $contadores->post_certificados);
        $this->assertSame(2, $contadores->get_certificados);
        $this->assertSame(1, $contadores->put_csc);
        $this->assertGreaterThanOrEqual(1, $contadores->token);

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $cenario['venue']->id)->firstOrFail();
        $this->assertSame($cenario['emitente_ref'], $settings->emitente_referencia);
        $this->assertSame($cenario['certificado_ref'], $settings->certificado_referencia);
        $this->assertSame('123456', $settings->csc_id);
    }

    public function test_saida_nao_vaza_segredos(): void
    {
        $cenario = $this->prepararFluxoCompleto();

        $exit = Artisan::call('notaflows:smoke-fiscal', [
            'venue' => $cenario['venue']->id,
            '--pfx' => $cenario['pfx'],
            '--senha-env' => $cenario['senha_env'],
            '--csc-id' => '123456',
            '--csc-env' => $cenario['csc_env'],
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);

        foreach ([
            'PFXSENTINELA-SMOKE',
            'SenhaSentinela!',
            'CSCSENTINELA',
            'SEGREDO-VINCULO-SMOKE-XYZ',
            'token-delegado-smoke',
            $cenario['certificado_ref'],
        ] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $saida);
        }
    }

    public function test_venue_invalido(): void
    {
        Http::fake();

        $exitInvalido = Artisan::call('notaflows:smoke-fiscal', ['venue' => 'nao-e-uuid']);
        $saidaInvalido = Artisan::output();

        $this->assertSame(1, $exitInvalido);
        $this->assertStringContainsString('venue_invalido', $saidaInvalido);

        $exitInexistente = Artisan::call('notaflows:smoke-fiscal', ['venue' => (string) Str::uuid()]);
        $saidaInexistente = Artisan::output();

        $this->assertSame(1, $exitInexistente);
        $this->assertStringContainsString('venue_invalido', $saidaInexistente);

        Http::assertNothingSent();
    }

    public function test_recusa_producao(): void
    {
        Http::fake();
        $this->app->detectEnvironment(fn () => 'production');

        $exit = Artisan::call('notaflows:smoke-fiscal', ['venue' => (string) Str::uuid()]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ambiente_proibido', $saida);
        Http::assertNothingSent();
    }

    public function test_pfx_sem_senha_falha_local(): void
    {
        Http::fake();
        $venue = $this->criarVenueComVinculo();
        $pfxPath = $this->criarArquivoTemporario('PFX');

        $senhaEnvVazia = 'SMOKE_FISCAL_VAZIA_'.strtoupper(Str::random(6));
        $this->envNomes[] = $senhaEnvVazia;
        putenv($senhaEnvVazia);
        unset($_ENV[$senhaEnvVazia], $_SERVER[$senhaEnvVazia]);

        $exit = Artisan::call('notaflows:smoke-fiscal', [
            'venue' => $venue->id,
            '--pfx' => $pfxPath,
            '--senha-env' => $senhaEnvVazia,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('certificado_entrada_invalida', $saida);

        $exitIlegivel = Artisan::call('notaflows:smoke-fiscal', [
            'venue' => $venue->id,
            '--pfx' => '/caminho/que/nao/existe.pfx',
            '--senha-env' => $senhaEnvVazia,
        ]);
        $saidaIlegivel = Artisan::output();

        $this->assertSame(1, $exitIlegivel);
        $this->assertStringContainsString('certificado_entrada_invalida', $saidaIlegivel);

        Http::assertNothingSent();
    }

    public function test_venue_sem_vinculo_ativo_e_recusado(): void
    {
        Http::fake();

        $venueSemVinculo = Venue::factory()->create(['tax_id' => '11.222.333/0001-81', 'active' => true]);
        VenueFiscalSettings::factory()->semEmitente()->create(['venue_id' => $venueSemVinculo->id]);

        $exit = Artisan::call('notaflows:smoke-fiscal', ['venue' => $venueSemVinculo->id]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('vinculo_inexistente', $saida);

        $venueSuspenso = Venue::factory()->create(['tax_id' => '11.222.333/0001-81', 'active' => true]);
        NotaFlowsOrganizacao::factory()->suspenso()->create(['venue_id' => $venueSuspenso->id]);
        VenueFiscalSettings::factory()->semEmitente()->create(['venue_id' => $venueSuspenso->id]);

        $exitSuspenso = Artisan::call('notaflows:smoke-fiscal', ['venue' => $venueSuspenso->id]);
        $saidaSuspenso = Artisan::output();

        $this->assertSame(1, $exitSuspenso);
        $this->assertStringContainsString('vinculo_em_estado_invalido', $saidaSuspenso);

        Http::assertNothingSent();
    }
}
