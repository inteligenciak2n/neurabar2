<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Jobs\NotaFlows\SincronizarNotasDoVenueJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Polling de cancelamento no job por venue (T7.4, D7).
 *
 * Referência do plano: SincronizarNotasDoVenueJobCancelamentoTest.
 */
class SincronizarNotasDoVenueJobCancelamentoTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarNotaComCancelamentoPendente(Venue $venue, array $overrides = []): FiscalNote
    {
        return $this->criarNota($venue, $this->criarComandaFechadaPaga($venue), array_merge([
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
            'autorizada_em' => now()->subHour(),
            'enviada_em' => now()->subHour(),
            'proxima_sincronizacao_em' => now()->subMinute(),
            'tentativas_sync' => 0,
            'cancelamento_estado' => FiscalNoteCancelamentoEstado::Solicitado,
            'cancelamento_tentativa' => 1,
            'cancelamento_solicitada_em' => now()->subMinute(),
        ], $overrides));
    }

    public function test_polling_confirma_cancelamento_com_webhook_perdido(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill(['proxima_sincronizacao_em' => $agora->copy()->subMinute()])->save();

        $nota = $this->criarNotaComCancelamentoPendente($venue);

        $this->fake->responder('GET', '/v1/nfce/'.$nota->referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $nota->referencia,
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
                'cancelada_em' => '2026-12-29T11:59:00-03:00',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        SincronizarNotasDoVenueJob::dispatch((string) $venue->id)->onQueue('sync');

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Cancelada, $atual->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $atual->cancelamento_estado);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('/v1/nfce/'.$nota->referencia, $this->fake->requisicoes()[0]['caminho']);
    }

    public function test_polling_ignora_autorizada_sem_cancelamento(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $nota = $this->criarNota($venue, $this->criarComandaFechadaPaga($venue), [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
            'autorizada_em' => $agora->copy()->subHour(),
            'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
            'cancelamento_estado' => null,
        ]);

        SincronizarNotasDoVenueJob::dispatch((string) $venue->id)->onQueue('sync');

        $this->assertSame([], $this->fake->requisicoes(), 'Autorizada sem cancelamento não pode ser consultada.');
        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->fresh()->estado);
        $this->assertNull($nota->fresh()->cancelamento_estado);
    }

    public function test_dispatch_sincrono_preserva_contexto_da_requisicao(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $operationalA = app('operational_connection');
        $tenantA = app('tenant');

        $venueB = Venue::factory()->create(['tax_id' => '88.777.666/0001-55', 'active' => true]);
        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venueB->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-B',
        ]);

        app()->instance('tenant', $venueB);
        $notaB = $this->criarNotaComCancelamentoPendente($venueB, [
            'proxima_sincronizacao_em' => now()->subMinute(),
        ]);
        app()->instance('tenant', $tenantA);

        $this->fake->responder('GET', '/v1/nfce/'.$notaB->referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $notaB->referencia,
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
            ],
        ]));

        SincronizarNotasDoVenueJob::dispatchSync((string) $venueB->id);

        $this->assertSame($tenantA->id, app('tenant')->id);
        $this->assertSame($operationalA, app('operational_connection'));

        $atual = FiscalNote::withoutGlobalScopes()->whereKey($notaB->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Cancelada, $atual->estado);
        $this->assertSame(FiscalNoteCancelamentoEstado::Confirmado, $atual->cancelamento_estado);
    }
}
