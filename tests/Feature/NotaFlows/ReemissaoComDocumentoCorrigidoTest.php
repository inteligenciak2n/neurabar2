<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Tenant\Venue;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Corrige o documento de uma nota rejeitada e reemite com nova chave/corpo (T11.4, D6).
 *
 * Referência do plano: ReemissaoComDocumentoCorrigidoTest.
 */
class ReemissaoComDocumentoCorrigidoTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @return array{venue: Venue, attendance: Attendance, nota1: FiscalNote}
     */
    private function prepararRejeitadaComDocumento(string $documento): array
    {
        $venue = $this->criarVenueComFiscal(UserRole::Owner);
        $attendance = $this->criarComandaFechadaPaga($venue);
        $attendance->update(['customer_document' => $documento]);

        $nota1 = $this->criarNota($venue, $attendance, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
            'payload' => [
                'emitente' => (string) Str::uuid(),
                'serie' => 1,
                'destinatario' => ['documento' => $documento, 'indicador_ie' => 9],
            ],
            'payload_hash' => hash('sha256', json_encode(['destinatario' => ['documento' => $documento, 'indicador_ie' => 9]])),
        ]);

        return ['venue' => $venue, 'attendance' => $attendance->fresh(), 'nota1' => $nota1];
    }

    public function test_corrige_documento_reemite_com_nova_chave_e_novo_corpo(): void
    {
        $ctx = $this->prepararRejeitadaComDocumento('52998224725');
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->patch(route('fiscal-note.documento-consumidor', $ctx['nota1']->id), [
            'customer_document' => '11.222.333/0001-81',
        ])->assertRedirect(route('fiscal-note.index'))->assertStatus(303);

        $this->assertSame('11222333000181', $ctx['attendance']->fresh()->customer_document);

        $this->post(route('fiscal-note.reemitir', $ctx['nota1']->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $nota2 = FiscalNote::withoutGlobalScopes()
            ->where('attendance_id', $ctx['attendance']->id)
            ->where('tentativa', 2)
            ->firstOrFail();

        $this->assertSame(
            sprintf('%s:%s:2', $ctx['venue']->id, $ctx['attendance']->id),
            $nota2->chave_idempotencia,
        );
        $this->assertSame(FiscalNoteEstado::Pendente, $nota2->estado);
        $this->assertSame('11222333000181', $nota2->payload['destinatario']['documento']);
        $this->assertSame(9, $nota2->payload['destinatario']['indicador_ie']);
        $this->assertArrayNotHasKey('nome', $nota2->payload['destinatario']);

        $nota1 = $ctx['nota1']->fresh();
        $this->assertSame(FiscalNoteEstado::Rejeitada, $nota1->estado);
        $this->assertSame('52998224725', $nota1->payload['destinatario']['documento']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('11222333000181', $requisicoes[0]['corpo']['destinatario']['documento']);
        $this->assertSame($nota2->chave_idempotencia, $requisicoes[0]['chaveIdempotencia']);
    }

    public function test_limpar_documento_reemite_sem_destinatario(): void
    {
        $ctx = $this->prepararRejeitadaComDocumento('52998224725');
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->patchJson(route('fiscal-note.documento-consumidor', $ctx['nota1']->id), [
            'customer_document' => null,
        ])->assertStatus(200);

        $this->assertNull($ctx['attendance']->fresh()->customer_document);

        $this->post(route('fiscal-note.reemitir', $ctx['nota1']->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $nota2 = FiscalNote::withoutGlobalScopes()
            ->where('attendance_id', $ctx['attendance']->id)
            ->where('tentativa', 2)
            ->firstOrFail();

        $this->assertArrayNotHasKey('destinatario', $nota2->payload);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertArrayNotHasKey('destinatario', $requisicoes[0]['corpo']);
    }
}
