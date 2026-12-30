<?php

namespace Tests\Feature\NotaFlows;

use App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException;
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

    public function test_strings_do_cancelamento_existem_nos_tres_idiomas(): void
    {
        $chaves = [
            'Cancel NFC-e',
            'Cancellation requested – confirming…',
            'Cancellation requested – waiting for confirmation',
            'Cancellation not confirmed – update or try again',
            'Cancellation refused',
            'SEFAZ usually accepts NFC-e cancellation up to 30 minutes after authorization.',
            'The usual 30-minute window has passed; the provider may refuse the cancellation.',
            'Cancelling an NFC-e is irreversible.',
            'Justification',
            'Explain the reason for the cancellation (15 to 255 characters).',
            'Minimum 15 characters',
            'Confirm cancellation',
            'Cancel',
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

    public function test_codigos_de_documento_do_consumidor_tem_traducao_nos_tres_locales(): void
    {
        $frases = [
            'The customer tax id on this order is invalid. Correct it and reissue.',
            'The customer tax id can only be changed on a rejected note.',
        ];

        foreach (['en', 'es', 'pt'] as $locale) {
            $conteudo = json_decode(
                (string) file_get_contents(resource_path("translations/{$locale}/FiscalNotes.json")),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            foreach ($frases as $frase) {
                $this->assertArrayHasKey($frase, $conteudo, "Frase ausente em {$locale}: {$frase}");
                $this->assertNotSame('', trim((string) $conteudo[$frase]));
            }
        }
    }

    public function test_todos_os_codigos_de_cancelamento_tem_traducao(): void
    {
        $arquivos = [];

        foreach (['en', 'es', 'pt'] as $locale) {
            $conteudo = json_decode(
                (string) file_get_contents(resource_path("translations/{$locale}/FiscalNotes.json")),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            $this->assertIsArray($conteudo);
            $arquivos[$locale] = $conteudo;
        }

        foreach (CancelamentoNfceNaoPermitidaException::CODIGOS as $codigo) {
            $frase = NotaFlowsMensagensEmissao::paraCodigo($codigo);

            $this->assertNotSame(NotaFlowsMensagensEmissao::MENSAGEM_GENERICA, $frase, "Código sem mensagem: {$codigo}");

            foreach ($arquivos as $locale => $traducoes) {
                $this->assertArrayHasKey($frase, $traducoes, "Frase sem tradução ({$locale}) para {$codigo}: {$frase}");
                $this->assertNotSame('', trim((string) $traducoes[$frase]));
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
