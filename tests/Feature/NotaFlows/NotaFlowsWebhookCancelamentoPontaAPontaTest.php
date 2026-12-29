<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsWebhookEvento;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Fluxo ponta a ponta do cancelamento: webhook `nota.cancelada` assinado →
 * job sync → GET → `confirmado`, com dedup at-least-once (T7.4, D7).
 *
 * Referência do plano: NotaFlowsWebhookCancelamentoPontaAPontaTest.
 */
class NotaFlowsWebhookCancelamentoPontaAPontaTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const SEGREDO = 'SEGREDO-CANCELAMENTO-PONTA-A-PONTA-XYZ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
        Cache::flush();
    }

    private function assinar(string $corpo, ?int $agora = null): string
    {
        $agora ??= time();

        return sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, self::SEGREDO));
    }

    private function postWebhook(NotaFlowsOrganizacao $vinculo, string $corpo): TestResponse
    {
        return $this->call('POST', route('api.notaflows.webhooks.vinculo', ['vinculo' => (string) $vinculo->id]), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_NOTAFLOWS_ASSINATURA' => $this->assinar($corpo),
        ], $corpo);
    }

    /**
     * @return array{0: FiscalNote, 1: string, 2: NotaFlowsOrganizacao}
     */
    private function prepararNotaComCancelamento(): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'autorizada_em' => now()->subMinutes(5),
            'cancelamento_estado' => 'solicitado',
            'cancelamento_tentativa' => 1,
            'cancelamento_solicitada_em' => now()->subMinute(),
            'cancelamento_chave_idempotencia' => 'venue:nota:cancel:1',
        ]);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill([
            'webhook_segredo' => self::SEGREDO,
            'webhook_estado' => NotaFlowsWebhookEstado::Ativo,
            'webhook_referencia' => (string) Str::uuid(),
        ])->save();

        return [$nota, $referencia, $vinculo->refresh()];
    }

    public function test_webhook_nota_cancelada_confirma_cancelamento(): void
    {
        [$nota, $referencia, $vinculo] = $this->prepararNotaComCancelamento();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
                'cancelada_em' => '2026-12-29T12:30:00-03:00',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $corpo = json_encode(['evento' => 'nota.cancelada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $this->postWebhook($vinculo, $corpo)->assertStatus(202);

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Cancelada, $atual->estado);
        $this->assertSame('confirmado', $atual->cancelamento_estado?->value);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('GET', $this->fake->requisicoes()[0]['metodo']);
        $this->assertSame('/v1/nfce/'.$referencia, $this->fake->requisicoes()[0]['caminho']);
    }

    public function test_evento_duplicado_nao_reaplica(): void
    {
        [$nota, $referencia, $vinculo] = $this->prepararNotaComCancelamento();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
            ],
        ]));

        $corpo = json_encode(['evento' => 'nota.cancelada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $this->postWebhook($vinculo, $corpo)->assertStatus(202);
        $this->postWebhook($vinculo, $corpo)
            ->assertStatus(200)
            ->assertJsonPath('duplicado', true);

        $this->assertSame(1, NotaFlowsWebhookEvento::query()->count());
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('confirmado', $nota->fresh()->cancelamento_estado?->value);
    }
}
