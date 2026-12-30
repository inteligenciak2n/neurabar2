<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Actions\NotaFlows\SolicitarCancelamentoNfceAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Solicitação de cancelamento de NFC-e com idempotência e lock (T7.3, D2, D4, D8, D10, D12).
 *
 * Referência do plano: SolicitarCancelamentoNfceActionTest.
 */
class SolicitarCancelamentoNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const JUSTIFICATIVA = 'Cancelamento solicitado pelo operador da loja';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function action(): SolicitarCancelamentoNfceAction
    {
        return $this->app->make(SolicitarCancelamentoNfceAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{venue: Venue, nota: FiscalNote, referencia: string}
     */
    private function prepararNota(array $overrides = [], bool $comVinculo = true): array
    {
        $venue = $this->criarVenueComFiscal(comVinculo: $comVinculo);
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $nota = $this->criarNota($venue, $atendimento, array_merge([
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'autorizada_em' => now(),
            'enviada_em' => now()->subMinute(),
        ], $overrides));

        return ['venue' => $venue, 'nota' => $nota, 'referencia' => $referencia];
    }

    private function caminhoCancelamento(string $referencia): string
    {
        return '/v1/nfce/'.$referencia.'/cancelamento';
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function responderPostOk(string $referencia, array $dados = ['estado' => 'cancelada']): void
    {
        $this->fake->responder('POST', $this->caminhoCancelamento($referencia), new NotaFlowsResposta(200, [
            'dados' => $dados,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extras
     */
    private function responderGet(string $referencia, string $estado, array $extras = []): void
    {
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => array_merge([
                'referencia' => $referencia,
                'estado' => $estado,
                'ambiente' => 'homologacao',
                'documentos' => ['xml' => $estado === 'autorizada' || $estado === 'cancelada', 'pdf' => $estado === 'autorizada' || $estado === 'cancelada'],
            ], $extras),
        ]));
    }

    private function usuarioId(): string
    {
        return (string) Str::uuid();
    }

    public function test_sucesso_marca_solicitado_e_agenda_consulta(): void
    {
        $ctx = $this->prepararNota();

        $this->responderPostOk($ctx['referencia'], ['estado' => 'autorizada', 'campo_inesperado' => true]);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $usuarioId = $this->usuarioId();
        $resultado = $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $usuarioId);

        $this->assertSame(FiscalNoteEstado::Autorizada, $resultado->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $resultado->cancelamento_estado);
        $this->assertSame(1, $resultado->cancelamento_tentativa);
        $this->assertSame(
            sprintf('%s:%s:cancel:1', $ctx['venue']->id, $ctx['nota']->id),
            $resultado->cancelamento_chave_idempotencia,
        );
        $this->assertSame(self::JUSTIFICATIVA, $resultado->cancelamento_justificativa);
        $this->assertSame($usuarioId, $resultado->cancelamento_solicitada_por);
        $this->assertNotNull($resultado->cancelamento_solicitada_em);
        $this->assertNotNull($resultado->proxima_sincronizacao_em);

        $requisicoes = $this->fake->requisicoes();
        $posts = array_values(array_filter(
            $requisicoes,
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(1, $posts);
        $this->assertSame($this->caminhoCancelamento($ctx['referencia']), $posts[0]['caminho']);
        $this->assertSame(['justificativa' => self::JUSTIFICATIVA], $posts[0]['corpo']);
        $this->assertSame(
            sprintf('%s:%s:cancel:1', $ctx['venue']->id, $ctx['nota']->id),
            $posts[0]['chaveIdempotencia'],
        );
        $this->assertStringStartsWith('delegado:', $posts[0]['principal']);
    }

    public function test_http_fora_da_transacao_e_decisao_sob_lock(): void
    {
        $ctx = $this->prepararNota();
        $this->responderPostOk($ctx['referencia']);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $fakeInterno = $this->fake;
        $notaId = (string) $ctx['nota']->id;
        $niveis = [];
        $estadosDuranteHttp = [];

        $decorador = new class($fakeInterno, $notaId, $niveis, $estadosDuranteHttp) implements NotaFlowsContract
        {
            /** @var list<int> */
            public array $niveis = [];

            /** @var list<string|null> */
            public array $estados = [];

            public function __construct(
                private readonly NotaFlowsContract $interno,
                private readonly string $notaId,
                array &$niveis,
                array &$estados,
            ) {
                $this->niveis = &$niveis;
                $this->estados = &$estados;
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
                if (strtoupper($metodo) === 'POST' && str_ends_with($caminho, '/cancelamento')) {
                    $this->niveis[] = DB::connection('operation_default_1')->transactionLevel();
                    $this->estados[] = DB::connection('operation_default_1')
                        ->table('fiscal_notes')
                        ->where('id', $this->notaId)
                        ->value('cancelamento_estado');
                }

                return $this->interno->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $decorador);
        $nivelBase = DB::connection('operation_default_1')->transactionLevel();

        DB::connection('operation_default_1')->flushQueryLog();
        DB::connection('operation_default_1')->enableQueryLog();

        $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());

        $this->assertSame([$nivelBase], $decorador->niveis, 'HTTP não pode rodar dentro da transação.');
        $this->assertSame(['solicitando'], $decorador->estados, 'O estado solicitando deveria estar gravado antes do HTTP.');

        $queries = array_column(DB::connection('operation_default_1')->getQueryLog(), 'query');
        $sobLock = array_filter(
            $queries,
            static fn (string $sql): bool => str_contains(strtolower($sql), 'fiscal_notes')
                && str_contains(strtolower($sql), 'for update'),
        );
        $this->assertNotEmpty($sobLock, 'A decisão deveria usar SELECT ... FOR UPDATE.');
    }

    public function test_estados_nao_cancelaveis_nao_chamam_o_provedor(): void
    {
        foreach (FiscalNoteEstado::cases() as $estado) {
            if ($estado === FiscalNoteEstado::Autorizada) {
                continue;
            }

            $venue = $this->criarVenueComFiscal();
            $atendimento = $this->criarComandaFechadaPaga($venue);
            $nota = $this->criarNota($venue, $atendimento, [
                'estado' => $estado,
                'referencia' => (string) Str::uuid(),
                'ambiente' => 'homologacao',
            ]);

            try {
                $this->action()->execute($nota, self::JUSTIFICATIVA, $this->usuarioId());
                $this->fail('Estado '.$estado->value.' deveria ser recusado.');
            } catch (CancelamentoNfceNaoPermitidaException $e) {
                $esperado = $estado === FiscalNoteEstado::Cancelada ? 'nota_ja_cancelada' : 'nota_nao_cancelavel';
                $this->assertSame($esperado, $e->codigo(), 'Código errado para '.$estado->value);
            }

            $this->assertSame([], $this->fake->requisicoes(), 'Estado '.$estado->value.' não pode chamar o provedor.');
            $this->assertSame($estado, $nota->fresh()->estado);
            $this->assertNull($nota->fresh()->cancelamento_estado);
        }
    }

    public function test_cancelada_recusa_sem_http(): void
    {
        $ctx = $this->prepararNota(['estado' => FiscalNoteEstado::Cancelada]);

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava nota_ja_cancelada.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_ja_cancelada', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_sem_referencia_recusa(): void
    {
        $ctx = $this->prepararNota(['referencia' => null]);

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava nota_nao_cancelavel.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_nao_cancelavel', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertNull($ctx['nota']->fresh()->cancelamento_estado);
    }

    public function test_solicitado_e_idempotente_sem_http(): void
    {
        $ctx = $this->prepararNota();
        $this->responderPostOk($ctx['referencia']);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
        $totalRequisicoes = count($this->fake->requisicoes());

        $segunda = $this->action()->execute($ctx['nota'], 'Outra justificativa qualquer diferente', $this->usuarioId());

        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $segunda->cancelamento_estado);
        $this->assertSame(1, $segunda->cancelamento_tentativa);
        $this->assertCount($totalRequisicoes, $this->fake->requisicoes(), 'Solicitado não pode chamar o provedor de novo.');
    }

    public function test_repeticao_mesma_justificativa_reusa_a_chave(): void
    {
        $ctx = $this->prepararNota();
        $caminho = $this->caminhoCancelamento($ctx['referencia']);

        $this->fake->responder('POST', $caminho, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava provedor_indisponivel.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $aposFalha = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitando, $aposFalha->cancelamento_estado);
        $chave = $aposFalha->cancelamento_chave_idempotencia;
        $this->assertSame(sprintf('%s:%s:cancel:1', $ctx['venue']->id, $ctx['nota']->id), $chave);
        $solicitadaEm = $aposFalha->cancelamento_solicitada_em;

        $this->responderPostOk($ctx['referencia']);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $resultado = $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());

        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $resultado->cancelamento_estado);
        $this->assertSame(1, $resultado->cancelamento_tentativa);
        $this->assertSame($chave, $resultado->cancelamento_chave_idempotencia);
        $this->assertEquals($solicitadaEm, $resultado->cancelamento_solicitada_em);

        $posts = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0]['chaveIdempotencia'], $posts[1]['chaveIdempotencia']);
        $this->assertSame($posts[0]['corpo'], $posts[1]['corpo']);
    }

    public function test_justificativa_diferente_em_andamento_recusa(): void
    {
        $ctx = $this->prepararNota();
        $caminho = $this->caminhoCancelamento($ctx['referencia']);

        $this->fake->responder('POST', $caminho, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
        } catch (CancelamentoNfceNaoPermitidaException) {
            // esperado
        }

        $this->assertCount(1, $this->fake->requisicoes());

        try {
            $this->action()->execute($ctx['nota'], 'Justificativa completamente diferente da anterior', $this->usuarioId());
            $this->fail('Esperava cancelamento_em_andamento.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('cancelamento_em_andamento', $e->codigo());
        }

        $this->assertCount(1, $this->fake->requisicoes(), 'Justificativa diferente não pode chamar o provedor.');
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitando, $ctx['nota']->fresh()->cancelamento_estado);
        $this->assertSame(self::JUSTIFICATIVA, $ctx['nota']->fresh()->cancelamento_justificativa);
    }

    public function test_consulta_imediata_confirma_quando_provedor_ja_cancelou(): void
    {
        $ctx = $this->prepararNota();
        $this->responderPostOk($ctx['referencia'], ['estado' => 'autorizada']);
        $this->responderGet($ctx['referencia'], 'cancelada', [
            'cancelada_em' => '2026-12-29T12:30:00-03:00',
        ]);

        $resultado = $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());

        $this->assertSame(FiscalNoteEstado::Cancelada, $resultado->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $resultado->cancelamento_estado);
        $this->assertNotNull($resultado->cancelada_em);
        $this->assertNull($resultado->proxima_sincronizacao_em);

        $metodos = array_map(static fn (array $req): string => $req['metodo'], $this->fake->requisicoes());
        $this->assertSame(['POST', 'GET'], $metodos);
    }

    public function test_falha_da_consulta_imediata_nao_desfaz_o_aceite(): void
    {
        $ctx = $this->prepararNota();
        $this->responderPostOk($ctx['referencia']);
        $this->fake->responder('GET', '/v1/nfce/'.$ctx['referencia'], new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        $mensagens = [];
        Event::listen(MessageLogged::class, function (MessageLogged $evento) use (&$mensagens): void {
            $mensagens[] = $evento->message;
        });

        $resultado = $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());

        $this->assertSame(FiscalNoteEstado::Autorizada, $resultado->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $resultado->cancelamento_estado);
        $this->assertNotNull($resultado->proxima_sincronizacao_em);
        $this->assertContains('notaflows.cancelamento.consulta_imediata_falhou', $mensagens);
    }

    public function test_recusa_definitiva_grava_recusado_e_libera_nova_chave(): void
    {
        $ctx = $this->prepararNota();
        $caminho = $this->caminhoCancelamento($ctx['referencia']);

        $this->fake->responder('POST', $caminho, new NotaFlowsValidacaoException(
            'NotaFlows 422 justificativa_fora_do_prazo.',
            422,
            'justificativa_fora_do_prazo',
            null,
            'Fora do prazo de cancelamento',
        ));

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava cancelamento_recusado.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('cancelamento_recusado', $e->codigo());
        }

        $recusada = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteCancelamentoEstado::Recusado, $recusada->cancelamento_estado);
        $this->assertSame('justificativa_fora_do_prazo', $recusada->cancelamento_motivo_codigo);
        $this->assertSame('Fora do prazo de cancelamento', $recusada->cancelamento_motivo_detalhe);
        $this->assertSame(1, $recusada->cancelamento_tentativa);
        $this->assertSame(sprintf('%s:%s:cancel:1', $ctx['venue']->id, $ctx['nota']->id), $recusada->cancelamento_chave_idempotencia);

        $this->responderPostOk($ctx['referencia']);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $resultado = $this->action()->execute($ctx['nota'], 'Segunda tentativa com justificativa nova', $this->usuarioId());

        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $resultado->cancelamento_estado);
        $this->assertSame(2, $resultado->cancelamento_tentativa);
        $this->assertSame(sprintf('%s:%s:cancel:2', $ctx['venue']->id, $ctx['nota']->id), $resultado->cancelamento_chave_idempotencia);
        $this->assertNull($resultado->cancelamento_motivo_codigo);
        $this->assertNull($resultado->cancelamento_motivo_detalhe);

        $posts = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(2, $posts);
        $this->assertNotSame($posts[0]['chaveIdempotencia'], $posts[1]['chaveIdempotencia']);
        $this->assertNotSame($posts[0]['corpo'], $posts[1]['corpo']);

        $auditoria = AuditLog::query()->where('action', 'notaflows.nfce.cancelamento_recusado')->first();
        $this->assertNotNull($auditoria);
        $this->assertSame('justificativa_fora_do_prazo', $auditoria->after['motivo_codigo'] ?? null);
    }

    public function test_transitorio_mantem_solicitando_e_reusa_chave(): void
    {
        $ctx = $this->prepararNota();
        $caminho = $this->caminhoCancelamento($ctx['referencia']);

        $this->fake->responder('POST', $caminho, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));
        $this->fake->responder('POST', $caminho, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
                $this->fail('Esperava provedor_indisponivel.');
            } catch (CancelamentoNfceNaoPermitidaException $e) {
                $this->assertSame('provedor_indisponivel', $e->codigo());
            }
        }

        $atual = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitando, $atual->cancelamento_estado);
        $this->assertSame(1, $atual->cancelamento_tentativa);
        $this->assertSame(sprintf('%s:%s:cancel:1', $ctx['venue']->id, $ctx['nota']->id), $atual->cancelamento_chave_idempotencia);

        $posts = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0]['chaveIdempotencia'], $posts[1]['chaveIdempotencia']);
        $this->assertSame($posts[0]['corpo'], $posts[1]['corpo']);
    }

    public function test_conflito_de_idempotencia_em_andamento(): void
    {
        $ctx = $this->prepararNota();

        $this->fake->responder('POST', $this->caminhoCancelamento($ctx['referencia']), new NotaFlowsConflitoException(
            'NotaFlows 409 operacao_em_andamento.',
            409,
            'operacao_em_andamento',
        ));

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava cancelamento_em_andamento.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('cancelamento_em_andamento', $e->codigo());
        }

        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitando, $ctx['nota']->fresh()->cancelamento_estado);
    }

    public function test_vinculo_indisponivel_nao_deixa_solicitando(): void
    {
        $ctx = $this->prepararNota([], false);

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava vinculo_indisponivel.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('vinculo_indisponivel', $e->codigo());
        }

        $atual = $ctx['nota']->fresh();
        $this->assertNull($atual->cancelamento_estado);
        $this->assertSame(0, $atual->cancelamento_tentativa);
        $this->assertNull($atual->cancelamento_chave_idempotencia);
        $this->assertNull($atual->cancelamento_justificativa);
        $this->assertNull($atual->cancelamento_solicitada_em);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_codigo_do_provedor_e_sanitizado(): void
    {
        $ctx = $this->prepararNota();

        $this->fake->responder('POST', $this->caminhoCancelamento($ctx['referencia']), new NotaFlowsValidacaoException(
            'NotaFlows 422 Bad Code!.',
            422,
            'Bad Code!',
        ));

        try {
            $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava cancelamento_recusado.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('cancelamento_recusado', $e->codigo());
        }

        $this->assertSame('desconhecido', $ctx['nota']->fresh()->cancelamento_motivo_codigo);
    }

    public function test_confirmacao_chegando_antes_do_aceite_nao_e_rebaixada(): void
    {
        $ctx = $this->prepararNota();
        $this->responderGet($ctx['referencia'], 'cancelada');
        $this->responderGet($ctx['referencia'], 'cancelada');

        $fakeInterno = $this->fake;
        $referencia = $ctx['referencia'];

        $decorador = new class($fakeInterno, $referencia) implements NotaFlowsContract
        {
            public function __construct(
                private readonly NotaFlowsContract $interno,
                private readonly string $referencia,
            ) {}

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
                if (strtoupper($metodo) === 'POST' && str_ends_with($caminho, '/cancelamento')) {
                    app(SincronizarFiscalNoteAction::class)->execute($this->referencia, 'webhook');
                }

                return $this->interno->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $decorador);

        $this->fake->responder('POST', $this->caminhoCancelamento($ctx['referencia']), new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada'],
        ]));

        $resultado = $this->action()->execute($ctx['nota'], self::JUSTIFICATIVA, $this->usuarioId());

        $this->assertSame(FiscalNoteEstado::Cancelada, $resultado->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $resultado->cancelamento_estado);
    }

    public function test_nota_de_outro_venue_recusa(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $atendimentoA = $this->criarComandaFechadaPaga($venueA);
        $this->criarNota($venueA, $atendimentoA);

        $venueB = Venue::factory()->create(['tax_id' => '99.888.777/0001-66', 'active' => true]);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $notaB = $this->criarNota($venueB, $atendimentoB, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
        ]);

        try {
            $this->action()->execute($notaB, self::JUSTIFICATIVA, $this->usuarioId());
            $this->fail('Esperava nota_nao_cancelavel.');
        } catch (CancelamentoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_nao_cancelavel', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertNull(FiscalNote::withoutGlobalScopes()->whereKey($notaB->id)->first()?->cancelamento_estado);
    }

    public function test_auditoria_e_log_nao_vazam_justificativa(): void
    {
        $ctx = $this->prepararNota();
        $this->responderPostOk($ctx['referencia']);
        $this->responderGet($ctx['referencia'], 'autorizada');

        $justificativaSecreta = 'JUSTIFICATIVA-SECRETA-XYZ-123456';
        $registros = [];

        Event::listen(MessageLogged::class, function (MessageLogged $evento) use (&$registros): void {
            $registros[] = $evento->message.' '.json_encode($evento->context);
        });

        $resultado = $this->action()->execute($ctx['nota'], $justificativaSecreta, $this->usuarioId());
        $chave = (string) $resultado->cancelamento_chave_idempotencia;

        $logs = implode("\n", $registros);
        $this->assertStringNotContainsString($justificativaSecreta, $logs);
        $this->assertStringNotContainsString($chave, $logs);

        $auditoria = AuditLog::query()->where('action', 'notaflows.nfce.cancelamento_solicitado')->first();
        $this->assertNotNull($auditoria);

        $serializado = json_encode([$auditoria->before, $auditoria->after]);
        $this->assertStringNotContainsString($justificativaSecreta, (string) $serializado);
        $this->assertStringNotContainsString($chave, (string) $serializado);
        $this->assertSame(mb_strlen($justificativaSecreta), $auditoria->after['justificativa_tamanho'] ?? null);

        $todas = AuditLog::query()->get();
        foreach ($todas as $registro) {
            $conteudo = json_encode([$registro->before, $registro->after]);
            $this->assertStringNotContainsString($justificativaSecreta, (string) $conteudo);
            $this->assertStringNotContainsString($chave, (string) $conteudo);
        }
    }
}
