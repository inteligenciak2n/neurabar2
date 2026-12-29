<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Varredura agendada de notas presas (T5.6, D12).
 *
 * Referência do plano: RetomarEmissoesNotaFlowsCommandTest.
 */
class RetomarEmissoesNotaFlowsCommandTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_reenfileira_aguardando_e_enviando_antigos_com_a_mesma_chave(): void
    {
        Queue::fake();

        $venueA = $this->criarVenueComFiscal();
        $atendimentoA = $this->criarComandaFechadaPaga($venueA);
        $velhaAguardando = $this->criarNota($venueA, $atendimentoA, ['tentativa' => 1]);
        $velhaEnviando = $this->criarNota($venueA, $atendimentoA, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Enviando,
        ]);
        $recente = $this->criarNota($venueA, $atendimentoA, ['tentativa' => 3]);
        $pendente = $this->criarNota($venueA, $atendimentoA, [
            'tentativa' => 4,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        $venueB = $this->criarVenueComFiscal();
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $velhaB = $this->criarNota($venueB, $atendimentoB, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Enviando,
        ]);
        $recenteB = $this->criarNota($venueB, $atendimentoB, ['tentativa' => 2]);

        $agora = now();
        FiscalNote::withoutGlobalScopes()->whereKey($velhaAguardando->id)->update(['updated_at' => $agora->copy()->subMinutes(6)]);
        FiscalNote::withoutGlobalScopes()->whereKey($velhaEnviando->id)->update(['updated_at' => $agora->copy()->subMinutes(11)]);
        FiscalNote::withoutGlobalScopes()->whereKey($recente->id)->update(['updated_at' => $agora->copy()->subMinutes(2)]);
        FiscalNote::withoutGlobalScopes()->whereKey($pendente->id)->update(['updated_at' => $agora->copy()->subMinutes(30)]);
        FiscalNote::withoutGlobalScopes()->whereKey($velhaB->id)->update(['updated_at' => $agora->copy()->subMinutes(11)]);
        FiscalNote::withoutGlobalScopes()->whereKey($recenteB->id)->update(['updated_at' => $agora->copy()->subMinutes(4)]);

        $chaveVelha = $velhaAguardando->chave_idempotencia;
        $totalAntes = FiscalNote::withoutGlobalScopes()->count();

        $exit = Artisan::call('notaflows:retomar-emissoes');
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('3 notas reenfileiradas', $saida);

        Queue::assertPushedTimes(EmitirNfceJob::class, 3);
        Queue::assertPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => $job->fiscalNoteId === $velhaAguardando->id && $job->venueId === $venueA->id);
        Queue::assertPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => $job->fiscalNoteId === $velhaEnviando->id);
        Queue::assertPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => $job->fiscalNoteId === $velhaB->id && $job->venueId === $venueB->id);
        Queue::assertNotPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => in_array($job->fiscalNoteId, [$recente->id, $pendente->id, $recenteB->id], true));

        $this->assertSame($totalAntes, FiscalNote::withoutGlobalScopes()->count());
        $this->assertSame($chaveVelha, $velhaAguardando->fresh()->chave_idempotencia);
        $this->assertSame(0, $this->fake->requisicoes() ? count($this->fake->requisicoes()) : 0);
    }

    public function test_falha_em_um_venue_nao_interrompe_os_demais(): void
    {
        Queue::fake();

        $venueA = $this->criarVenueComFiscal();
        $atendimentoA = $this->criarComandaFechadaPaga($venueA);
        $notaA = $this->criarNota($venueA, $atendimentoA);

        $venueB = $this->criarVenueComFiscal();
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $notaB = $this->criarNota($venueB, $atendimentoB);

        $antigo = now()->subMinutes(10);
        FiscalNote::withoutGlobalScopes()->whereKey($notaA->id)->update(['updated_at' => $antigo]);
        FiscalNote::withoutGlobalScopes()->whereKey($notaB->id)->update(['updated_at' => $antigo]);

        Event::listen('eloquent.retrieved: '.FiscalNote::class, function (FiscalNote $nota) use ($notaA): void {
            if ($nota->id === $notaA->id) {
                throw new RuntimeException('falha simulada no venue A');
            }
        });

        $exit = Artisan::call('notaflows:retomar-emissoes');
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1 notas reenfileiradas', $saida);
        Queue::assertPushedTimes(EmitirNfceJob::class, 1);
        Queue::assertPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => $job->fiscalNoteId === $notaB->id);
        Queue::assertNotPushed(EmitirNfceJob::class, fn (EmitirNfceJob $job): bool => $job->fiscalNoteId === $notaA->id);
    }
}
