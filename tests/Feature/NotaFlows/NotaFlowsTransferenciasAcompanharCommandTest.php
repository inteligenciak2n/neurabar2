<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class NotaFlowsTransferenciasAcompanharCommandTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

    private const DOCUMENTO = '11222333000181';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function criarTransferenciaDevida(int $offset = 0, ?string $proxima = null): NotaFlowsTransferencia
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Comando '.$offset,
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        return NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            'transferencia_uuid' => (string) Str::uuid(),
            'escopos' => config('notaflows.escopos_vinculo'),
            'proxima_consulta_em' => $proxima ?? now()->subMinutes(60 - $offset),
        ]);
    }

    private function responderConsulta(string $uuid, string $estado = 'consentida'): void
    {
        $this->fake->responder('GET', '/v1/transferencias/'.$uuid, new NotaFlowsResposta(200, [
            'dados' => [
                'uuid' => $uuid,
                'estado' => $estado,
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->subHour()->toIso8601String(),
                'encerrada_em' => null,
            ],
        ]));
    }

    public function test_comando_atualiza_pedidos_devidos(): void
    {
        $primeira = $this->criarTransferenciaDevida(0);
        $segunda = $this->criarTransferenciaDevida(1);

        $this->responderConsulta($primeira->transferencia_uuid);
        $this->responderConsulta($segunda->transferencia_uuid);

        $exit = Artisan::call('notaflows:transferencias:acompanhar');
        $saida = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $primeira->fresh()->estado);
        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $segunda->fresh()->estado);
        $this->assertStringContainsString($primeira->venue_id, $saida);
        $this->assertStringContainsString($segunda->venue_id, $saida);
        $this->assertStringContainsString('consentida', $saida);
    }

    public function test_ignora_pedidos_nao_devidos(): void
    {
        $transferencia = $this->criarTransferenciaDevida(0, now()->addMinutes(10));

        $exit = Artisan::call('notaflows:transferencias:acompanhar');

        $this->assertSame(0, $exit);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->fresh()->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_respeita_lote(): void
    {
        $pedidos = [];

        for ($i = 0; $i < 60; $i++) {
            $pedidos[] = $this->criarTransferenciaDevida($i);
        }

        for ($i = 0; $i < 50; $i++) {
            $this->responderConsulta($pedidos[$i]->transferencia_uuid);
        }

        $exit = Artisan::call('notaflows:transferencias:acompanhar');

        $this->assertSame(0, $exit);
        $this->assertCount(50, $this->fake->requisicoes());
        $this->assertSame(
            50,
            NotaFlowsTransferencia::query()->where('estado', NotaFlowsTransferenciaEstado::Consentida->value)->count(),
        );
        $this->assertSame(
            10,
            NotaFlowsTransferencia::query()->where('estado', NotaFlowsTransferenciaEstado::Solicitada->value)->count(),
        );
    }

    public function test_erro_em_um_pedido_nao_interrompe_o_lote(): void
    {
        $comErro = $this->criarTransferenciaDevida(0);
        $comSucesso = $this->criarTransferenciaDevida(1);

        $this->fake->responder('GET', '/v1/transferencias/'.$comErro->transferencia_uuid, new NotaFlowsServidorException(
            'NotaFlows 500 erro_interno.',
            500,
            'erro_interno',
            'Erro interno.',
        ));
        $this->responderConsulta($comSucesso->transferencia_uuid);

        $exit = Artisan::call('notaflows:transferencias:acompanhar');
        $saida = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $comErro->fresh()->estado);
        $this->assertSame(1, $comErro->fresh()->falhas_consecutivas);
        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $comSucesso->fresh()->estado);
        $this->assertStringContainsString($comErro->venue_id, $saida);
        $this->assertStringContainsString($comSucesso->venue_id, $saida);
        $this->assertStringContainsString('erro_interno', $saida);
    }

    public function test_saida_sem_dado_sensivel(): void
    {
        $transferencia = $this->criarTransferenciaDevida(0);
        $this->responderConsulta($transferencia->transferencia_uuid);

        Artisan::call('notaflows:transferencias:acompanhar');
        $saida = Artisan::output();

        $this->assertStringContainsString($transferencia->venue_id, $saida);
        $this->assertStringContainsString('consentida', $saida);
        $this->assertStringNotContainsString(self::DOCUMENTO, $saida);
        $this->assertStringNotContainsString(self::CNPJ_VALIDO, $saida);
        $this->assertStringNotContainsString((string) $transferencia->transferencia_uuid, $saida);
    }

    public function test_agendamento_registrado(): void
    {
        Artisan::call('schedule:list');

        $eventos = collect($this->app->make(Schedule::class)->events());

        $evento = $eventos->first(
            static fn ($e): bool => str_contains((string) $e->command, 'notaflows:transferencias:acompanhar'),
        );

        $this->assertNotNull($evento, 'Agendamento de notaflows:transferencias:acompanhar ausente.');
        $this->assertSame('*/5 * * * *', $evento->expression);
        $this->assertTrue($evento->onOneServer);
        $this->assertTrue($evento->withoutOverlapping);
    }
}
