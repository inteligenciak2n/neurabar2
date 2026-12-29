<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Jobs\NotaFlows\SincronizarNotasDoVenueJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Comando de polling de reconciliação e --reindexar (T6.7, D9).
 *
 * Referência do plano: NotaFlowsNotasSincronizarCommandTest.
 */
class NotaFlowsNotasSincronizarCommandTest extends TestCase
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

    private function prepararVenueComDicaVencida(): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill(['proxima_sincronizacao_em' => now()->subMinute()])->save();

        return [$venue, $atendimento, $vinculo->refresh()];
    }

    public function test_polling_recupera_evento_perdido(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        [$venue, $atendimento] = $this->prepararVenueComDicaVencida();
        $referencia = (string) Str::uuid();

        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => $agora->copy()->subMinute(),
            'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'chave_acesso' => str_repeat('4', 44),
                'numero' => 8,
                'protocolo' => '135240000000008',
                'codigo_status' => 100,
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $exit = Artisan::call('notaflows:notas:sincronizar');

        $this->assertSame(0, $exit);
        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Autorizada, $atual->estado);
        $this->assertSame(str_repeat('4', 44), $atual->chave_acesso);
        $this->assertNull($atual->proxima_sincronizacao_em);
    }

    public function test_nao_consulta_notas_terminais_nem_expiradas(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        [$venue, $atendimento] = $this->prepararVenueComDicaVencida();

        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
        ]);

        $expirada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
            'enviada_em' => $agora->copy()->subDays(8),
            'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
            'sincronizacao_expirada_em' => $agora->copy()->subMinute(),
        ]);

        $exit = Artisan::call('notaflows:notas:sincronizar');

        $this->assertSame(0, $exit);
        $this->assertSame(0, count($this->fake->requisicoes()));
        $this->assertSame(FiscalNoteEstado::Pendente, $expirada->fresh()->estado);
    }

    public function test_respeita_lote_de_notas(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        [$venue, $atendimento] = $this->prepararVenueComDicaVencida();

        $referencias = [];

        for ($i = 1; $i <= 16; $i++) {
            $referencia = (string) Str::uuid();
            $referencias[] = $referencia;

            $this->criarNota($venue, $atendimento, [
                'tentativa' => $i,
                'estado' => FiscalNoteEstado::Pendente,
                'referencia' => $referencia,
                'enviada_em' => $agora->copy()->subMinute(),
                'proxima_sincronizacao_em' => $agora->copy()->subMinute(),
            ]);

            $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
                'dados' => ['referencia' => $referencia, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
            ]));
        }

        $exit = Artisan::call('notaflows:notas:sincronizar');

        $this->assertSame(0, $exit);
        $this->assertCount(15, $this->fake->requisicoes());
        $this->assertSame(1, FiscalNote::query()->where('referencia', $referencias[15])->where('sincronizada_em', null)->count());
    }

    public function test_reindexar_resgata_nota_orfa(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill(['proxima_sincronizacao_em' => null])->save();

        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
            'enviada_em' => $agora->copy()->subMinutes(5),
            'proxima_sincronizacao_em' => null,
        ]);

        $exit = Artisan::call('notaflows:notas:sincronizar', ['--reindexar' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame([], $this->fake->requisicoes());
        $this->assertTrue($nota->fresh()->proxima_sincronizacao_em->equalTo($agora));
        $this->assertTrue($vinculo->fresh()->proxima_sincronizacao_em->equalTo($agora));
    }

    public function test_reindexar_resgata_autorizada_com_cancelamento_pendente(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill(['proxima_sincronizacao_em' => null])->save();

        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
            'autorizada_em' => $agora->copy()->subMinutes(5),
            'enviada_em' => $agora->copy()->subMinutes(5),
            'proxima_sincronizacao_em' => null,
            'cancelamento_estado' => 'solicitado',
            'cancelamento_tentativa' => 1,
            'cancelamento_solicitada_em' => $agora->copy()->subMinute(),
        ]);

        $exit = Artisan::call('notaflows:notas:sincronizar', ['--reindexar' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame([], $this->fake->requisicoes());
        $this->assertTrue($nota->fresh()->proxima_sincronizacao_em->equalTo($agora));
        $this->assertTrue($vinculo->fresh()->proxima_sincronizacao_em->equalTo($agora));
    }

    public function test_vinculo_inoperavel_nao_e_selecionado(): void
    {
        Queue::fake();

        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill([
            'estado' => NotaFlowsVinculoEstado::Suspenso,
            'proxima_sincronizacao_em' => now()->subMinute(),
        ])->save();

        $exit = Artisan::call('notaflows:notas:sincronizar');

        $this->assertSame(0, $exit);
        Queue::assertNotPushed(SincronizarNotasDoVenueJob::class);
    }
}
