<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ReceberWebhookNotaFlowsAction;
use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Recepção de webhook: dedup durável e eventos ignorados (T6.4, D5, D13).
 *
 * Referência do plano: ReceberWebhookNotaFlowsActionTest.
 */
class ReceberWebhookNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private const SEGREDO = 'SEGREDO-RECEBER-XYZ';

    private NotaFlowsOrganizacao $vinculo;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.webhook.tolerancia_segundos' => 300,
            'notaflows.webhook.max_corpo_bytes' => 262144,
            'notaflows.webhook.eventos' => [
                'nota.autorizada',
                'nota.rejeitada',
                'nota.denegada',
                'nota.cancelada',
                'nota.erro',
                'nota.em_contingencia',
                'certificado.vencendo',
            ],
        ]);

        $venue = Venue::factory()->create(['active' => true]);
        $this->vinculo = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo(self::SEGREDO)->create([
            'venue_id' => $venue->id,
        ]);
    }

    private function assinatura(string $corpo, string $segredo, int $agora): string
    {
        return sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, $segredo));
    }

    private function action(): ReceberWebhookNotaFlowsAction
    {
        return $this->app->make(ReceberWebhookNotaFlowsAction::class);
    }

    public function test_duplicado_nao_despacha_segunda_vez(): void
    {
        Queue::fake();

        $agora = time();
        $corpo = json_encode([
            'evento' => 'nota.autorizada',
            'referencia' => (string) Str::uuid(),
        ], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinatura($corpo, self::SEGREDO, $agora);

        $primeira = $this->action()->execute('vinculo', (string) $this->vinculo->id, $corpo, $assinatura, $agora);
        $segunda = $this->action()->execute('vinculo', (string) $this->vinculo->id, $corpo, $assinatura, $agora);

        $this->assertSame(202, $primeira['http']);
        $this->assertSame(200, $segunda['http']);
        $this->assertTrue($segunda['corpo']['duplicado'] ?? false);

        $this->assertSame(1, NotaFlowsWebhookEvento::query()->count());
        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, 1);
        $this->assertNotNull($this->vinculo->fresh()->webhook_ultima_entrega_em);
    }

    public function test_evento_sem_referencia_ignorado(): void
    {
        Queue::fake();

        $agora = time();
        $corpo = json_encode(['evento' => 'nota.autorizada'], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinatura($corpo, self::SEGREDO, $agora);

        $resultado = $this->action()->execute('vinculo', (string) $this->vinculo->id, $corpo, $assinatura, $agora);

        $this->assertSame(202, $resultado['http']);

        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Ignorado, $evento->status);
        $this->assertSame('corpo_sem_referencia', $evento->erro_codigo);
        Queue::assertNotPushed(ProcessarWebhookNotaFlowsJob::class);
    }

    public function test_evento_nao_assinado_ignorado(): void
    {
        Queue::fake();

        $agora = time();
        $corpo = json_encode(['evento' => 'evento.registrado', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinatura($corpo, self::SEGREDO, $agora);

        $resultado = $this->action()->execute('vinculo', (string) $this->vinculo->id, $corpo, $assinatura, $agora);

        $this->assertSame(202, $resultado['http']);
        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame('evento_nao_assinado', $evento->erro_codigo);
        Queue::assertNotPushed(ProcessarWebhookNotaFlowsJob::class);
    }

    public function test_evento_de_outra_origem_ignorado(): void
    {
        Queue::fake();

        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $this->vinculo->venue_id,
        ]);
        $transferencia->forceFill(['webhook_segredo' => 'SEGREDO-TRANSF', 'webhook_habilitado' => true])->save();

        $agora = time();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinatura($corpo, 'SEGREDO-TRANSF', $agora);

        $resultado = $this->action()->execute('transferencia', (string) $transferencia->id, $corpo, $assinatura, $agora);

        $this->assertSame(202, $resultado['http']);
        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame('evento_de_outra_origem', $evento->erro_codigo);
        Queue::assertNotPushed(ProcessarWebhookNotaFlowsJob::class);
    }

    public function test_certificado_vencendo_sem_referencia_e_recebido(): void
    {
        Queue::fake();

        $agora = time();
        $corpo = json_encode([
            'evento' => 'certificado.vencendo',
            'dados' => ['valido_ate' => '2027-01-31'],
        ], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinatura($corpo, self::SEGREDO, $agora);

        $resultado = $this->action()->execute('vinculo', (string) $this->vinculo->id, $corpo, $assinatura, $agora);

        $this->assertSame(202, $resultado['http']);
        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Recebido, $evento->status);
        $this->assertSame(['valido_ate' => '2027-01-31'], $evento->dados_minimos);
        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, 1);
    }
}
