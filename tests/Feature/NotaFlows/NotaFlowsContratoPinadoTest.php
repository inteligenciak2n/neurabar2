<?php

namespace Tests\Feature\NotaFlows;

use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsRotas;
use App\Services\NotaFlows\NotaFlowsValidadorRequisicao;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Contratos 2.0.0 pinados em docs/plans/notaflows/contracts/.
 *
 * Referência do plano: Tests\Feature\NotaFlows\NotaFlowsContratoPinadoTest.
 */
class NotaFlowsContratoPinadoTest extends TestCase
{
    private function diretorioContratos(): string
    {
        return base_path('docs/plans/notaflows/contracts');
    }

    public function test_hashes_conferem_com_arquivos(): void
    {
        $arquivoSums = $this->diretorioContratos().'/SHA256SUMS';
        $this->assertFileExists($arquivoSums);

        $linhas = array_values(array_filter(
            array_map('trim', file($arquivoSums) ?: []),
            static fn (string $linha): bool => $linha !== '',
        ));

        $this->assertCount(2, $linhas);

        $arquivos = [];

        foreach ($linhas as $linha) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}  \S+$/', $linha);

            [$hash, $arquivo] = explode('  ', $linha, 2);
            $caminho = $this->diretorioContratos()."/{$arquivo}";

            $this->assertFileExists($caminho);
            $this->assertSame($hash, hash_file('sha256', $caminho), "hash divergente para {$arquivo}");

            $arquivos[] = $arquivo;
        }

        sort($arquivos);
        $this->assertSame(['v1-revendedor.yaml', 'v1.yaml'], $arquivos);
    }

    public function test_versao_pinada_igual_a_config(): void
    {
        $this->assertSame('2.0.0', config('notaflows.contract_version'));

        // Decisão fase-9 (opção A): v1.yaml segue 2.0.0 e o v1-revendedor.yaml re-pinado é 2.1.0;
        // contract_version (User-Agent) permanece 2.0.0.
        $versoesPinadas = [
            'v1.yaml' => '2.0.0',
            'v1-revendedor.yaml' => '2.1.0',
        ];

        foreach ($versoesPinadas as $arquivo => $versao) {
            $spec = $this->spec($arquivo);

            $this->assertSame(
                $versao,
                $spec['info']['version'] ?? null,
                "info.version divergente em {$arquivo}",
            );
        }
    }

    public function test_rotas_que_exigem_chave_tem_idempotency_key_no_spec(): void
    {
        $this->assertCount(13, NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);

        $specs = [
            'v1.yaml' => $this->spec('v1.yaml'),
            'v1-revendedor.yaml' => $this->spec('v1-revendedor.yaml'),
        ];

        foreach (NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA as $padrao) {
            $alvo = $this->normalizarPlaceholders($padrao);
            $post = null;
            $spec = null;

            foreach ($specs as $specCandidato) {
                $paths = $specCandidato['paths'] ?? [];
                $this->assertIsArray($paths);

                foreach ($paths as $caminhoSpec => $operacoesSpec) {
                    if (! is_array($operacoesSpec) || ! is_array($operacoesSpec['post'] ?? null)) {
                        continue;
                    }

                    $normalizado = $this->normalizarPlaceholders((string) $caminhoSpec);
                    $casa = $normalizado === $alvo;

                    if (! $casa && $alvo === '/v1/nfce' && $normalizado === '/v1/{}') {
                        // POST /v1/{tipo} cobre /v1/nfce quando o parâmetro tipo inclui nfce.
                        $casa = $this->parametroTipoIncluiNfce($operacoesSpec);
                    }

                    if (! $casa && $alvo === '/v1/nfce/{}/cancelamento' && $normalizado === '/v1/{}/{}/cancelamento') {
                        // POST /v1/{tipo}/{referencia}/cancelamento cobre /v1/nfce/{ref}/cancelamento.
                        $casa = $this->parametroTipoIncluiNfce($operacoesSpec);
                    }

                    if ($casa) {
                        $post = $operacoesSpec['post'];
                        $spec = $specCandidato;
                        break 2;
                    }
                }
            }

            $this->assertIsArray($post, "Rota {$padrao} sem operação post nos specs pinados.");
            $this->assertIsArray($spec);
            $this->assertTrue(
                $this->postTemIdempotencyKeyObrigatoria($post, $spec),
                "Rota {$padrao} não exige Idempotency-Key no spec pinado.",
            );
        }

        foreach ($specs as $arquivo => $spec) {
            $componente = $spec['components']['parameters']['IdempotencyKey'] ?? null;
            $this->assertIsArray($componente, "Componente IdempotencyKey ausente em {$arquivo}.");
            $this->assertSame('Idempotency-Key', $componente['name'] ?? null);
            $this->assertSame('header', $componente['in'] ?? null);
            $this->assertTrue($componente['required'] ?? false);
            $this->assertSame('^[A-Za-z0-9._:-]{8,128}$', $componente['schema']['pattern'] ?? null);
        }

        $this->assertSame('/^[A-Za-z0-9._:-]{8,128}$/', NotaFlowsValidadorRequisicao::FORMATO_CHAVE_IDEMPOTENCIA);
    }

    public function test_rotas_com_chave_idempotencia_cobrem_cancelamento(): void
    {
        $v1 = $this->spec('v1.yaml');
        $post = $v1['paths']['/v1/{tipo}/{referencia}/cancelamento']['post'] ?? null;

        $this->assertIsArray($post, 'POST /v1/{tipo}/{referencia}/cancelamento ausente em v1.yaml.');

        $tipo = null;

        foreach ($v1['paths']['/v1/{tipo}/{referencia}/cancelamento']['parameters'] ?? [] as $parametro) {
            if (is_array($parametro) && ($parametro['name'] ?? null) === 'tipo') {
                $tipo = $parametro;
                break;
            }
        }

        $this->assertIsArray($tipo);
        $this->assertContains('nfce', $tipo['schema']['enum'] ?? []);
        $this->assertTrue(
            $this->postTemIdempotencyKeyObrigatoria($post, $v1),
            'POST /v1/{tipo}/{referencia}/cancelamento não exige Idempotency-Key no contrato.',
        );

        $this->assertContains('/v1/nfce/{ref}/cancelamento', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);
        $this->assertCount(13, NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);
        $this->assertTrue(
            NotaFlowsRotas::exigeChaveIdempotencia('POST', '/v1/nfce/'.Str::uuid().'/cancelamento'),
        );
    }

    public function test_cancelamento_request_tem_limites_pinados(): void
    {
        $v1 = $this->spec('v1.yaml');
        $schema = $v1['components']['schemas']['CancelamentoRequest'] ?? null;
        $this->assertIsArray($schema);

        $this->assertContains('justificativa', $schema['required'] ?? []);

        $justificativa = $schema['properties']['justificativa'] ?? null;
        $this->assertIsArray($justificativa);
        $this->assertSame('string', $justificativa['type'] ?? null);
        $this->assertSame(15, $justificativa['minLength'] ?? null);
        $this->assertSame(255, $justificativa['maxLength'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $operacoesSpec
     */
    private function parametroTipoIncluiNfce(array $operacoesSpec): bool
    {
        foreach ($operacoesSpec['parameters'] ?? [] as $parametro) {
            if (is_array($parametro)
                && ($parametro['name'] ?? null) === 'tipo'
                && in_array('nfce', $parametro['schema']['enum'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $post
     * @param  array<string, mixed>  $spec
     */
    private function postTemIdempotencyKeyObrigatoria(array $post, array $spec): bool
    {
        $parametros = $post['parameters'] ?? [];

        if (! is_array($parametros)) {
            return false;
        }

        foreach ($parametros as $parametro) {
            if (! is_array($parametro)) {
                continue;
            }

            $ref = $parametro['$ref'] ?? null;

            if (is_string($ref)) {
                $nome = substr($ref, strrpos($ref, '/') + 1);
                $definicao = $spec['components']['parameters'][$nome] ?? null;

                if (is_array($definicao)
                    && ($definicao['name'] ?? null) === 'Idempotency-Key'
                    && ($definicao['in'] ?? null) === 'header'
                    && ($definicao['required'] ?? false) === true) {
                    return true;
                }

                continue;
            }

            if (($parametro['name'] ?? null) === 'Idempotency-Key'
                && ($parametro['in'] ?? null) === 'header'
                && ($parametro['required'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    public function test_rotas_testar_e_patch_emitente_pinadas(): void
    {
        $v1 = $this->spec('v1.yaml');

        $testar = $v1['paths']['/v1/certificados/{referencia}/testar']['post'] ?? null;
        $this->assertIsArray($testar, 'POST /v1/certificados/{referencia}/testar ausente em v1.yaml.');
        $this->assertSame(
            ['certificados:gerir'],
            $testar['security'][0]['oauth2'] ?? null,
            'POST .../testar sem escopo certificados:gerir.',
        );
        $this->assertFalse(
            $this->postTemIdempotencyKeyObrigatoria($testar, $v1),
            'POST .../testar não deve exigir Idempotency-Key no contrato.',
        );

        $caminhoTestar = '/v1/certificados/'.Str::uuid().'/testar';
        $this->assertFalse(NotaFlowsRotas::exigeChaveIdempotencia('POST', $caminhoTestar));
        $this->assertNotContains('/v1/certificados/{ref}/testar', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);

        $patch = $v1['paths']['/v1/emitentes/{referencia}']['patch'] ?? null;
        $this->assertIsArray($patch, 'PATCH /v1/emitentes/{referencia} ausente em v1.yaml.');
        $this->assertSame(
            ['organizacoes:gerir'],
            $patch['security'][0]['oauth2'] ?? null,
            'PATCH /v1/emitentes/{referencia} sem escopo organizacoes:gerir.',
        );
        $this->assertArrayNotHasKey('parameters', $patch, 'PATCH emitente não deve declarar Idempotency-Key.');

        $caminhoEmitente = '/v1/emitentes/'.Str::uuid();
        $this->assertFalse(NotaFlowsRotas::exigeChaveIdempotencia('PATCH', $caminhoEmitente));
        $this->assertNotContains('/v1/emitentes/{ref}', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);
    }

    public function test_hash_dos_contratos_pinados_nao_mudou(): void
    {
        $this->test_hashes_conferem_com_arquivos();
    }

    public function test_yaml_contem_rotas_de_transferencia(): void
    {
        $revendedor = $this->spec('v1-revendedor.yaml');
        $paths = $revendedor['paths'] ?? [];
        $this->assertIsArray($paths);

        $this->assertIsArray($paths['/v1/transferencias']['post'] ?? null, 'POST /v1/transferencias ausente.');
        $this->assertIsArray($paths['/v1/transferencias']['get'] ?? null, 'GET /v1/transferencias ausente.');
        $this->assertIsArray($paths['/v1/transferencias/{uuid}']['get'] ?? null, 'GET /v1/transferencias/{uuid} ausente.');

        $transferencia = $revendedor['components']['schemas']['Transferencia'] ?? null;
        $this->assertIsArray($transferencia);
        $propriedades = $transferencia['properties'] ?? [];
        $this->assertIsArray($propriedades);

        foreach (['uuid', 'estado', 'documento', 'escopos', 'motivo_recusa', 'expira_em', 'criada_em', 'encerrada_em'] as $campo) {
            $this->assertArrayHasKey($campo, $propriedades, "Transferencia sem campo {$campo}.");
        }
    }

    public function test_rotas_do_smoke_existem_nos_specs(): void
    {
        $v1 = $this->spec('v1.yaml');
        $revendedor = $this->spec('v1-revendedor.yaml');

        $this->assertIsArray($v1['paths']['/v1/status']['get'] ?? null, 'GET /v1/status ausente em v1.yaml.');
        $this->assertIsArray($revendedor['paths']['/v1/status']['get'] ?? null, 'GET /v1/status ausente em v1-revendedor.yaml.');
        $this->assertSame([], $v1['paths']['/v1/status']['get']['security'] ?? null);
        $this->assertSame([], $revendedor['paths']['/v1/status']['get']['security'] ?? null);

        $organizacoes = $revendedor['paths']['/v1/revendedor/organizacoes']['get'] ?? null;
        $this->assertIsArray($organizacoes, 'GET /v1/revendedor/organizacoes ausente em v1-revendedor.yaml.');

        $escopos = $organizacoes['security'][0]['oauth2'] ?? null;
        $this->assertIsArray($escopos);
        $this->assertContains('organizacoes:provisionar', $escopos);
    }

    public function test_token_url_do_spec_igual_ao_derivado_da_config(): void
    {
        $baseUrl = rtrim((string) config('notaflows.base_url'), '/');
        $prefixo = trim((string) config('notaflows.api_prefix'), '/');
        $tokenEsperado = $baseUrl.'/oauth/token';
        $servidorEsperado = $baseUrl.($prefixo === '' ? '' : '/'.$prefixo);

        $this->assertSame($tokenEsperado, config('notaflows.token_url'));

        foreach (['v1.yaml', 'v1-revendedor.yaml'] as $arquivo) {
            $spec = $this->spec($arquivo);

            $tokenUrl = $spec['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['tokenUrl'] ?? null;
            $this->assertSame($tokenEsperado, $tokenUrl, "tokenUrl divergente em {$arquivo}");
            $this->assertSame($servidorEsperado, $spec['servers'][0]['url'] ?? null, "servers[0].url divergente em {$arquivo}");
        }
    }

    public function test_rotas_fiscais_exigem_chave_e_csc_nao(): void
    {
        $v1 = $this->spec('v1.yaml');

        $rotasComChave = [
            '/v1/certificados',
            '/v1/emitentes',
            '/v1/emitentes/{referencia}/series',
        ];

        foreach ($rotasComChave as $rota) {
            $post = $v1['paths'][$rota]['post'] ?? null;
            $this->assertIsArray($post, "POST {$rota} ausente em v1.yaml.");
            $this->assertTrue(
                $this->postTemIdempotencyKeyObrigatoria($post, $v1),
                "POST {$rota} não exige Idempotency-Key no contrato pinado.",
            );

            $caminhoConcreto = str_replace('{referencia}', (string) Str::uuid(), $rota);
            $this->assertTrue(
                NotaFlowsRotas::exigeChaveIdempotencia('POST', $caminhoConcreto),
                "Neurabar não marca POST {$rota} como rota que exige Idempotency-Key.",
            );
        }

        $this->assertContains('/v1/certificados', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);
        $this->assertContains('/v1/emitentes', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);
        $this->assertContains('/v1/emitentes/{ref}/series', NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);

        $putCsc = $v1['paths']['/v1/emitentes/{referencia}/csc']['put'] ?? null;
        $this->assertIsArray($putCsc, 'PUT /v1/emitentes/{referencia}/csc ausente em v1.yaml.');
        $this->assertArrayNotHasKey('parameters', $putCsc, 'PUT .../csc não deve declarar parameters (sem Idempotency-Key).');

        $caminhoCsc = '/v1/emitentes/'.(string) Str::uuid().'/csc';
        $this->assertFalse(NotaFlowsRotas::exigeChaveIdempotencia('PUT', $caminhoCsc));

        $fake = new FakeNotaFlowsClient;
        $fake->responder('PUT', $caminhoCsc, new NotaFlowsResposta(204, []));
        $resposta = $fake->enviar(
            NotaFlowsPrincipal::delegado('cliente-delegado', 'segredo-delegado'),
            'PUT',
            $caminhoCsc,
            ['id' => '123', 'codigo' => 'CODIGO'],
        );

        $this->assertSame(204, $resposta->status());
        $this->assertNull($fake->requisicoes()[0]['chaveIdempotencia']);
    }

    public function test_readme_menciona_versao_pinada(): void
    {
        $caminho = $this->diretorioContratos().'/README.md';

        $this->assertFileExists($caminho);

        $conteudo = (string) file_get_contents($caminho);

        $this->assertStringContainsString((string) config('notaflows.contract_version'), $conteudo);
        $this->assertLessThanOrEqual(40, count(preg_split('/\R/', trim($conteudo)) ?: []));
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(string $arquivo): array
    {
        $spec = Yaml::parseFile($this->diretorioContratos()."/{$arquivo}");

        $this->assertIsArray($spec, "YAML ilegível: {$arquivo}");

        return $spec;
    }

    private function normalizarPlaceholders(string $caminho): string
    {
        return preg_replace('/\{[^}]+\}/', '{}', $caminho) ?? $caminho;
    }
}
