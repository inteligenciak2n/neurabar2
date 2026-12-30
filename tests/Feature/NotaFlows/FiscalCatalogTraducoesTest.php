<?php

namespace Tests\Feature\NotaFlows;

use Tests\TestCase;

/**
 * Traduções do catálogo fiscal nos três locales (T4.8).
 *
 * Referência do plano: FiscalCatalogTraducoesTest.
 */
class FiscalCatalogTraducoesTest extends TestCase
{
    public function test_chaves_identicas_em_en_es_pt(): void
    {
        $arquivos = [];

        foreach (['en', 'es', 'pt'] as $locale) {
            $caminho = resource_path("translations/{$locale}/FiscalCatalog.json");
            $this->assertFileExists($caminho);
            $conteudo = json_decode((string) file_get_contents($caminho), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($conteudo);
            $arquivos[$locale] = $conteudo;
        }

        $chavesEn = array_keys($arquivos['en']);
        sort($chavesEn);
        $this->assertNotEmpty($chavesEn);

        foreach (['es', 'pt'] as $locale) {
            $chaves = array_keys($arquivos[$locale]);
            sort($chaves);
            $this->assertSame($chavesEn, $chaves, "Chaves divergentes em {$locale}.");
        }

        foreach ($arquivos as $locale => $traducoes) {
            foreach ($traducoes as $chave => $valor) {
                $this->assertIsString($valor, "Valor não textual em {$locale}: {$chave}.");
                $this->assertNotSame('', trim($valor), "Tradução vazia em {$locale}: {$chave}.");
            }
        }
    }
}
