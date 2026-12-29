<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Confirmação, reagendamento e expiração do cancelamento no sincronizador (T7.4, D7).
 *
 * Referência do plano: SincronizarFiscalNoteActionCancelamentoTest.
 */
class SincronizarFiscalNoteActionCancelamentoTest extends TestCase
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
    private function prepararNotaAutorizada(array $overrides = []): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $nota = $this->criarNota($venue, $atendimento, array_merge([
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'status_provedor' => 'autorizada',
            'autorizada_em' => now(),
            'enviada_em' => now()->subHour(),
            'tentativas_sync' => 0,
            'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitado,
            'cancelamento_tentativa' => 1,
            'cancelamento_solicitada_em' => now(),
        ], $overrides));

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

    public function test_cancelada_confirma_cancelamento_solicitado(): void
    {
        $ctx = $this->prepararNotaAutorizada();

        $this->responder($ctx['referencia'], 'cancelada', [
            'cancelada_em' => '2026-12-29T12:30:00-03:00',
            'documentos' => ['xml' => true, 'pdf' => true],
        ]);

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Cancelada, $nota->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $nota->cancelamento_estado);
        $this->assertNotNull($nota->cancelada_em);
        $this->assertNull($nota->proxima_sincronizacao_em);
        $this->assertSame(0, $nota->tentativas_sync);

        $auditoria = AuditLog::query()->where('action', 'notaflows.nfce.cancelamento_confirmado')->first();
        $this->assertNotNull($auditoria);
        $this->assertSame('confirmado', $auditoria->after['cancelamento_estado'] ?? null);
    }

    public function test_autorizada_com_cancelamento_pendente_continua_agendada(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $ctx = $this->prepararNotaAutorizada([
            'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitado,
            'cancelamento_solicitada_em' => $agora,
            'tentativas_sync' => 0,
        ]);

        $this->responder($ctx['referencia'], 'autorizada');

        $primeira = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $primeira->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Solicitado, $primeira->cancelamento_estado);
        $this->assertNotNull($primeira->proxima_sincronizacao_em);
        $this->assertTrue($primeira->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(30)));
        $this->assertSame(1, $primeira->tentativas_sync);

        $this->responder($ctx['referencia'], 'autorizada');

        $segunda = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertNotNull($segunda->proxima_sincronizacao_em);
        $this->assertTrue($segunda->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(60)));
        $this->assertSame(2, $segunda->tentativas_sync);
    }

    public function test_expira_apos_vida_maxima(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $ctx = $this->prepararNotaAutorizada([
            'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitado,
            'cancelamento_solicitada_em' => $agora,
        ]);

        Carbon::setTestNow($agora->copy()->addDay()->addSecond());

        $this->responder($ctx['referencia'], 'autorizada');

        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Expirado, $nota->cancelamento_estado);
        $this->assertNull($nota->proxima_sincronizacao_em);
        $this->assertSame(0, $nota->tentativas_sync);
        $this->assertTrue($nota->podeSincronizarManual());
    }

    public function test_cancelada_externa_nao_marca_confirmado(): void
    {
        $ctx = $this->prepararNotaAutorizada([
            'cancelamento_estado' => null,
            'cancelamento_solicitada_em' => null,
            'cancelamento_tentativa' => 0,
        ]);

        $this->responder($ctx['referencia'], 'cancelada', [
            'cancelada_em' => '2026-12-29T12:30:00-03:00',
        ]);

        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();

        $this->assertSame(FiscalNoteEstado::Cancelada, $nota->estado);
        $this->assertNull($nota->cancelamento_estado);
        $this->assertSame(
            0,
            AuditLog::query()->where('action', 'notaflows.nfce.cancelamento_confirmado')->count(),
        );
    }

    public function test_cancelada_nao_regride_para_autorizada(): void
    {
        $ctx = $this->prepararNotaAutorizada();

        $this->responder($ctx['referencia'], 'cancelada', [
            'cancelada_em' => '2026-12-29T12:30:00-03:00',
        ]);
        $nota = $this->action()->execute($ctx['referencia'], 'webhook')->fresh();
        $this->assertSame(FiscalNoteEstado::Cancelada, $nota->estado);
        $canceladaEm = $nota->cancelada_em;

        $this->responder($ctx['referencia'], 'autorizada');
        $nota = $this->action()->execute($ctx['referencia'], 'polling')->fresh();

        $this->assertSame(FiscalNoteEstado::Cancelada, $nota->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $nota->cancelamento_estado);
        $this->assertEquals($canceladaEm, $nota->cancelada_em);
    }
}
