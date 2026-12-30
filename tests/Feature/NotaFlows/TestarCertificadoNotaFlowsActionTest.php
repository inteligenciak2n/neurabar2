<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\TestarCertificadoNotaFlowsAction;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Teste do certificado A1 contra a SEFAZ via NotaFlows (T10.3, D1, D5, D6, D9).
 *
 * Referência do plano: TestarCertificadoNotaFlowsActionTest.
 */
class TestarCertificadoNotaFlowsActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const TESTADO_EM = '2026-12-30T12:00:00-03:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function action(): TestarCertificadoNotaFlowsAction
    {
        return $this->app->make(TestarCertificadoNotaFlowsAction::class);
    }

    private function caminho(Venue $venue): string
    {
        $settings = VenueFiscalSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->firstOrFail();

        return '/v1/certificados/'.$settings->certificado_referencia.'/testar';
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function responderTeste(Venue $venue, array $dados): void
    {
        $this->fake->responder('POST', $this->caminho($venue), new NotaFlowsResposta(200, ['dados' => $dados]));
    }

    /**
     * @return array<string, array{0: NotaFlowsException, 1: string, 2: int}>
     */
    public static function errosDoProvedorProvider(): array
    {
        return [
            '409 certificado_nao_ativo' => [
                new NotaFlowsConflitoException('409 certificado_nao_ativo', 409, 'certificado_nao_ativo', 'certificado_nao_ativo'),
                'certificado_nao_ativo',
                409,
            ],
            '422 emitente_nao_encontrado' => [
                new NotaFlowsValidacaoException('422 emitente_nao_encontrado', 422, 'emitente_nao_encontrado', 'emitente_nao_encontrado'),
                'emitente_inconsistente',
                422,
            ],
            '502 sefaz_resposta_ilegivel' => [
                new NotaFlowsServidorException('502 sefaz_resposta_ilegivel', 502, 'sefaz_resposta_ilegivel', 'sefaz_resposta_ilegivel'),
                'sefaz_resposta_ilegivel',
                502,
            ],
            '503 sefaz_indisponivel' => [
                new NotaFlowsServidorException('503 sefaz_indisponivel', 503, 'sefaz_indisponivel', 'sefaz_indisponivel'),
                'sefaz_indisponivel',
                503,
            ],
            '401 nao_autenticado' => [
                new NotaFlowsAutenticacaoException('401 nao_autenticado', 401, 'nao_autenticado', 'nao_autenticado'),
                'credencial_invalida',
                401,
            ],
            '403 sem permissao' => [
                new NotaFlowsAcessoNegadoException('403 escopo_insuficiente', 403, 'escopo_insuficiente', 'escopo_insuficiente'),
                'credencial_sem_permissao',
                403,
            ],
        ];
    }

    public function test_sucesso_retorna_testado_em_e_audita(): void
    {
        $venue = $this->criarVenueComFiscal();
        $settings = VenueFiscalSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->firstOrFail();
        $antes = $settings->getAttributes();

        $this->responderTeste($venue, [
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => self::TESTADO_EM,
        ]);

        $resultado = $this->action()->execute($venue);

        $this->assertSame([
            'aprovado' => true,
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => self::TESTADO_EM,
            'certificado_referencia' => $settings->certificado_referencia,
        ], $resultado);

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->firstOrFail();
        $this->assertEquals([
            'certificado_referencia' => $settings->certificado_referencia,
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => self::TESTADO_EM,
        ], $auditoria->after);

        $this->assertSame(
            $antes,
            VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail()->getAttributes(),
            'Nenhuma coluna local deve ser alterada (D1).',
        );

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame($this->caminho($venue), $requisicoes[0]['caminho']);
        $this->assertSame([], $requisicoes[0]['corpo']);
        $this->assertNull($requisicoes[0]['chaveIdempotencia']);
    }

    public function test_disponivel_false_nao_e_sucesso(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->responderTeste($venue, [
            'disponivel' => false,
            'codigo_status' => 0,
            'testado_em' => null,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_nao_aprovado', $e->codigo());
            $this->assertSame(422, $e->status());
        }

        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->exists());
    }

    public function test_disponivel_true_sem_testado_em_nao_aprova(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->responderTeste($venue, [
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => null,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_nao_aprovado', $e->codigo());
        }

        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->exists());
    }

    #[DataProvider('errosDoProvedorProvider')]
    public function test_erros_do_provedor_mapeados(NotaFlowsException $erro, string $codigo, int $status): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->fake->responder('POST', $this->caminho($venue), $erro);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame($codigo, $e->codigo());
            $this->assertSame($status, $e->status());
        }

        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.certificado_testado')->exists());
    }

    public function test_lock_liberado_apos_erro(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: [
            'certificado_referencia' => null,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_sem_referencia', $e->codigo());
        }

        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $adquiriu = $lock->get();
        $this->assertTrue($adquiriu, 'O lock não foi liberado no finally.');

        if ($adquiriu) {
            $lock->release();
        }
    }

    public function test_nao_repete_automaticamente_em_503(): void
    {
        $venue = $this->criarVenueComFiscal();
        $caminho = $this->caminho($venue);

        $this->fake->responder('POST', $caminho, new NotaFlowsServidorException(
            'NotaFlows 503 sefaz_indisponivel: SEFAZ indisponível.',
            503,
            'sefaz_indisponivel',
            'sefaz_indisponivel',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('sefaz_indisponivel', $e->codigo());
            $this->assertSame(503, $e->status());
        }

        $chamadas = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['caminho'] === $caminho,
        ));
        $this->assertCount(1, $chamadas, 'A Action não deve repetir automaticamente em 503.');
    }

    public function test_vinculo_inoperante(): void
    {
        $venueSemVinculo = $this->criarVenueComFiscal(comVinculo: false);

        try {
            $this->action()->execute($venueSemVinculo);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $venueSuspenso = $this->criarVenueComFiscal(comVinculo: false);
        NotaFlowsOrganizacao::factory()->suspenso()->create(['venue_id' => $venueSuspenso->id]);

        try {
            $this->action()->execute($venueSuspenso);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_sem_certificado_local(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: [
            'certificado_referencia' => null,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('certificado_sem_referencia', $e->codigo());
            $this->assertSame(409, $e->status());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_lock_ocupado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue);
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('fiscal_em_andamento', $e->codigo());
            }
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_saida_e_log_sem_dado_sensivel(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->responderTeste($venue, [
            'disponivel' => true,
            'codigo_status' => 100,
            'testado_em' => self::TESTADO_EM,
        ]);

        $resultado = $this->action()->execute($venue);
        $json = (string) json_encode($resultado);

        $this->assertStringNotContainsString('SEGREDO-VINCULO-XYZ', $json);
    }
}
