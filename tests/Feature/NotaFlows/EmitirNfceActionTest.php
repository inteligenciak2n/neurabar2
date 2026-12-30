<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\EmitirNfceAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Product;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Orders\Attendance;
use App\Models\Orders\OrderItem;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlows\ExecutarNoContextoDoVenue;
use Illuminate\Log\Logger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Emissão idempotente por job (T5.5, D3, D4, D10, D12).
 *
 * Referência do plano: EmitirNfceActionTest.
 */
class EmitirNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @return array{venue: Venue, attendance: Attendance, nota: FiscalNote, item: OrderItem}
     */
    private function preparar(): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);
        $item = OrderItem::query()
            ->where('order_id', $atendimento->orders()->first()->id)
            ->firstOrFail();

        return ['venue' => $venue, 'attendance' => $atendimento, 'nota' => $nota, 'item' => $item];
    }

    public function test_emissao_feliz_marca_pendente_com_referencia(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();

        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame($referencia, $nota->referencia);
        $this->assertSame('homologacao', $nota->ambiente);
        $this->assertSame('pendente', $nota->status_provedor);
        $this->assertNull($nota->motivo_codigo);
        $this->assertSame(1, $nota->tentativa);
        $this->assertSame(1, $nota->tentativas_envio);
        $this->assertNotNull($nota->enviada_em);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/nfce', $requisicoes[0]['caminho']);
        $this->assertSame(
            sprintf('%s:%s:1', $ctx['venue']->id, $ctx['attendance']->id),
            $requisicoes[0]['chaveIdempotencia'],
        );
    }

    public function test_emissao_define_dica_de_sincronizacao(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        $agora = Carbon::parse('2026-12-29 09:00:00');
        Carbon::setTestNow($agora);

        try {
            EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

            $nota = $ctx['nota']->fresh();
            $this->assertNotNull($nota->proxima_sincronizacao_em);
            $this->assertTrue($nota->proxima_sincronizacao_em->equalTo($nota->enviada_em->copy()->addSeconds(120)));

            $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $ctx['venue']->id)->firstOrFail();
            $this->assertNotNull($vinculo->proxima_sincronizacao_em);
            $this->assertTrue($vinculo->proxima_sincronizacao_em->equalTo($nota->proxima_sincronizacao_em));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_snapshot_gravado_uma_vez(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $itemAposPrimeira = $ctx['item']->fresh();
        $this->assertNotNull($itemAposPrimeira->fiscal_snapshot);
        $this->assertNotNull($itemAposPrimeira->fiscal_snapshot_gravado_em);
        $gravadoEm = $itemAposPrimeira->fiscal_snapshot_gravado_em->toIso8601String();
        $this->assertSame(FiscalNoteEstado::Aguardando, $ctx['nota']->fresh()->estado);

        $this->travel(5)->seconds();

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $this->assertSame(FiscalNoteEstado::Pendente, $ctx['nota']->fresh()->estado);
        $itemAposSegunda = $ctx['item']->fresh();
        $this->assertSame($gravadoEm, $itemAposSegunda->fiscal_snapshot_gravado_em->toIso8601String());
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_retry_reenvia_o_mesmo_corpo_e_a_mesma_chave(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);
        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
        $this->assertSame(FiscalNoteEstado::Pendente, $ctx['nota']->fresh()->estado);
        $this->assertSame($referencia, $ctx['nota']->fresh()->referencia);
    }

    public function test_edicao_do_catalogo_nao_altera_o_corpo_do_reenvio(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $produtoId = $ctx['item']->product_id;
        Product::query()->whereKey($produtoId)->update(['ncm' => '22030000']);

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('21069090', $requisicoes[0]['corpo']['itens'][0]['ncm']);
        $this->assertSame('21069090', $requisicoes[1]['corpo']['itens'][0]['ncm']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
    }

    public function test_documento_invalido_bloqueia_sem_http(): void
    {
        $ctx = $this->preparar();
        Attendance::query()->whereKey($ctx['attendance']->id)->update(['customer_document' => '12345678901']);

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Bloqueada, $nota->estado);
        $this->assertSame('documento_consumidor_invalido', $nota->motivo_codigo);
        $this->assertNull($nota->motivo_detalhe);
        $this->assertCount(0, $this->fake->requisicoes());
        $this->assertStringNotContainsString('12345678901', (string) json_encode($nota->toArray()));
    }

    public function test_payload_gravado_contem_destinatario_e_replay_usa_o_mesmo_corpo(): void
    {
        $venue = $this->criarVenueComFiscal();
        $attendance = $this->criarComandaFechadaPaga($venue);
        $attendance->update(['customer_document' => '52998224725']);
        $nota = $this->criarNota($venue, $attendance);
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($venue->id, $nota->id);

        $nota = $nota->fresh();
        $this->assertSame(['documento' => '52998224725', 'indicador_ie' => 9], $nota->payload['destinatario']);
        $hashAntes = $nota->payload_hash;

        $attendance->update(['customer_document' => '11222333000181']);

        EmitirNfceJob::dispatch($venue->id, $nota->id);

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame($hashAntes, $nota->payload_hash);
        $this->assertSame(['documento' => '52998224725', 'indicador_ie' => 9], $nota->payload['destinatario']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
        $this->assertSame('52998224725', $requisicoes[1]['corpo']['destinatario']['documento']);
    }

    public function test_dois_workers_enviam_uma_vez(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        $disparouSegundo = false;
        $contrato = new class($this->fake, function () use (&$disparouSegundo, $ctx): void {
            if ($disparouSegundo) {
                return;
            }

            $disparouSegundo = true;
            app(EmitirNfceAction::class)->execute($ctx['nota']->id);
        }) implements NotaFlowsContract
        {

            private bool $jaDisparou = false;

            public function __construct(
                private readonly FakeNotaFlowsClient $destino,
                private readonly \Closure $aoPrimeiroEnvio,
            ) {}

            public function status(): array
            {
                return $this->destino->status();
            }

            public function listarOrganizacoesDoRevendedor(): array
            {
                return $this->destino->listarOrganizacoesDoRevendedor();
            }

            public function baixar(
                NotaFlowsPrincipal $principal,
                string $caminho,
                array $tiposAceitos,
                int $maxBytes,
            ): NotaFlowsArquivo {
                return $this->destino->baixar($principal, $caminho, $tiposAceitos, $maxBytes);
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
                if (! $this->jaDisparou && strtoupper($metodo) === 'POST' && $caminho === '/v1/nfce') {
                    $this->jaDisparou = true;
                    ($this->aoPrimeiroEnvio)();
                }

                return $this->destino->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $contrato);

        app(EmitirNfceAction::class)->execute($ctx['nota']->id);

        $this->assertTrue($disparouSegundo);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame(FiscalNoteEstado::Pendente, $ctx['nota']->fresh()->estado);
    }

    public function test_replay_do_provedor_nao_duplica(): void
    {
        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia, true));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame($referencia, $nota->referencia);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_sem_vinculo_bloqueia_sem_chamar_o_provedor(): void
    {
        $venue = $this->criarVenueComFiscal(comVinculo: false);
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);

        EmitirNfceJob::dispatch($venue->id, $nota->id);

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Bloqueada, $nota->estado);
        $this->assertSame('vinculo_indisponivel', $nota->motivo_codigo);
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_catalogo_incompleto_nao_grava_snapshot_nem_chama(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: ['ncm_padrao' => null]);
        $produtoSemFiscal = Product::factory()->create();
        $atendimento = $this->criarComandaFechadaPaga($venue, ['produto' => $produtoSemFiscal]);
        $nota = $this->criarNota($venue, $atendimento);
        $item = OrderItem::query()->where('order_id', $atendimento->orders()->first()->id)->firstOrFail();

        EmitirNfceJob::dispatch($venue->id, $nota->id);

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Bloqueada, $nota->estado);
        $this->assertSame('catalogo_fiscal_incompleto', $nota->motivo_codigo);
        $this->assertNotEmpty($nota->motivo_detalhe['pendencias'] ?? []);
        $this->assertNull($item->fresh()->fiscal_snapshot);
        $this->assertNull($nota->payload);
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_403_inadimplencia_vira_estado_visivel(): void
    {
        $ctx = $this->preparar();
        $chaveOriginal = $ctx['nota']->chave_idempotencia;

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 emissao_bloqueada_por_inadimplencia: fatura em aberto.',
            403,
            'emissao_bloqueada_por_inadimplencia',
            'titulo',
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::BloqueadaProvedor, $nota->estado);
        $this->assertSame('emissao_bloqueada_por_inadimplencia', $nota->motivo_codigo);
        $this->assertSame($chaveOriginal, $nota->chave_idempotencia);
        $this->assertSame(1, $nota->tentativa);
        $this->assertNotNull($nota->payload);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function codigos403Provider(): array
    {
        return [
            'teto' => ['teto_de_consumo_atingido'],
            'suspenso' => ['revendedor_suspenso'],
            'encerrado' => ['revendedor_encerrado'],
        ];
    }

    #[DataProvider('codigos403Provider')]
    public function test_403_codigos_do_provedor_sao_preservados(string $codigo): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 '.$codigo.': bloqueio.',
            403,
            $codigo,
            'titulo',
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::BloqueadaProvedor, $nota->estado);
        $this->assertSame($codigo, $nota->motivo_codigo);
    }

    public function test_403_desconhecido_vira_acesso_negado(): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 codigo_novo: bloqueio.',
            403,
            'codigo_novo_desconhecido',
            'titulo',
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::BloqueadaProvedor, $nota->estado);
        $this->assertSame('acesso_negado', $nota->motivo_codigo);
    }

    public function test_422_vira_recusada_com_erros_sanitizados(): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsValidacaoException(
            'NotaFlows 422 troco_sem_pagamento_dinheiro: dados inválidos.',
            422,
            'troco_sem_pagamento_dinheiro',
            'titulo',
            'CORPO-CRU-SENTINELA',
            [
                'troco' => [str_repeat('x', 300)],
                'pagamentos' => ['formato inválido'],
            ],
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Recusada, $nota->estado);
        $this->assertSame('troco_sem_pagamento_dinheiro', $nota->motivo_codigo);

        $erros = $nota->motivo_detalhe['erros'] ?? [];
        $this->assertNotEmpty($erros);
        $this->assertLessThanOrEqual(10, count($erros));

        foreach ($erros as $erro) {
            $this->assertArrayHasKey('campo', $erro);
            $this->assertArrayHasKey('mensagem', $erro);
            $this->assertLessThanOrEqual(200, mb_strlen($erro['mensagem']));
        }

        $this->assertStringNotContainsString('CORPO-CRU-SENTINELA', json_encode($nota->motivo_detalhe));
    }

    public function test_409_reutilizada_nao_e_repetida(): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsConflitoException(
            'NotaFlows 409 chave_idempotencia_reutilizada: conflito.',
            409,
            'chave_idempotencia_reutilizada',
            'titulo',
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);
        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Recusada, $nota->estado);
        $this->assertSame('chave_idempotencia_reutilizada', $nota->motivo_codigo);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_erro_transitorio_relanca_e_esgota_em_falhou(): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));

        $action = app(EmitirNfceAction::class);

        try {
            app(ExecutarNoContextoDoVenue::class)->executar($ctx['venue'], fn () => $action->execute($ctx['nota']->id));
            $this->fail('Deveria relançar a exceção transitória.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame(503, $e->status());
        }

        $nota = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->estado);
        $this->assertNotNull($nota->payload);
        $this->assertSame(1, $nota->tentativas_envio);

        (new EmitirNfceJob($ctx['venue']->id, $ctx['nota']->id))->failed(new RuntimeException('esgotado'));

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Falhou, $nota->estado);
        $this->assertSame('emissao_esgotada', $nota->motivo_codigo);
    }

    public function test_2xx_sem_referencia_nao_marca_pendente(): void
    {
        $ctx = $this->preparar();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(202, [
            'dados' => ['estado' => 'pendente'],
        ]));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $nota = $ctx['nota']->fresh();
        $this->assertNotSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->estado);
        $this->assertNull($nota->referencia);
        $this->assertNotNull($nota->payload);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_payload_adulterado_bloqueia(): void
    {
        $ctx = $this->preparar();
        $nota = $ctx['nota'];

        $nota->forceFill([
            'payload' => ['emitente' => (string) Str::uuid(), 'serie' => 1],
            'payload_hash' => str_repeat('a', 64),
        ])->save();

        EmitirNfceJob::dispatch($ctx['venue']->id, $nota->id);

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Bloqueada, $nota->estado);
        $this->assertSame('payload_adulterado', $nota->motivo_codigo);
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_403_nao_dispara_nova_chave_nem_outra_rota(): void
    {
        $ctx = $this->preparar();
        $chave = $ctx['nota']->chave_idempotencia;

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 emissao_bloqueada_por_inadimplencia: fatura em aberto.',
            403,
            'emissao_bloqueada_por_inadimplencia',
            'titulo',
        ));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('/v1/nfce', $requisicoes[0]['caminho']);
        $this->assertSame($chave, $requisicoes[0]['chaveIdempotencia']);

        $nota = $ctx['nota']->fresh();
        $this->assertSame(1, $nota->tentativa);
        $this->assertSame($chave, $nota->chave_idempotencia);
    }

    public function test_logs_nao_contem_payload_nem_segredo(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $ctx = $this->preparar();
        $referencia = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($ctx['venue']->id, $ctx['nota']->id);

        $mensagens = [];

        foreach ($handler->getRecords() as $record) {
            $mensagens[] = $record->message.' '.json_encode($record->context);
        }

        $tudo = implode("\n", $mensagens);

        $this->assertStringContainsString('notaflows.emissao.enviada', $tudo);
        $this->assertStringContainsString((string) $ctx['nota']->id, $tudo);

        foreach ([
            '21069090', 'SEGREDO-VINCULO-XYZ', 'valor_total', 'emitente', 'payload', 'chave_idempotencia',
        ] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $tudo);
        }

        $encontrou = false;

        foreach ($handler->getRecords() as $record) {
            if ($record->message === 'notaflows.emissao.enviada') {
                $encontrou = true;
                $this->assertArrayHasKey('venue_id', $record->context);
                $this->assertArrayHasKey('fiscal_note_id', $record->context);
                $this->assertArrayHasKey('estado', $record->context);
                $this->assertArrayHasKey('codigo', $record->context);
                $this->assertArrayHasKey('status_http', $record->context);
            }
        }

        $this->assertTrue($encontrou);
    }
}
