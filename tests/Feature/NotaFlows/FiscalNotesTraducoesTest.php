<?php

namespace Tests\Feature\NotaFlows;

use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use Tests\TestCase;

/**
 * Traduções da emissão de NFC-e nos três locales (T5.8, D14).
 *
 * Referência do plano: FiscalNotesTraducoesTest.
 */
class FiscalNotesTraducoesTest extends TestCase
{
    public function test_todos_os_estados_tem_traducao(): void
    {
        $chaves = [
            'Authorized',
            'Rejected by SEFAZ',
            'Denied',
            'Cancelled',
            'Error',
            'In contingency',
            'Indeterminate',
            'Number',
            'Access key',
            'Provider reason',
            'Update',
            'Download XML',
            'Download PDF',
            'Synchronization expired',
            'Digital certificate expiring',
            'Go to fiscal settings',
        ];

        foreach (['en', 'es', 'pt'] as $locale) {
            $conteudo = json_decode(
                (string) file_get_contents(resource_path("translations/{$locale}/FiscalNotes.json")),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            foreach ($chaves as $chave) {
                $this->assertArrayHasKey($chave, $conteudo, "Chave ausente em {$locale}: {$chave}");
                $this->assertNotSame('', trim((string) $conteudo[$chave]));
            }
        }
    }

    public function test_todos_os_codigos_tem_traducao_em_en_es_pt(): void
    {
        $arquivos = [];

        foreach (['en', 'es', 'pt'] as $locale) {
            $caminho = resource_path("translations/{$locale}/FiscalNotes.json");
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

        foreach (NotaFlowsMensagensEmissao::CODIGOS as $codigo) {
            $frase = NotaFlowsMensagensEmissao::paraCodigo($codigo);

            foreach ($arquivos as $locale => $traducoes) {
                $this->assertArrayHasKey($frase, $traducoes, "Frase sem tradução ({$locale}) para {$codigo}: {$frase}");
                $this->assertIsString($traducoes[$frase]);
                $this->assertNotSame('', trim($traducoes[$frase]));
            }
        }

        foreach ($arquivos as $locale => $traducoes) {
            foreach ($traducoes as $chave => $valor) {
                $this->assertIsString($valor, "Valor não textual em {$locale}: {$chave}.");
                $this->assertNotSame('', trim($valor), "Tradução vazia em {$locale}: {$chave}.");
            }
        }
    }
}
