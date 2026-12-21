<?php

namespace Tests\Feature\NotaFlows;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Guarda estrutural: só as classes da allow-list referenciam `credencial_secret` (T2.7, D4).
 *
 * Referência do plano: NotaFlowsSegredoPermitidoTest.
 */
class NotaFlowsSegredoPermitidoTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const PERMITIDOS = [
        'app/Models/NotaFlowsOrganizacao.php',
        'app/Services/NotaFlows/NotaFlowsCredencialResolver.php',
        'app/Actions/NotaFlows/ProvisionarOrganizacaoNotaFlowsAction.php',
        'app/Actions/NotaFlows/RotacionarCredencialNotaFlowsAction.php',
        'app/Actions/NotaFlows/EncerrarVinculoNotaFlowsAction.php',
    ];

    public function test_segredo_so_e_referenciado_por_classes_permitidas(): void
    {
        $conteudos = [];
        $raiz = realpath(app_path()) ?: app_path();

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz)) as $arquivo) {
            if (! $arquivo instanceof SplFileInfo || ! $arquivo->isFile() || $arquivo->getExtension() !== 'php') {
                continue;
            }

            $caminho = str_replace('\\', '/', $arquivo->getPathname());
            $relativo = ltrim(str_replace(str_replace('\\', '/', base_path()), '', $caminho), '/');
            $conteudos[$relativo] = (string) file_get_contents($arquivo->getPathname());
        }

        foreach (self::PERMITIDOS as $permitido) {
            $this->assertArrayHasKey($permitido, $conteudos, "Arquivo permitido ausente: {$permitido}.");
            $this->assertStringContainsString(
                'credencial_secret',
                $conteudos[$permitido],
                "Arquivo permitido sem uso de credencial_secret: {$permitido}.",
            );
        }

        $this->assertSame([], $this->violacoes($conteudos));
    }

    public function test_guard_reprova_arquivo_fora_da_allow_list(): void
    {
        $this->assertSame(
            ['app/Http/Controllers/Platform/VenueNotaFlowsController.php'],
            $this->violacoes([
                'app/Http/Controllers/Platform/VenueNotaFlowsController.php' => '<?php // credencial_secret',
                'app/Models/NotaFlowsOrganizacao.php' => '<?php // credencial_secret',
                'app/Models/Tenant/Venue.php' => '<?php // sem segredo',
            ]),
        );
    }

    /**
     * @param  array<string, string>  $conteudos
     * @return list<string>
     */
    private function violacoes(array $conteudos): array
    {
        $violacoes = [];

        foreach ($conteudos as $caminho => $conteudo) {
            if (str_contains($conteudo, 'credencial_secret') && ! in_array($caminho, self::PERMITIDOS, true)) {
                $violacoes[] = $caminho;
            }
        }

        sort($violacoes);

        return $violacoes;
    }
}
