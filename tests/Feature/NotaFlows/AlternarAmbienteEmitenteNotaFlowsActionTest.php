<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AlternarAmbienteEmitenteNotaFlowsAction;
use App\Enums\AmbienteFiscal;
use App\Enums\FiscalNoteEstado;
use App\Enums\GatilhoEmissao;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Alternância de ambiente do emitente com gate local e auditoria (T10.4, D2–D4, D9).
 *
 * Referência do plano: AlternarAmbienteEmitenteNotaFlowsActionTest.
 */
class AlternarAmbienteEmitenteNotaFlowsActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const CNPJ_DIGITOS = '11222333000181';

    private const TESTADO_EM = '2026-12-30T12:00:00-03:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function action(): AlternarAmbienteEmitenteNotaFlowsAction
    {
        return $this->app->make(AlternarAmbienteEmitenteNotaFlowsAction::class);
    }

    private function settings(Venue $venue): VenueFiscalSettings
    {
        return VenueFiscalSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->firstOrFail();
    }

    private function responderSituacao(
        Venue $venue,
        string $ambiente = 'homologacao',
        ?string $testadoEm = self::TESTADO_EM,
        bool $cscConfigurado = true,
        ?string $validoAte = null,
    ): void {
        $settings = $this->settings($venue);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->emitente_referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'ambiente' => $ambiente,
                'ativo' => true,
                'csc_configurado' => $cscConfigurado,
                'series' => [['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true]],
            ]],
        ]));

        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->certificado_referencia,
                'titular_cnpj' => self::CNPJ_DIGITOS,
                'valido_ate' => $validoAte ?? now()->addYear()->toDateString(),
                'estado' => 'ativo',
                'testado_em' => $testadoEm,
            ]],
        ]));
    }

    private function responderPatch(Venue $venue, string $ambiente, ?string $referencia = null): void
    {
        $settings = $this->settings($venue);

        $this->fake->responder('PATCH', '/v1/emitentes/'.$settings->emitente_referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia ?? $settings->emitente_referencia,
                'ambiente' => $ambiente,
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [],
            ],
        ]));
    }

    /**
     * @return list<array{principal: string, metodo: string, caminho: string, corpo: array<string, mixed>, chaveIdempotencia: ?string, consulta: array<string, mixed>, multipart: bool}>
     */
    private function patches(): array
    {
        return array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'PATCH',
        ));
    }

    public function test_ida_e_volta_completa(): void
    {
        $venue = $this->criarVenueComFiscal();
        $settings = $this->settings($venue);

        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'producao');

        $ida = $this->action()->execute($venue, AmbienteFiscal::Producao, true);

        $this->assertSame([
            'alterado' => true,
            'ambiente' => 'producao',
            'ambiente_anterior' => 'homologacao',
            'gatilhos_automaticos' => false,
            'notas_nao_enviadas' => 0,
        ], $ida);

        $this->responderSituacao($venue, 'producao');
        $this->responderPatch($venue, 'homologacao');

        $volta = $this->action()->execute($venue, AmbienteFiscal::Homologacao, false);

        $this->assertTrue($volta['alterado']);
        $this->assertSame('homologacao', $volta['ambiente']);
        $this->assertSame('producao', $volta['ambiente_anterior']);

        $patches = $this->patches();
        $this->assertCount(2, $patches);
        $this->assertSame('/v1/emitentes/'.$settings->emitente_referencia, $patches[0]['caminho']);
        $this->assertSame(['ambiente' => 'producao'], $patches[0]['corpo']);
        $this->assertSame(['ambiente' => 'homologacao'], $patches[1]['corpo']);
        $this->assertNull($patches[0]['chaveIdempotencia']);
        $this->assertNull($patches[1]['chaveIdempotencia']);

        $auditorias = AuditLog::query()
            ->where('action', 'notaflows.fiscal.ambiente_alterado')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $auditorias);
        $this->assertEquals(['ambiente' => 'homologacao'], $auditorias[0]->before);
        $this->assertEquals(['ambiente' => 'producao', 'confirmado' => true], $auditorias[0]->after);
        $this->assertEquals(['ambiente' => 'producao'], $auditorias[1]->before);
        $this->assertEquals(['ambiente' => 'homologacao', 'confirmado' => false], $auditorias[1]->after);
    }

    public function test_producao_exige_confirmacao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao');

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, false);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('ambiente_confirmacao_ausente', $e->codigo());
            $this->assertSame(422, $e->status());
        }

        $this->assertSame([], $this->patches());
        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    public function test_producao_recusada_sem_certificado_testado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao', testadoEm: null);

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('producao_checklist_incompleto', $e->codigo());
            $this->assertSame(409, $e->status());
        }

        $this->assertSame([], $this->patches());
        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    public function test_producao_recusada_sem_csc(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao', cscConfigurado: false);

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('producao_checklist_incompleto', $e->codigo());
            $this->assertSame(409, $e->status());
        }

        $this->assertSame([], $this->patches());
    }

    public function test_producao_recusada_com_certificado_vencido(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao', validoAte: now()->subDay()->toDateString());

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('producao_checklist_incompleto', $e->codigo());
            $this->assertSame(409, $e->status());
        }

        $this->assertSame([], $this->patches());
    }

    public function test_producao_recusada_quando_situacao_indisponivel(): void
    {
        $venue = $this->criarVenueComFiscal();

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
            $this->assertSame(503, $e->status());
        }

        $this->assertSame([], $this->patches());
        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    public function test_ja_no_ambiente_nao_chama_patch(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'producao');

        $resultado = $this->action()->execute($venue, AmbienteFiscal::Producao, true);

        $this->assertFalse($resultado['alterado']);
        $this->assertSame('producao', $resultado['ambiente']);
        $this->assertSame('producao', $resultado['ambiente_anterior']);
        $this->assertSame([], $this->patches());
        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    public function test_volta_para_homologacao_nao_depende_do_checklist(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'producao', testadoEm: null, cscConfigurado: false);
        $this->responderPatch($venue, 'homologacao');

        $resultado = $this->action()->execute($venue, AmbienteFiscal::Homologacao, false);

        $this->assertTrue($resultado['alterado']);
        $this->assertSame('homologacao', $resultado['ambiente']);
        $this->assertSame('producao', $resultado['ambiente_anterior']);

        $patches = $this->patches();
        $this->assertCount(1, $patches);
        $this->assertSame(['ambiente' => 'homologacao'], $patches[0]['corpo']);
    }

    public function test_resposta_com_ambiente_divergente(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'homologacao');

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsException.');
        } catch (NotaFlowsException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    /**
     * @return array<string, array{0: NotaFlowsException, 1: string, 2: int}>
     */
    public static function errosDoPatchProvider(): array
    {
        return [
            '403 acesso negado' => [
                new NotaFlowsAcessoNegadoException('403 escopo_insuficiente', 403, 'escopo_insuficiente', 'escopo_insuficiente'),
                'credencial_sem_permissao',
                403,
            ],
            '422 emitente_nao_encontrado' => [
                new NotaFlowsValidacaoException('422 emitente_nao_encontrado', 422, 'emitente_nao_encontrado', 'emitente_nao_encontrado'),
                'emitente_inconsistente',
                422,
            ],
            '409 certificado_nao_ativo' => [
                new NotaFlowsConflitoException('409 certificado_nao_ativo', 409, 'certificado_nao_ativo', 'certificado_nao_ativo'),
                'certificado_nao_ativo',
                409,
            ],
            '503 indisponivel' => [
                new NotaFlowsServidorException('503 servico_indisponivel', 503, 'servico_indisponivel', 'servico_indisponivel'),
                'provedor_indisponivel',
                503,
            ],
        ];
    }

    #[DataProvider('errosDoPatchProvider')]
    public function test_erros_do_patch_mapeados(NotaFlowsException $erro, string $codigo, int $status): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->responderSituacao($venue, 'homologacao');
        $this->fake->responder('PATCH', '/v1/emitentes/'.$this->settings($venue)->emitente_referencia, $erro);

        try {
            $this->action()->execute($venue, AmbienteFiscal::Producao, true);
            $this->fail('Esperava NotaFlowsException.');
        } catch (NotaFlowsException $e) {
            $this->assertSame($codigo, $e->codigo());
            $this->assertSame($status, $e->status());
        }

        $this->assertFalse(AuditLog::query()->where('action', 'notaflows.fiscal.ambiente_alterado')->exists());
    }

    public function test_lock_ocupado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue, AmbienteFiscal::Homologacao, false);
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('fiscal_em_andamento', $e->codigo());
            }
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_avisos_gatilhos_e_notas_nao_enviadas(): void
    {
        $venue = $this->criarVenueComFiscal();
        $outroVenue = Venue::factory()->create(['tax_id' => '99.999.999/0001-99', 'active' => true]);

        $settings = $this->settings($venue);
        $settings->forceFill([
            'nfce_gatilho_salao' => GatilhoEmissao::Automatico,
            'nfce_gatilho_delivery' => GatilhoEmissao::Manual,
        ])->save();

        $atendimento = $this->criarComandaFechadaPaga($venue);

        foreach ([
            FiscalNoteEstado::Aguardando,
            FiscalNoteEstado::Enviando,
            FiscalNoteEstado::Falhou,
            FiscalNoteEstado::Autorizada,
        ] as $indice => $estado) {
            $this->criarNota($venue, $atendimento, [
                'tentativa' => $indice + 1,
                'estado' => $estado,
            ]);
        }

        $atendimentoOutro = Attendance::factory()->closed()->create(['venue_id' => $outroVenue->id]);
        FiscalNote::factory()->create([
            'venue_id' => $outroVenue->id,
            'attendance_id' => $atendimentoOutro->id,
            'tentativa' => 1,
            'chave_idempotencia' => $outroVenue->id.':'.$atendimentoOutro->id.':1',
            'estado' => FiscalNoteEstado::Aguardando,
        ]);

        $this->responderSituacao($venue, 'homologacao');
        $this->responderPatch($venue, 'producao');

        $resultado = $this->action()->execute($venue, AmbienteFiscal::Producao, true);

        $this->assertTrue($resultado['alterado']);
        $this->assertTrue($resultado['gatilhos_automaticos']);
        $this->assertSame(3, $resultado['notas_nao_enviadas']);
    }
}
