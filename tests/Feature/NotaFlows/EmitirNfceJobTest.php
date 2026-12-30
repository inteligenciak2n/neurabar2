<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\EmitirNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Ciclo de vida do job: Retry-After e failed() (T5.5, D10, D12).
 *
 * Referência do plano: EmitirNfceJobTest.
 */
class EmitirNfceJobTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_429_respeita_retry_after(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsLimiteException(
            'NotaFlows 429 limite_requisicoes: tarde demais.',
            429,
            'limite_requisicoes',
            'titulo',
            null,
            [],
            90,
        ));

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('getConnectionName')->andReturn('database');
        $queueJob->shouldReceive('release')->with(90)->once();

        $job = new EmitirNfceJob($venue->id, $nota->id);
        $job->setJob($queueJob);
        $job->handle(app(EmitirNfceAction::class));

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->estado);
        $this->assertNotNull($nota->payload);
        $this->assertSame(1, $nota->tentativas_envio);
    }

    public function test_failed_grava_falhou_emissao_esgotada(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);

        (new EmitirNfceJob($venue->id, $nota->id))->failed(new RuntimeException('esgotado'));

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Falhou, $nota->estado);
        $this->assertSame('emissao_esgotada', $nota->motivo_codigo);

        $pendente = $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        (new EmitirNfceJob($venue->id, $pendente->id))->failed(new RuntimeException('tarde'));

        $this->assertSame(FiscalNoteEstado::Pendente, $pendente->fresh()->estado);
        $this->assertSame($venue->id, app('tenant')->id);
    }

    public function test_queue_work_once_processa_nota_aguardando_com_database(): void
    {
        config(['queue.default' => 'database']);

        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        EmitirNfceJob::dispatch($venue->id, $nota->id);
        $this->assertSame(1, DB::connection('saas')->table('jobs')->count());

        $exit = Artisan::call('queue:work', [
            '--once' => true,
            '--stop-when-empty' => true,
        ]);

        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->fresh()->estado);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame(0, DB::connection('saas')->table('jobs')->count());
    }
}
