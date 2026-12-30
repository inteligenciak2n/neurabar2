<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Sincronização autoritativa da FiscalNote com transições monotônicas (T6.5, D5, D7, D8, D9).
 *
 * Referência do plano: SincronizarFiscalNoteActionTest.
 */
class SincronizarFiscalNoteActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function action(): SincronizarFiscalNoteAction
    {
        return $this->app->make(SincronizarFiscalNoteAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{venue: Venue, nota: FiscalNote, referencia: string}
     */
    private function prepararNota(array $overrides = [], bool $comWebhook = false): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $nota = $this->criarNota($venue, $atendimento, array_merge([
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'status_provedor' => 'pendente',
            'enviada_em' => now(),
            'tentativas_sync' => 0,
        ], $overrides));

        if ($comWebhook) {
            $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
            $vinculo->forceFill(['webhook_estado' => NotaFlowsWebhookEstado::Ativo])->save();
        }

        return ['venue' => $venue, 'nota' => $nota, 'referencia' => $referencia];
    }

    /**
     * @param  array<string, mixed>  $extras
     */
    private function responder(string $referencia, string $estado, array $extras = []): void
    {
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => array_merge([
                'referencia' => $referencia,
                'estado' => $estado,
                'ambiente' => 'homologacao',
            ], $extras),
        ]));
    }

    public function test_pendente_vira_autorizada_com_dados_fiscais(): void
    {
        $ctx = $this->prepararNota();

        $this->responder($ctx['referencia'], 'autorizada', [
            'chave_acesso' => str_repeat('9', 44),
            'numero' => 77,
            'protocolo' => '135240000000777',
            'codigo_status' => 100,
            'motivo' => 'Autorizado o uso da NF-e',
            'autorizada_em' => '2026-12-29T11:00:00-03:00',
            'cancelada_em' => null,
            'documentos' => ['xml' => true, 'pdf' => true],
        ]);

        $resultado = $this->action()->execute($ctx['referencia'], 'webhook');

        $this->assertNotNull($resultado);
        $nota = $resultado->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
        $this->assertSame(str_repeat('9', 44), $nota->chave_acesso);
        $this->assertSame(77, $nota->numero);
        $this->assertSame('135240000000777', $nota->protocolo);
        $this->assertSame(100, $nota->codigo_status);
        $this->assertSame('Autorizado o uso da NF-e', $nota->motivo_provedor);
        $this->assertNotNull($nota->autorizada_em);
        $this->assertTrue($nota->documento_xml);
        $this->assertTrue($nota->documento_pdf);
        $this->assertSame('autorizada', $nota->status_provedor);
        $this->assertNotNull($nota->sincronizada_em);
        $this->assertNull($nota->proxima_sincronizacao_em);
        $this->assertSame(0, $nota->tentativas_sync);

        $auditoria = AuditLog::query()->where('action', 'fiscal_note.sincronizada')->firstOrFail();
        $this->assertEquals([
            'estado' => 'pendente',
            'status_provedor' => 'pendente',
        ], $auditoria->before);
        $this->assertEquals([
            'estado' => 'autorizada',
            'status_provedor' => 'autorizada',
        ], $auditoria->after);
    }

    public function test_rejeitada_grava_motivo_e_codigo_status(): void
    {
        $ctx = $this->prepararNota();

        $this->responder($ctx['referencia'], 'rejeitada', [
            'codigo_status' => 204,
            'motivo' => 'Rejeição: Duplicidade de NF-e',
        ]);

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Rejeitada, $nota->estado);
        $this->assertSame('Rejeição: Duplicidade de NF-e', $nota->motivo_provedor);
        $this->assertSame(204, $nota->codigo_status);
        $this->assertNull($nota->proxima_sincronizacao_em);
    }

    public function test_motivo_de_gate_e_gravado_do_get(): void
    {
        $ctx = $this->prepararNota();
        $motivo = 'producao_desabilitada: chave global de produção desligada';

        $this->responder($ctx['referencia'], 'erro', [
            'ambiente' => 'producao',
            'motivo' => $motivo,
            'codigo_status' => 500,
        ]);

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Erro, $nota->estado);
        $this->assertSame('producao', $nota->ambiente);
        $this->assertSame($motivo, $nota->motivo_provedor);
    }

    public function test_em_contingencia_nao_e_terminal_e_reagenda(): void
    {
        $ctx = $this->prepararNota();

        $this->responder($ctx['referencia'], 'em_contingencia');

        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertSame(FiscalNoteEstado::EmContingencia, $nota->estado);
        $this->assertFalse($nota->estado->terminalDoProvedor());
        $this->assertNotNull($nota->proxima_sincronizacao_em);
        $this->assertLessThanOrEqual(1800, (int) now()->diffInSeconds($nota->proxima_sincronizacao_em, false));
    }

    public function test_http_fora_da_transacao_e_aplicacao_sob_lock(): void
    {
        $ctx = $this->prepararNota();
        $this->responder($ctx['referencia'], 'autorizada');

        $niveis = [];
        $fakeInterno = $this->fake;

        $decorador = new class($fakeInterno, $niveis) implements NotaFlowsContract
        {
            /** @var list<int> */
            public array $niveis = [];

            public function __construct(
                private readonly NotaFlowsContract $interno,
                array &$niveis,
            ) {
                $this->niveis = &$niveis;
            }

            public function status(): array
            {
                return $this->interno->status();
            }

            public function listarOrganizacoesDoRevendedor(): array
            {
                return $this->interno->listarOrganizacoesDoRevendedor();
            }

            public function baixar(NotaFlowsPrincipal $principal, string $caminho, array $tiposAceitos, int $maxBytes): NotaFlowsArquivo
            {
                return $this->interno->baixar($principal, $caminho, $tiposAceitos, $maxBytes);
            }

            public function enviar(
                NotaFlowsPrincipal $principal,
                string $metodo,
                string $caminho,
                array $corpo = [],
                ?string $chaveIdempotencia = null,
                array $consulta = [],
                array $multipart = [],
            ): NotaFlowsResposta {
                $this->niveis[] = DB::connection('operation_default_1')->transactionLevel();

                return $this->interno->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $decorador);
        $nivelBase = DB::connection('operation_default_1')->transactionLevel();

        DB::connection('operation_default_1')->flushQueryLog();
        DB::connection('operation_default_1')->enableQueryLog();

        $this->action()->execute($ctx['referencia'], 'webhook');

        $this->assertSame([$nivelBase], $decorador->niveis);

        $queries = array_column(DB::connection('operation_default_1')->getQueryLog(), 'query');
        $sobLock = array_filter(
            $queries,
            static fn (string $sql): bool => str_contains(strtolower($sql), 'fiscal_notes')
                && str_contains(strtolower($sql), 'for update'),
        );

        $this->assertNotEmpty($sobLock, 'A aplicação do estado deveria usar SELECT ... FOR UPDATE.');
    }

    public function test_duas_sincronizacoes_concorrentes_nao_regridem(): void
    {
        $ctx = $this->prepararNota();

        $this->responder($ctx['referencia'], 'autorizada', ['documentos' => ['xml' => true, 'pdf' => true]]);
        $this->action()->execute($ctx['referencia'], 'webhook');

        $this->responder($ctx['referencia'], 'pendente');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
    }

    public function test_backoff_exponencial_e_tetos_por_estado(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $ctx = $this->prepararNota(['enviada_em' => $agora]);

        $this->responder($ctx['referencia'], 'em_contingencia');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();
        $this->assertSame(0, $nota->tentativas_sync);
        $this->assertTrue($nota->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(60)));

        $this->responder($ctx['referencia'], 'em_contingencia');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();
        $this->assertSame(1, $nota->tentativas_sync);
        $this->assertTrue($nota->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(120)));

        $this->responder($ctx['referencia'], 'em_contingencia');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();
        $this->assertSame(2, $nota->tentativas_sync);
        $this->assertTrue($nota->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(240)));

        $nota->forceFill(['tentativas_sync' => 5])->save();
        $this->responder($ctx['referencia'], 'em_contingencia');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();
        $this->assertTrue($nota->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(1800)));

        // Teto sem webhook ativo: 300 s.
        $ctx2 = $this->prepararNota(['enviada_em' => $agora, 'tentativas_sync' => 5]);
        $this->responder($ctx2['referencia'], 'pendente');
        $nota2 = $this->action()->execute($ctx2['referencia'], 'polling')->fresh();
        $this->assertTrue($nota2->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(300)));

        // Teto com webhook ativo: 3600 s.
        $ctx3 = $this->prepararNota(['enviada_em' => $agora, 'tentativas_sync' => 10], true);
        $this->responder($ctx3['referencia'], 'pendente');
        $nota3 = $this->action()->execute($ctx3['referencia'], 'polling')->fresh();
        $this->assertTrue($nota3->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(3600)));

        // Teto de indeterminada: 3600 s.
        $ctx4 = $this->prepararNota([
            'enviada_em' => $agora,
            'tentativas_sync' => 10,
            'estado' => FiscalNoteEstado::Indeterminada,
        ]);
        $this->responder($ctx4['referencia'], 'indeterminada');
        $nota4 = $this->action()->execute($ctx4['referencia'], 'polling')->fresh();
        $this->assertSame(FiscalNoteEstado::Indeterminada, $nota4->estado);
        $this->assertTrue($nota4->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(3600)));
    }

    public function test_vida_maxima_expira_polling(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $ctx = $this->prepararNota(['enviada_em' => $agora->copy()->subDays(7)->subSecond()]);
        $this->responder($ctx['referencia'], 'pendente');

        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertNotNull($nota->sincronizacao_expirada_em);
        $this->assertNull($nota->proxima_sincronizacao_em);
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
    }

    public function test_referencia_desconhecida_retorna_null_sem_http(): void
    {
        $this->criarVenueComFiscal();

        $resultado = $this->action()->execute((string) Str::uuid(), 'webhook');

        $this->assertNull($resultado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_estado_desconhecido_nao_altera_estado(): void
    {
        $ctx = $this->prepararNota();

        $this->responder($ctx['referencia'], 'xyz');

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame('estado_provedor_desconhecido', $nota->sincronizacao_erro_codigo);
    }

    public function test_conflito_terminal_mantem_estado_e_loga_critico(): void
    {
        $ctx = $this->prepararNota([
            'estado' => FiscalNoteEstado::Autorizada,
            'chave_acesso' => str_repeat('8', 44),
        ]);

        Log::spy();

        $this->responder($ctx['referencia'], 'rejeitada', [
            'codigo_status' => 204,
            'motivo' => 'Rejeição',
        ]);

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
        $this->assertSame(str_repeat('8', 44), $nota->chave_acesso);

        Log::shouldHaveReceived('critical')
            ->withArgs(function (string $mensagem, array $contexto): bool {
                $this->assertSame('notaflows.sincronizacao.conflito_terminal', $mensagem);
                $this->assertSame('autorizada', $contexto['estado_local'] ?? null);
                $this->assertSame('rejeitada', $contexto['estado_provedor'] ?? null);

                return true;
            })
            ->once();
    }

    public function test_nao_regride_estado_terminal(): void
    {
        $ctx = $this->prepararNota([
            'estado' => FiscalNoteEstado::Autorizada,
            'chave_acesso' => str_repeat('7', 44),
            'numero' => 10,
            'documento_xml' => true,
            'documento_pdf' => true,
        ]);

        $this->responder($ctx['referencia'], 'pendente');

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
        $this->assertSame(str_repeat('7', 44), $nota->chave_acesso);
        $this->assertSame(10, $nota->numero);
    }

    public function test_vinculo_inoperavel_propaga_e_nao_altera(): void
    {
        $ctx = $this->prepararNota();

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $ctx['venue']->id)->firstOrFail();
        $vinculo->forceFill(['estado' => NotaFlowsVinculoEstado::Suspenso])->save();

        try {
            $this->action()->execute($ctx['referencia'], 'webhook');
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $this->assertSame(FiscalNoteEstado::Pendente, $ctx['nota']->fresh()->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_erro_do_provedor_nao_altera_nada(): void
    {
        $ctx = $this->prepararNota();

        $this->fake->responder('GET', '/v1/nfce/'.$ctx['referencia'], new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($ctx['referencia'], 'polling');
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertNull($nota->sincronizada_em);
    }
}
