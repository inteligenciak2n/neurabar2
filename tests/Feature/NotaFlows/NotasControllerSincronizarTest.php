<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Rota POST sincronizar manual: 303, 404 por venue e 403 por papel (T6.5).
 *
 * Referência do plano: NotasControllerSincronizarTest.
 */
class NotasControllerSincronizarTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_sincronizar_manual_http(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'chave_acesso' => str_repeat('5', 44),
                'numero' => 12,
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $this->post(route('fiscal-note.notas.sincronizar', $nota->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Autorizada, $atual->estado);
        $this->assertSame(str_repeat('5', 44), $atual->chave_acesso);
    }

    public function test_sincronizar_manual_json_409_e_503(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $autorizada = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
        ]);

        $this->postJson(route('fiscal-note.notas.sincronizar', $autorizada->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'sincronizacao_nao_permitida');

        $referencia = (string) Str::uuid();
        $pendente = $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
        ]);
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        $this->postJson(route('fiscal-note.notas.sincronizar', $pendente->id))
            ->assertStatus(503)
            ->assertJsonPath('codigo', 'provedor_indisponivel');
    }

    public function test_nota_de_outro_venue_404(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $atendimentoA = $this->criarComandaFechadaPaga($venueA);
        $this->criarNota($venueA, $atendimentoA, ['estado' => FiscalNoteEstado::Pendente, 'referencia' => (string) Str::uuid()]);

        $venueB = Venue::factory()->create(['tax_id' => '99.888.777/0001-66', 'active' => true]);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $notaB = $this->criarNota($venueB, $atendimentoB, ['estado' => FiscalNoteEstado::Pendente, 'referencia' => (string) Str::uuid()]);

        $this->postJson(route('fiscal-note.notas.sincronizar', $notaB->id))->assertNotFound();
    }

    public function test_papel_sem_permissao_403(): void
    {
        $this->iniciarNotaFlows();
        $venue = $this->criarVenueComFiscal(UserRole::Attendant);
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, ['estado' => FiscalNoteEstado::Pendente, 'referencia' => (string) Str::uuid()]);

        $this->postJson(route('fiscal-note.notas.sincronizar', $nota->id))->assertForbidden();
    }
}
