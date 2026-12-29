<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Enums\NotaFlowsWebhookEventoStatus;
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
 * Fluxo ponta a ponta: entrega assinada → job sync → nota terminal (T6.6).
 *
 * Referência do plano: NotaFlowsWebhookPontaAPontaTest.
 */
class NotaFlowsWebhookPontaAPontaTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const SEGREDO = 'SEGREDO-PONTA-A-PONTA-XYZ';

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

    private function prepararCenario(): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
            'proxima_sincronizacao_em' => now()->addMinutes(2),
        ]);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill([
            'webhook_segredo' => self::SEGREDO,
            'webhook_estado' => NotaFlowsWebhookEstado::Ativo,
            'webhook_referencia' => (string) Str::uuid(),
        ])->save();

        return [$venue, $nota, $referencia, $vinculo->refresh()];
    }

    public function test_webhook_leva_nota_pendente_a_autorizada(): void
    {
        [, $nota, $referencia, $vinculo] = $this->prepararCenario();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'chave_acesso' => str_repeat('2', 44),
                'numero' => 31,
                'protocolo' => '135240000000031',
                'codigo_status' => 100,
                'autorizada_em' => '2026-12-29T12:00:00-03:00',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $this->postWebhook($vinculo, $corpo)->assertStatus(202);

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Autorizada, $atual->estado);
        $this->assertSame(str_repeat('2', 44), $atual->chave_acesso);
        $this->assertSame(31, $atual->numero);
        $this->assertTrue($atual->documento_xml);
        $this->assertTrue($atual->documento_pdf);
        $this->assertNull($atual->proxima_sincronizacao_em);

        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Processado, $evento->status);
    }

    public function test_webhook_rejeitada_exibe_motivo(): void
    {
        [, $nota, $referencia, $vinculo] = $this->prepararCenario();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'rejeitada',
                'ambiente' => 'homologacao',
                'codigo_status' => 204,
                'motivo' => 'Rejeição: Duplicidade de NF-e',
                'documentos' => ['xml' => false, 'pdf' => false],
            ],
        ]));

        $corpo = json_encode(['evento' => 'nota.rejeitada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $this->postWebhook($vinculo, $corpo)->assertStatus(202);

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Rejeitada, $atual->estado);
        $this->assertSame('Rejeição: Duplicidade de NF-e', $atual->motivo_provedor);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.estado', 'rejeitada')
                ->where('notas.data.0.motivo_provedor', 'Rejeição: Duplicidade de NF-e')
                ->where('notas.data.0.acoes.reemitir', true));
    }
}
