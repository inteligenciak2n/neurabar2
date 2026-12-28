<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\PerfilTributario;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Services\NotaFlows\TributacaoItemMontador;
use App\Support\NotaFlows\DadosFiscaisItem;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Montador da matriz D4 de tributação (T4.4, D4, D5).
 *
 * Referência do plano: TributacaoItemMontadorTest.
 */
class TributacaoItemMontadorTest extends TestCase
{
    private function montador(): TributacaoItemMontador
    {
        return new TributacaoItemMontador;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function dados(array $overrides = []): DadosFiscaisItem
    {
        $base = array_merge([
            'ncm' => '21069090',
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfilTributario' => PerfilTributario::Padrao,
            'gtin' => null,
            'fontes' => [],
        ], $overrides);

        return new DadosFiscaisItem(...$base);
    }

    public function test_crt_1_padrao_usa_csosn_e_cst_49(): void
    {
        $saida = $this->montador()->montar($this->dados(), 1);

        $this->assertSame([
            'icms' => [
                'origem' => 0,
                'csosn' => '102',
            ],
            'pis' => ['cst' => '49'],
            'cofins' => ['cst' => '49'],
        ], $saida);

        $this->assertSame(
            '{"icms":{"origem":0,"csosn":"102"},"pis":{"cst":"49"},"cofins":{"cst":"49"}}',
            json_encode($saida, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    public function test_crt_1_monofasico_usa_cst_04(): void
    {
        $saida = $this->montador()->montar(
            $this->dados(['perfilTributario' => PerfilTributario::MonofasicoPisCofins]),
            1,
        );

        $this->assertSame([
            'icms' => [
                'origem' => 0,
                'csosn' => '102',
            ],
            'pis' => ['cst' => '04'],
            'cofins' => ['cst' => '04'],
        ], $saida);
    }

    public function test_crt_1_usa_csosn_do_item(): void
    {
        $saida = $this->montador()->montar($this->dados(['csosn' => '400']), 1);

        $this->assertSame('400', $saida['icms']['csosn']);
    }

    public function test_crt_3_padrao_e_somente_delegada(): void
    {
        $saida = $this->montador()->montar($this->dados(), 3);

        $this->assertSame(['origem' => 'delegada'], $saida);
    }

    public function test_crt_3_monofasico_informa_pis_cofins_04(): void
    {
        $saida = $this->montador()->montar(
            $this->dados(['perfilTributario' => PerfilTributario::MonofasicoPisCofins]),
            3,
        );

        $this->assertSame([
            'origem' => 'delegada',
            'informada' => [
                'pis' => ['cst' => '04'],
                'cofins' => ['cst' => '04'],
            ],
        ], $saida);
        $this->assertArrayNotHasKey('icms', $saida);
    }

    public function test_crt_3_origem_diferente_de_zero_vai_em_informada_icms(): void
    {
        $saida = $this->montador()->montar($this->dados(['origem' => 2]), 3);

        $this->assertSame([
            'origem' => 'delegada',
            'informada' => [
                'icms' => ['origem' => 2],
            ],
        ], $saida);

        $semInformada = $this->montador()->montar($this->dados(['origem' => 0]), 3);
        $this->assertArrayNotHasKey('informada', $semInformada);
    }

    public function test_crt_fora_de_1_e_3_falha(): void
    {
        foreach ([0, 2] as $crt) {
            try {
                $this->montador()->montar($this->dados(), $crt);
                $this->fail("CRT {$crt} deveria falhar.");
            } catch (CatalogoFiscalIncompletoException $e) {
                $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
                $this->assertSame(['crt'], $e->pendencias()[0]['campos']);
            }
        }
    }

    public function test_crt_1_com_csosn_fora_da_matriz_falha(): void
    {
        foreach (['500', '101'] as $csosn) {
            try {
                $this->montador()->montar($this->dados(['csosn' => $csosn]), 1);
                $this->fail("CSOSN {$csosn} deveria falhar.");
            } catch (CatalogoFiscalIncompletoException $e) {
                $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
                $this->assertSame(['csosn'], $e->pendencias()[0]['campos']);
            }
        }
    }

    public function test_saida_valida_no_schema_tributacao_do_contrato_pinado(): void
    {
        $spec = Yaml::parseFile(base_path('docs/plans/notaflows/contracts/v1.yaml'));
        $this->assertIsArray($spec);

        $casos = [
            [1, PerfilTributario::Padrao, '102', 0],
            [1, PerfilTributario::Padrao, '103', 2],
            [1, PerfilTributario::Padrao, '300', 8],
            [1, PerfilTributario::Padrao, '400', 0],
            [1, PerfilTributario::MonofasicoPisCofins, '102', 0],
            [3, PerfilTributario::Padrao, '102', 0],
            [3, PerfilTributario::Padrao, '102', 2],
            [3, PerfilTributario::MonofasicoPisCofins, '102', 0],
            [3, PerfilTributario::MonofasicoPisCofins, '102', 2],
        ];

        foreach ($casos as [$crt, $perfil, $csosn, $origem]) {
            $saida = $this->montador()->montar(
                $this->dados([
                    'csosn' => $csosn,
                    'origem' => $origem,
                    'perfilTributario' => $perfil,
                ]),
                $crt,
            );

            $erros = $this->validarContraSchema($saida, ['$ref' => '#/components/schemas/Tributacao'], $spec, 'tributacao');

            $this->assertSame(
                [],
                $erros,
                sprintf(
                    'CRT %d / %s / CSOSN %s / origem %d inválido: %s',
                    $crt,
                    $perfil->value,
                    $csosn,
                    $origem,
                    implode('; ', $erros),
                ),
            );
        }
    }

    /**
     * Validador mínimo do subconjunto dos schemas pinados (properties, $ref, type, enum, nullable).
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    private function validarContraSchema(mixed $valor, array $schema, array $spec, string $caminho): array
    {
        if (isset($schema['$ref'])) {
            $nome = substr((string) $schema['$ref'], strrpos((string) $schema['$ref'], '/') + 1);
            $resolvido = $spec['components']['schemas'][$nome] ?? null;
            $this->assertIsArray($resolvido, "Schema {$nome} ausente no contrato pinado.");

            return $this->validarContraSchema($valor, $resolvido, $spec, $caminho);
        }

        $erros = [];

        $tipo = $schema['type'] ?? null;

        if ($valor === null) {
            if (($schema['nullable'] ?? false) !== true && $tipo !== null) {
                $erros[] = "{$caminho} não aceita null.";
            }

            return $erros;
        }

        if (isset($schema['enum']) && ! in_array($valor, $schema['enum'], true)) {
            $erros[] = "{$caminho} fora do enum.";
        }

        if ($tipo === 'integer' && ! is_int($valor)) {
            $erros[] = "{$caminho} deveria ser inteiro.";
        }

        if ($tipo === 'string' && ! is_string($valor)) {
            $erros[] = "{$caminho} deveria ser string.";
        }

        if ($tipo === 'object' || isset($schema['properties'])) {
            if (! is_array($valor) || array_is_list($valor) && $valor !== []) {
                $erros[] = "{$caminho} deveria ser objeto.";

                return $erros;
            }

            $propriedades = $schema['properties'] ?? [];

            foreach ($valor as $chave => $subvalor) {
                if (! array_key_exists($chave, $propriedades)) {
                    $erros[] = "{$caminho}.{$chave} não permitido pelo schema.";

                    continue;
                }

                $erros = array_merge(
                    $erros,
                    $this->validarContraSchema($subvalor, $propriedades[$chave], $spec, "{$caminho}.{$chave}"),
                );
            }
        }

        return $erros;
    }
}
