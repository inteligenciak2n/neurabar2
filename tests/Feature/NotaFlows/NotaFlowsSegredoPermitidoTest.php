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

    public function test_acoes_fiscais_nao_persistem_arquivos(): void
    {
        $conteudos = $this->conteudosFiscais();

        $this->assertArrayHasKey('app/Actions/NotaFlows/CadastrarEmitenteNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Actions/NotaFlows/EnviarCertificadoNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Actions/NotaFlows/DefinirCscNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Actions/NotaFlows/ConsultarSituacaoFiscalNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Actions/NotaFlows/TestarCertificadoNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Actions/NotaFlows/AlternarAmbienteEmitenteNotaFlowsAction.php', $conteudos);
        $this->assertArrayHasKey('app/Http/Controllers/Settings/VenueFiscalController.php', $conteudos);

        $this->assertSame([], $this->violacoesArquivosFiscais($conteudos));
    }

    public function test_guard_de_arquivos_fiscais_reprova_store_e_log_sensivel(): void
    {
        $violacoes = $this->violacoesArquivosFiscais([
            'app/Actions/NotaFlows/FooFiscalAction.php' => "<?php\n\$x->store('a');\nStorage::put('b', 'c');\nLog::info('senha', ['x' => 1]);\n\$request->all();\n",
            'app/Actions/NotaFlows/BarFiscalAction.php' => "<?php\n// sem persistência nem log sensível\n",
        ]);

        $this->assertSame(['app/Actions/NotaFlows/FooFiscalAction.php'], array_keys($violacoes));
        $this->assertNotEmpty($violacoes['app/Actions/NotaFlows/FooFiscalAction.php']);
    }

    public function test_acoes_fiscais_usam_resolver(): void
    {
        $acoes = $this->acoesFiscais();

        $this->assertCount(6, $acoes);

        foreach ($acoes as $caminho => $conteudo) {
            $this->assertStringContainsString('NotaFlowsCredencialResolver', $conteudo, "{$caminho} não usa NotaFlowsCredencialResolver.");
            $this->assertStringContainsString('principalDoVenue(', $conteudo, "{$caminho} não obtém o principal do resolver.");
            $this->assertDoesNotMatchRegularExpression('/NotaFlowsPrincipal::delegado\s*\(/', $conteudo, "{$caminho} monta o principal à mão.");
        }

        $this->assertSame([], $this->violacoesResolver($acoes));
    }

    public function test_guard_de_resolver_reprova_principal_manual(): void
    {
        $violacoes = $this->violacoesResolver([
            'app/Actions/NotaFlows/FooFiscalAction.php' => '<?php NotaFlowsPrincipal::delegado($id, $secret);',
            'app/Actions/NotaFlows/BarFiscalAction.php' => '<?php use NotaFlowsCredencialResolver; $this->resolver->principalDoVenue($venue);',
        ]);

        $this->assertSame(['app/Actions/NotaFlows/FooFiscalAction.php'], $violacoes);
    }

    /**
     * Ações fiscais de configuração (fase-3) que falam com o provedor. As ações
     * do catálogo fiscal (fase-4) são locais e não usam credencial do provedor.
     *
     * @return array<string, string>
     */
    private function acoesFiscais(): array
    {
        $conteudos = [];
        $nomes = [
            'CadastrarEmitenteNotaFlowsAction.php',
            'EnviarCertificadoNotaFlowsAction.php',
            'DefinirCscNotaFlowsAction.php',
            'ConsultarSituacaoFiscalNotaFlowsAction.php',
            'TestarCertificadoNotaFlowsAction.php',
            'AlternarAmbienteEmitenteNotaFlowsAction.php',
        ];

        foreach ($nomes as $nome) {
            $arquivo = app_path('Actions/NotaFlows/'.$nome);

            if (! is_file($arquivo)) {
                continue;
            }

            $conteudos['app/Actions/NotaFlows/'.$nome] = (string) file_get_contents($arquivo);
        }

        ksort($conteudos);

        return $conteudos;
    }

    /**
     * @return array<string, string>
     */
    private function conteudosFiscais(): array
    {
        $conteudos = $this->acoesFiscais();
        $controller = app_path('Http/Controllers/Settings/VenueFiscalController.php');

        if (is_file($controller)) {
            $conteudos['app/Http/Controllers/Settings/VenueFiscalController.php'] = (string) file_get_contents($controller);
        }

        ksort($conteudos);

        return $conteudos;
    }

    /**
     * @param  array<string, string>  $conteudos
     * @return array<string, list<string>>
     */
    private function violacoesArquivosFiscais(array $conteudos): array
    {
        $proibidos = ['->store(', '->storeAs(', '->move(', 'Storage::', '$request->all()'];
        $violacoes = [];

        foreach ($conteudos as $caminho => $conteudo) {
            $motivos = [];

            foreach ($proibidos as $proibido) {
                if (str_contains($conteudo, $proibido)) {
                    $motivos[] = $proibido;
                }
            }

            foreach (preg_split('/\R/', $conteudo) ?: [] as $linha) {
                if (preg_match('/Log::.*(senha|pfx|csc|razao)/i', $linha) === 1) {
                    $motivos[] = 'Log com dado sensível';
                    break;
                }
            }

            if ($motivos !== []) {
                $violacoes[$caminho] = array_values(array_unique($motivos));
            }
        }

        ksort($violacoes);

        return $violacoes;
    }

    /**
     * @param  array<string, string>  $conteudos
     * @return list<string>
     */
    private function violacoesResolver(array $conteudos): array
    {
        $violacoes = [];

        foreach ($conteudos as $caminho => $conteudo) {
            $usaResolver = str_contains($conteudo, 'NotaFlowsCredencialResolver')
                && str_contains($conteudo, 'principalDoVenue(');
            $principalManual = preg_match('/NotaFlowsPrincipal::delegado\s*\(/', $conteudo) === 1;

            if (! $usaResolver || $principalManual) {
                $violacoes[] = $caminho;
            }
        }

        sort($violacoes);

        return $violacoes;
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
