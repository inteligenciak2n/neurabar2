<?php

namespace Tests\Feature\NotaFlows;

use App\Support\NotaFlowsMensagensFiscais;
use Tests\TestCase;

/**
 * Traduções da ativação de produção em todos os locales (T10.2/T10.7).
 *
 * Referência do plano: FiscalTraducoesTest.
 */
class FiscalTraducoesTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const LOCALES = ['en', 'es', 'pt'];

    /**
     * @return array<string, string>
     */
    private function locale(string $locale): array
    {
        $caminho = resource_path("translations/{$locale}/Fiscal.json");
        $this->assertFileExists($caminho);

        $conteudo = json_decode((string) file_get_contents($caminho), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($conteudo);

        return $conteudo;
    }

    public function test_codigos_novos_tem_traducao_em_todos_locales(): void
    {
        $codigos = [
            'sefaz_indisponivel',
            'sefaz_resposta_ilegivel',
            'certificado_nao_aprovado',
            'certificado_sem_referencia',
            'producao_checklist_incompleto',
            'ambiente_invalido',
            'ambiente_confirmacao_ausente',
        ];

        foreach (self::LOCALES as $locale) {
            $conteudo = $this->locale($locale);

            foreach ($codigos as $codigo) {
                $frase = NotaFlowsMensagensFiscais::paraCodigo($codigo);

                $this->assertNotSame(
                    NotaFlowsMensagensFiscais::MENSAGEM_GENERICA,
                    $frase,
                    "Código sem mensagem específica: {$codigo}",
                );
                $this->assertArrayHasKey($frase, $conteudo, "Frase sem tradução ({$locale}) para {$codigo}: {$frase}");
                $this->assertIsString($conteudo[$frase]);
                $this->assertNotSame('', trim($conteudo[$frase]));
            }
        }
    }

    public function test_chaves_da_ativacao_existem_em_todos_locales(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Pages/Settings/Fiscal.vue'));
        preg_match_all("/__\\('([^']+)'/u", $vue, $correspondencias);

        $chaves = array_values(array_unique($correspondencias[1]));
        $this->assertNotEmpty($chaves);

        foreach (self::LOCALES as $locale) {
            $conteudo = $this->locale($locale);

            foreach ($chaves as $chave) {
                $this->assertArrayHasKey($chave, $conteudo, "Chave sem tradução ({$locale}): {$chave}");
                $this->assertIsString($conteudo[$chave]);
                $this->assertNotSame('', trim($conteudo[$chave]));
            }
        }

        $chavesEn = array_keys($this->locale('en'));
        sort($chavesEn);

        foreach (['es', 'pt'] as $locale) {
            $chavesLocale = array_keys($this->locale($locale));
            sort($chavesLocale);

            $this->assertSame($chavesEn, $chavesLocale, "Chaves divergentes em {$locale}.");
        }
    }
}
