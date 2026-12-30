<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Jobs\NotaFlows\SincronizarNotasDoVenueJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Job de polling por venue: dica, isolamento e backoff em falha (T6.7, D9).
 *
 * Referência do plano: SincronizarNotasDoVenueJobTest.
 */
class SincronizarNotasDoVenueJobTest extends TestCase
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
    private function criarNotaDevida(Venue $venue, int $tentativa, array $overrides = []): FiscalNote
    {
        return $this->criarNota($venue, $this->criarComandaFechadaPaga($venue, ['code' => 'C'.$tentativa]), array_merge([
            'tentativa' => $tentativa,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
            'enviada_em' => now()->subMinutes(5),
            'proxima_sincronizacao_em' => now()->subMinute(),
            'tentativas_sync' => 0,
        ], $overrides));
    }

    private function responderPendente(string $referencia): void
    {
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $referencia, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
        ]));
    }

    public function test_dica_recalculada_ao_fim(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill(['proxima_sincronizacao_em' => $agora->copy()->subMinute()])->save();

        $nota1 = $this->criarNotaDevida($venue, 1);
        $nota2 = $this->criarNotaDevida($venue, 2);

        $this->fake->responder('GET', '/v1/nfce/'.$nota1->referencia, new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $nota1->referencia, 'estado' => 'autorizada', 'ambiente' => 'homologacao'],
        ]));
        $this->responderPendente($nota2->referencia);

        SincronizarNotasDoVenueJob::dispatchSync((string) $venue->id);

        $nota2Atual = $nota2->fresh();
        $this->assertSame(FiscalNoteEstado::Autorizada, $nota1->fresh()->estado);
        $this->assertNotNull($nota2Atual->proxima_sincronizacao_em);
        $this->assertTrue($vinculo->fresh()->proxima_sincronizacao_em->equalTo($nota2Atual->proxima_sincronizacao_em));
    }

    public function test_nao_vaza_entre_venues(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venueA = $this->criarVenueComFiscal();
        $notaA = $this->criarNotaDevida($venueA, 1);

        $venueB = Venue::factory()->create(['tax_id' => '88.777.666/0001-55', 'active' => true]);
        $notaB = $this->criarNota($venueB, $this->criarComandaFechadaPaga($venueB), [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
            'enviada_em' => $agora->copy()->subMinute(),
            'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
        ]);

        $this->responderPendente($notaA->referencia);

        SincronizarNotasDoVenueJob::dispatchSync((string) $venueA->id);

        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('/v1/nfce/'.$notaA->referencia, $this->fake->requisicoes()[0]['caminho']);
        $this->assertSame(FiscalNoteEstado::Pendente, $notaB->fresh()->estado);
        $this->assertNull($notaB->fresh()->sincronizada_em);
    }

    public function test_429_interrompe_e_reagenda_com_backoff(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $nota1 = $this->criarNotaDevida($venue, 1, ['tentativas_sync' => 2]);
        $nota2 = $this->criarNotaDevida($venue, 2);
        $nota3 = $this->criarNotaDevida($venue, 3);

        $this->fake->responder('GET', '/v1/nfce/'.$nota1->referencia, new NotaFlowsLimiteException(
            'NotaFlows 429 limite_requisicoes.',
            429,
            'limite_requisicoes',
            null,
            null,
            [],
            30,
        ));

        SincronizarNotasDoVenueJob::dispatchSync((string) $venue->id);

        $this->assertCount(1, $this->fake->requisicoes());

        $esperado = $agora->copy()->addSeconds(min(60 * (2 ** 2), 3600));

        foreach ([$nota1, $nota2, $nota3] as $nota) {
            $this->assertTrue(
                $nota->fresh()->proxima_sincronizacao_em->equalTo($esperado),
                'Nota deveria ser reagendada com backoff.',
            );
        }
    }

    public function test_credencial_invalida_interrompe_venue(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $nota1 = $this->criarNotaDevida($venue, 1);
        $nota2 = $this->criarNotaDevida($venue, 2);

        $this->fake->responder('GET', '/v1/nfce/'.$nota1->referencia, new NotaFlowsAutenticacaoException(
            'NotaFlows 401 nao_autenticado.',
            401,
            'nao_autenticado',
        ));

        Log::spy();

        SincronizarNotasDoVenueJob::dispatchSync((string) $venue->id);

        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame(FiscalNoteEstado::Pendente, $nota1->fresh()->estado);
        $this->assertTrue($nota1->fresh()->proxima_sincronizacao_em->greaterThan($agora));
        $this->assertTrue($nota2->fresh()->proxima_sincronizacao_em->greaterThan($agora));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => $m === 'notaflows.sincronizacao.venue_interrompido');
    }

    public function test_servidor_5xx_interrompe_venue(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $nota1 = $this->criarNotaDevida($venue, 1);
        $nota2 = $this->criarNotaDevida($venue, 2);

        $this->fake->responder('GET', '/v1/nfce/'.$nota1->referencia, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        SincronizarNotasDoVenueJob::dispatchSync((string) $venue->id);

        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertTrue($nota1->fresh()->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(60)));
        $this->assertTrue($nota2->fresh()->proxima_sincronizacao_em->equalTo($agora->copy()->addSeconds(60)));
    }
}
