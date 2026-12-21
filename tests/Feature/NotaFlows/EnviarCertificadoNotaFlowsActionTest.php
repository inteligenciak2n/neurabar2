<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\EnviarCertificadoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Envio do certificado A1 sem persistência/log do PFX ou da senha (T3.5, RD5).
 *
 * Referência do plano: EnviarCertificadoNotaFlowsActionTest.
 */
class EnviarCertificadoNotaFlowsActionTest extends TestCase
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

    private function action(): EnviarCertificadoNotaFlowsAction
    {
        return $this->app->make(EnviarCertificadoNotaFlowsAction::class);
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

    private function criarSettings(Venue $venue, string $estado = 'completo', array $overrides = []): VenueFiscalSettings
    {
        $factory = $estado === 'completo'
            ? VenueFiscalSettings::factory()->completo()
            : VenueFiscalSettings::factory()->semEmitente();

        return $factory->create(array_merge(['venue_id' => $venue->id], $overrides));
    }

    private function responderCertificadoAtivo(string $referencia, string $estado = 'ativo', string $titular = '11222333000181'): void
    {
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => [
                'referencia' => $referencia,
                'titular_cnpj' => $titular,
                'valido_ate' => '2030-12-31',
                'estado' => $estado,
            ],
        ]));
    }

    public function test_envia_multipart_e_grava_metadados(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();
        $this->responderCertificadoAtivo($referencia);

        $resultado = $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');

        $this->assertSame([
            'referencia' => $referencia,
            'titular_cnpj' => '11222333000181',
            'valido_ate' => '2030-12-31',
            'ja_configurado' => false,
        ], $resultado);

        $atualizado = $settings->fresh();
        $this->assertSame($referencia, $atualizado->certificado_referencia);
        $this->assertSame('11222333000181', $atualizado->certificado_titular_cnpj);
        $this->assertSame('2030-12-31', $atualizado->certificado_valido_ate?->toDateString());
        $this->assertNotNull($atualizado->certificado_enviado_em);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $requisicao = $requisicoes[0];
        $this->assertStringStartsWith('delegado:', $requisicao['principal']);
        $this->assertSame('POST', $requisicao['metodo']);
        $this->assertSame('/v1/certificados', $requisicao['caminho']);
        $this->assertTrue($requisicao['multipart']);
        $this->assertSame([], $requisicao['corpo']);
        $this->assertMatchesRegularExpression('/^neurabar:cert:'.preg_quote($venue->id, '/').':[0-9a-f]{32}$/', (string) $requisicao['chaveIdempotencia']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', (string) $requisicao['chaveIdempotencia']);

        $partes = $this->fake->multipartRecebido();
        $this->assertCount(2, $partes);
        $this->assertSame('arquivo', $partes[0]['name']);
        $this->assertSame('certificado.pfx', $partes[0]['filename']);
        $this->assertSame('PFX-CONTEUDO-XYZ', $partes[0]['contents']);
        $this->assertSame('senha', $partes[1]['name']);
        $this->assertSame('Senha-XYZ', $partes[1]['contents']);

        $cru = DB::connection('operation_default_1')
            ->table('venue_fiscal_settings')
            ->where('venue_id', $venue->id)
            ->first();
        $serializado = (string) json_encode($cru);
        $this->assertStringNotContainsString('PFX-CONTEUDO-XYZ', $serializado);
        $this->assertStringNotContainsString('Senha-XYZ', $serializado);

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.certificado_enviado')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['certificado_referencia', 'titular_cnpj', 'valido_ate', 'estado'],
            array_keys($auditoria->after),
        );
        $this->assertSame($referencia, $auditoria->after['certificado_referencia']);
        $this->assertSame('ativo', $auditoria->after['estado']);
    }

    public function test_pfx_e_senha_nao_aparecem_em_log_banco_audit_nem_storage(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $pfx = 'PFXSENTINELA-CONTEUDO-SECRETO';
        $senha = 'SenhaSentinela!';

        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();
        $this->responderCertificadoAtivo($referencia);

        $tmpAntes = scandir(sys_get_temp_dir()) ?: [];
        $storageAntes = $this->arquivosDe(storage_path());

        $this->action()->execute($venue, $pfx, $senha);

        $this->assertSame($referencia, $settings->fresh()->certificado_referencia);

        $logs = (string) json_encode(array_map(
            static fn ($registro) => [$registro->message, $registro->context],
            $handler->getRecords(),
        ));
        $this->assertStringNotContainsString($pfx, $logs);
        $this->assertStringNotContainsString($senha, $logs);

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.certificado_enviado')->firstOrFail();
        $auditJson = (string) json_encode([$auditoria->before, $auditoria->after]);
        $this->assertStringNotContainsString($pfx, $auditJson);
        $this->assertStringNotContainsString($senha, $auditJson);

        foreach (['saas', 'operation_default_1', 'operation_default_2'] as $conexao) {
            $dump = $this->dumpDoBanco($conexao);
            $this->assertStringNotContainsString($pfx, $dump, "PFX encontrado no banco {$conexao}.");
            $this->assertStringNotContainsString($senha, $dump, "Senha encontrada no banco {$conexao}.");
        }

        $storageDepois = $this->arquivosDe(storage_path());
        $novosStorage = array_diff($storageDepois, $storageAntes);

        foreach (array_merge($storageDepois, $novosStorage) as $arquivo) {
            $conteudo = $this->lerArquivoSeguro($arquivo);
            $this->assertStringNotContainsString($pfx, $conteudo, "PFX encontrado em {$arquivo}.");
            $this->assertStringNotContainsString($senha, $conteudo, "Senha encontrada em {$arquivo}.");
        }

        $tmpDepois = scandir(sys_get_temp_dir()) ?: [];

        foreach (array_diff($tmpDepois, $tmpAntes) as $nome) {
            $caminho = rtrim(sys_get_temp_dir(), '/').'/'.$nome;

            if (! is_file($caminho)) {
                continue;
            }

            $conteudo = $this->lerArquivoSeguro($caminho);
            $this->assertStringNotContainsString($pfx, $conteudo, "PFX encontrado em {$caminho}.");
            $this->assertStringNotContainsString($senha, $conteudo, "Senha encontrada em {$caminho}.");
        }
    }

    public function test_mesma_entrada_mesma_chave(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);
        $referencia = (string) Str::uuid();
        $this->responderCertificadoAtivo($referencia);

        $primeira = $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
        $segunda = $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');

        $this->assertSame($referencia, $primeira['referencia']);
        $this->assertSame($referencia, $segunda['referencia']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertStringStartsWith('neurabar:cert:'.$venue->id.':', (string) $requisicoes[0]['chaveIdempotencia']);
    }

    public function test_senha_diferente_muda_chave(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);
        $this->responderCertificadoAtivo((string) Str::uuid());
        $this->responderCertificadoAtivo((string) Str::uuid());

        $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-Um');
        $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-Dois');

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertNotSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);

        $this->responderCertificadoAtivo((string) Str::uuid());
        $this->responderCertificadoAtivo((string) Str::uuid());

        $this->action()->execute($venue, 'PFX-UM', 'Senha-Mesma');
        $this->action()->execute($venue, 'PFX-DOIS', 'Senha-Mesma');

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertNotSame($requisicoes[2]['chaveIdempotencia'], $requisicoes[3]['chaveIdempotencia']);
    }

    public function test_exige_emitente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue, 'semEmitente');

        try {
            $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_emitente_ausente', $e->codigo());
        }

        $venueSemSettings = $this->criarVenue();
        $this->criarVinculoAtivo($venueSemSettings);

        try {
            $this->action()->execute($venueSemSettings, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_emitente_ausente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_422_nao_vaza_senha_nem_pfx(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: senha inválida.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe',
            ['senha' => ['Senha do certificado inválida.']],
        ));

        try {
            $this->action()->execute($venue, 'PFXSENTINELA-XYZ', 'SenhaSentinela!');
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame(422, $e->status());
            $this->assertSame('validacao_falhou', $e->codigo());
            $texto = $e->getMessage().json_encode($e->erros());
            $this->assertStringNotContainsString('PFXSENTINELA-XYZ', (string) $texto);
            $this->assertStringNotContainsString('SenhaSentinela!', (string) $texto);
        }

        $this->assertNull($settings->fresh()->certificado_referencia);
    }

    public function test_409_confirmado(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsConflitoException(
            'NotaFlows 409 certificado_ja_ativo: já ativo.',
            409,
            'certificado_ja_ativo',
            'certificado_ja_ativo',
        ));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [
                ['referencia' => (string) Str::uuid(), 'titular_cnpj' => '99.999.999/0001-99', 'valido_ate' => '2020-01-01', 'estado' => 'revogado'],
                [
                    'referencia' => $referencia,
                    'titular_cnpj' => '11.222.333/0001-81',
                    'valido_ate' => '2031-02-03',
                    'estado' => 'ativo',
                ],
            ],
        ]));

        $resultado = $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');

        $this->assertSame([
            'referencia' => $referencia,
            'titular_cnpj' => '11222333000181',
            'valido_ate' => '2031-02-03',
            'ja_configurado' => true,
        ], $resultado);

        $atualizado = $settings->fresh();
        $this->assertSame($referencia, $atualizado->certificado_referencia);
        $this->assertSame('2031-02-03', $atualizado->certificado_valido_ate?->toDateString());
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_409_cnpj_divergente(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsConflitoException(
            'NotaFlows 409 certificado_ja_ativo: já ativo.',
            409,
            'certificado_ja_ativo',
            'certificado_ja_ativo',
        ));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => (string) Str::uuid(),
                'titular_cnpj' => '99.999.999/0001-99',
                'valido_ate' => '2031-02-03',
                'estado' => 'ativo',
            ]],
        ]));

        try {
            $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_cnpj_divergente', $e->codigo());
        }

        $this->assertNull($settings->fresh()->certificado_referencia);
    }

    public function test_409_sem_ativo(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsConflitoException(
            'NotaFlows 409 certificado_ja_ativo: já ativo.',
            409,
            'certificado_ja_ativo',
            'certificado_ja_ativo',
        ));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => (string) Str::uuid(),
                'titular_cnpj' => '11.222.333/0001-81',
                'valido_ate' => '2020-01-01',
                'estado' => 'vencido',
            ]],
        ]));

        try {
            $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_inconsistente', $e->codigo());
        }

        $this->assertNull($settings->fresh()->certificado_referencia);
    }

    public function test_certificado_vencido_nao_grava(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $this->responderCertificadoAtivo((string) Str::uuid(), 'vencido');

        try {
            $this->action()->execute($venue, 'PFX-CONTEUDO-XYZ', 'Senha-XYZ');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_nao_ativo', $e->codigo());
        }

        $this->assertNull($settings->fresh()->certificado_referencia);
        $this->assertNull($settings->fresh()->certificado_enviado_em);
    }

    public function test_falhas_comuns(): void
    {
        $venueLock = $this->criarVenue();
        $this->criarVinculoAtivo($venueLock);
        $this->criarSettings($venueLock);

        $lock = Cache::lock('notaflows:fiscal:'.$venueLock->id, 120);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venueLock, 'PFX', 'Senha');
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('fiscal_em_andamento', $e->codigo());
            }
        } finally {
            $lock->release();
        }

        $venueSuspenso = $this->criarVenue();
        NotaFlowsOrganizacao::factory()->suspenso()->create(['venue_id' => $venueSuspenso->id]);
        $this->criarSettings($venueSuspenso);

        try {
            $this->action()->execute($venueSuspenso, 'PFX', 'Senha');
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $venue5xx = $this->criarVenue();
        $this->criarVinculoAtivo($venue5xx);
        $settings5xx = $this->criarSettings($venue5xx);
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($venue5xx, 'PFX', 'Senha');
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $this->assertNull($settings5xx->fresh()->certificado_referencia);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    /**
     * @return list<string>
     */
    private function arquivosDe(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $arquivos = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $arquivo) {
            if ($arquivo instanceof SplFileInfo && $arquivo->isFile()) {
                $arquivos[] = $arquivo->getPathname();
            }
        }

        return $arquivos;
    }

    private function lerArquivoSeguro(string $caminho): string
    {
        if (! is_file($caminho) || filesize($caminho) > 5_000_000) {
            return '';
        }

        return (string) @file_get_contents($caminho);
    }

    private function dumpDoBanco(string $conexao): string
    {
        $tabelas = DB::connection($conexao)->select(
            "select tablename from pg_tables where schemaname = 'public'",
        );

        $dump = [];

        foreach ($tabelas as $tabela) {
            $linhas = DB::connection($conexao)->table($tabela->tablename)->get();
            $dump[] = (string) json_encode($linhas);
        }

        return implode("\n", $dump);
    }
}
