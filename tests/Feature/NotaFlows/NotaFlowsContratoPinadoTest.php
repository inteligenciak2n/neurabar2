<?php

namespace Tests\Feature\NotaFlows;

use App\Services\NotaFlows\NotaFlowsRotas;
use App\Services\NotaFlows\NotaFlowsValidadorRequisicao;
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

    public function test_hashes_conferem(): void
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

        foreach (['v1.yaml', 'v1-revendedor.yaml'] as $arquivo) {
            $spec = $this->spec($arquivo);

            $this->assertSame(
                config('notaflows.contract_version'),
                $spec['info']['version'] ?? null,
                "info.version divergente em {$arquivo}",
            );
        }
    }

    public function test_rotas_que_exigem_chave_tem_idempotency_key_no_spec(): void
    {
        $this->assertCount(7, NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA);

        $spec = $this->spec('v1.yaml');
        $paths = $spec['paths'] ?? [];
        $this->assertIsArray($paths);

        foreach (NotaFlowsRotas::EXIGEM_CHAVE_IDEMPOTENCIA as $padrao) {
            $alvo = $this->normalizarPlaceholders($padrao);
            $operacoes = null;

            foreach ($paths as $caminhoSpec => $operacoesSpec) {
                if ($this->normalizarPlaceholders((string) $caminhoSpec) === $alvo) {
                    $operacoes = $operacoesSpec;
                    break;
                }
            }

            $this->assertIsArray($operacoes, "Rota {$padrao} não existe em v1.yaml.");

            $post = $operacoes['post'] ?? null;
            $this->assertIsArray($post, "Rota {$padrao} sem operação post em v1.yaml.");
            $this->assertStringContainsString(
                'Idempotency-Key',
                (string) ($post['description'] ?? ''),
                "Descrição de {$padrao} não menciona Idempotency-Key.",
            );

            $parametros = json_encode($post['parameters'] ?? []);
            $this->assertStringContainsString(
                'IdempotencyKey',
                (string) $parametros,
                "Parâmetros de {$padrao} não referenciam IdempotencyKey.",
            );
        }

        $componente = $spec['components']['parameters']['IdempotencyKey'] ?? null;
        $this->assertIsArray($componente);
        $this->assertSame('Idempotency-Key', $componente['name'] ?? null);
        $this->assertTrue($componente['required'] ?? false);
        $this->assertSame('^[A-Za-z0-9._:-]{8,128}$', $componente['schema']['pattern'] ?? null);
        $this->assertSame('/^[A-Za-z0-9._:-]{8,128}$/', NotaFlowsValidadorRequisicao::FORMATO_CHAVE_IDEMPOTENCIA);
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
