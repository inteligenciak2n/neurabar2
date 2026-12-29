<?php

namespace Tests\Feature\NotaFlows;

use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Tenant\Venue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Receptor público de webhooks: HMAC, limite, dedup, throttle e sem vazamento (T6.4, D1, D12).
 *
 * Referência do plano: NotaFlowsWebhookControllerTest.
 */
class NotaFlowsWebhookControllerTest extends TestCase
{
    use RefreshAllDatabases;

    private const SEGREDO = 'SEGREDO-RECEPTOR-XYZ';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.webhook.tolerancia_segundos' => 300,
            'notaflows.webhook.max_corpo_bytes' => 262144,
            'notaflows.webhook.limite_por_minuto' => 600,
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
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarVinculo(string $segredo = self::SEGREDO, array $overrides = []): NotaFlowsOrganizacao
    {
        $venue = Venue::factory()->create(['active' => true]);

        return NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo($segredo)->create(array_merge([
            'venue_id' => $venue->id,
        ], $overrides));
    }

    private function urlVinculo(NotaFlowsOrganizacao|string $vinculo): string
    {
        $id = $vinculo instanceof NotaFlowsOrganizacao ? (string) $vinculo->id : $vinculo;

        return route('api.notaflows.webhooks.vinculo', ['vinculo' => $id]);
    }

    private function assinar(string $corpo, string $segredo, ?int $agora = null): string
    {
        $agora ??= time();

        return sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, $segredo));
    }

    private function postCru(string $url, string $corpo, ?string $assinatura): TestResponse
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        if ($assinatura !== null) {
            $server['HTTP_X_NOTAFLOWS_ASSINATURA'] = $assinatura;
        }

        return $this->call('POST', $url, [], [], [], $server, $corpo);
    }

    public function test_entrega_valida_202_persiste_e_despacha(): void
    {
        Queue::fake();

        $vinculo = $this->criarVinculo();
        $referencia = (string) Str::uuid();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $response = $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO));

        $response->assertStatus(202)->assertJsonPath('recebido', true);

        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame('vinculo', $evento->origem_tipo);
        $this->assertSame((string) $vinculo->id, $evento->origem_id);
        $this->assertSame('nota.autorizada', $evento->evento);
        $this->assertSame($referencia, $evento->referencia);
        $this->assertSame('recebido', $evento->status->value);
        $this->assertSame(hash('sha256', 'vinculo|'.$vinculo->id.'|nota.autorizada|'.$referencia), $evento->dedup_hash);
        $this->assertNotNull($vinculo->fresh()->webhook_ultima_entrega_em);

        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, fn ($job) => $job->eventoId === (string) $evento->id);
    }

    public function test_assinatura_valida_com_corpo_adulterado_401(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinar($corpo, self::SEGREDO);
        $adulterado = str_replace('nota.autorizada', 'nota.autorizadX', $corpo);

        $this->postCru($this->urlVinculo($vinculo), $adulterado, $assinatura)
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'assinatura_invalida');

        $this->assertSame(0, NotaFlowsWebhookEvento::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_assinatura_usa_timestamp_ponto_corpo(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $agora = time();
        $semPrefixo = sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $corpo, self::SEGREDO));

        $this->postCru($this->urlVinculo($vinculo), $corpo, $semPrefixo)->assertStatus(401);

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO, $agora))
            ->assertStatus(202);
    }

    public function test_sem_assinatura_401(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        $this->postCru($this->urlVinculo($vinculo), $corpo, null)
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'assinatura_invalida');
    }

    public function test_segredo_errado_401(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, 'SEGREDO-ERRADO'))
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'assinatura_invalida');
    }

    public function test_timestamp_fora_da_janela_401(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO, time() - 301))
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'assinatura_invalida');
    }

    public function test_vinculo_inexistente_responde_igual_ao_segredo_errado(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $assinatura = $this->assinar($corpo, self::SEGREDO);

        $segredoErrado = $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, 'SEGREDO-ERRADO'));
        $inexistente = $this->postCru($this->urlVinculo((string) Str::uuid()), $corpo, $assinatura);

        $this->assertSame(401, $segredoErrado->getStatusCode());
        $this->assertSame(401, $inexistente->getStatusCode());
        $this->assertSame($segredoErrado->json(), $inexistente->json());
        $this->assertSame(['codigo' => 'assinatura_invalida'], $inexistente->json());
    }

    public function test_vinculo_sem_segredo_401(): void
    {
        Queue::fake();
        $venue = Venue::factory()->create(['active' => true]);
        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create(['venue_id' => $venue->id]);
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, 'qualquer'))
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'assinatura_invalida');
    }

    public function test_corpo_grande_demais_413_sem_consultar_banco(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        config(['notaflows.webhook.max_corpo_bytes' => 100]);
        $corpo = str_repeat('a', 101);

        DB::connection('saas')->flushQueryLog();
        DB::connection('saas')->enableQueryLog();

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO))
            ->assertStatus(413)
            ->assertJsonPath('codigo', 'corpo_grande_demais');

        $this->assertSame([], DB::connection('saas')->getQueryLog());
    }

    public function test_json_invalido_com_assinatura_valida_400(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = '{invalido';

        $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO))
            ->assertStatus(400)
            ->assertJsonPath('codigo', 'corpo_invalido');

        $this->assertSame(0, NotaFlowsWebhookEvento::query()->count());
    }

    public function test_assinatura_de_outro_vinculo_401(): void
    {
        Queue::fake();
        $vinculoA = $this->criarVinculo('SEGREDO-A');
        $vinculoB = $this->criarVinculo('SEGREDO-B');
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        $this->postCru($this->urlVinculo($vinculoA), $corpo, $this->assinar($corpo, 'SEGREDO-B'))
            ->assertStatus(401);

        $this->postCru($this->urlVinculo($vinculoA), $corpo, $this->assinar($corpo, 'SEGREDO-A'))
            ->assertStatus(202);

        $this->assertSame(1, NotaFlowsWebhookEvento::query()->count());
    }

    public function test_erro_de_banco_503_sem_despacho(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);

        NotaFlowsWebhookEvento::creating(static function (): void {
            throw new QueryException('saas', 'insert', [], new \PDOException('db down'));
        });

        try {
            $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO))
                ->assertStatus(503)
                ->assertJsonPath('codigo', 'indisponivel');
        } finally {
            NotaFlowsWebhookEvento::flushEventListeners();
        }

        Queue::assertNothingPushed();
    }

    public function test_transferencia_usa_segredo_da_transferencia(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo('SEGREDO-VINCULO');
        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $vinculo->venue_id,
        ]);
        $transferencia->forceFill(['webhook_habilitado' => true, 'webhook_segredo' => 'SEGREDO-TRANSFERENCIA'])->save();

        $corpo = json_encode(['evento' => 'transferencia.concluida'], JSON_THROW_ON_ERROR);
        $url = route('api.notaflows.webhooks.transferencia', ['transferencia' => (string) $transferencia->id]);

        $this->postCru($url, $corpo, $this->assinar($corpo, 'SEGREDO-VINCULO'))->assertStatus(401);

        $this->postCru($url, $corpo, $this->assinar($corpo, 'SEGREDO-TRANSFERENCIA'))
            ->assertStatus(202);

        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame('transferencia', $evento->origem_tipo);
        $this->assertSame((string) $transferencia->id, $evento->origem_id);
        Queue::assertPushed(ProcessarWebhookNotaFlowsJob::class, 1);
    }

    public function test_throttle_por_vinculo_isolado(): void
    {
        Queue::fake();
        config(['notaflows.webhook.limite_por_minuto' => 2]);

        $vinculoA = $this->criarVinculo('SEGREDO-A');
        $vinculoB = $this->criarVinculo('SEGREDO-B');

        for ($i = 0; $i < 2; $i++) {
            $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
            $this->postCru($this->urlVinculo($vinculoA), $corpo, $this->assinar($corpo, 'SEGREDO-A'))
                ->assertStatus(202);
        }

        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $this->postCru($this->urlVinculo($vinculoA), $corpo, $this->assinar($corpo, 'SEGREDO-A'))
            ->assertStatus(429);

        $this->postCru($this->urlVinculo($vinculoB), $corpo, $this->assinar($corpo, 'SEGREDO-B'))
            ->assertStatus(202);
    }

    public function test_uuid_malformado_cai_no_404_do_roteador_sem_banco(): void
    {
        DB::connection('saas')->flushQueryLog();
        DB::connection('saas')->enableQueryLog();

        $this->postCru('/api/notaflows/webhooks/vinculos/nao-e-uuid', '{}', 't=1,v1=abc')
            ->assertNotFound();

        $this->assertSame([], DB::connection('saas')->getQueryLog());
    }

    public function test_resposta_nao_vaza_segredo_nem_corpo(): void
    {
        Queue::fake();
        $vinculo = $this->criarVinculo();
        $corpo = json_encode([
            'evento' => 'nota.autorizada',
            'referencia' => (string) Str::uuid(),
            'segredo_do_corpo' => 'VALOR-SENSIVEL-DO-CORPO',
        ], JSON_THROW_ON_ERROR);

        Log::spy();

        $invalida = $this->postCru($this->urlVinculo($vinculo), $corpo, 't=1,v1='.str_repeat('b', 64));
        $this->assertStringNotContainsString(self::SEGREDO, (string) $invalida->getContent());
        $this->assertStringNotContainsString('VALOR-SENSIVEL-DO-CORPO', (string) $invalida->getContent());

        $valida = $this->postCru($this->urlVinculo($vinculo), $corpo, $this->assinar($corpo, self::SEGREDO));
        $this->assertStringNotContainsString(self::SEGREDO, (string) $valida->getContent());
        $this->assertStringNotContainsString('VALOR-SENSIVEL-DO-CORPO', (string) $valida->getContent());

        Log::shouldHaveReceived('warning')->withArgs(function (string $mensagem, array $contexto): bool {
            $this->assertSame('notaflows.webhook.assinatura_invalida', $mensagem);
            $this->assertStringNotContainsString(self::SEGREDO, (string) json_encode($contexto));
            $this->assertStringNotContainsString('VALOR-SENSIVEL-DO-CORPO', (string) json_encode($contexto));
            $this->assertArrayNotHasKey('corpo', $contexto);
            $this->assertArrayNotHasKey('assinatura', $contexto);

            return true;
        });
    }
}
