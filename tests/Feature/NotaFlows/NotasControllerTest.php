<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Product;
use App\Models\Orders\OrderItem;
use App\Models\Tenant\Venue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Ações HTTP emitir/reenviar/reemitir e guardas de papel/venue (T5.7, D9).
 *
 * Referência do plano: NotasControllerTest.
 */
class NotasControllerTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_emitir_cria_nota_e_emite(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('fiscal-note.emitir', $atendimento->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $atendimento->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame(1, $nota->tentativa);
        $this->assertNotNull($nota->solicitada_por);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertDatabaseHas('audit_logs', ['action' => 'notaflows.nfce.solicitada']);
    }

    public function test_reenviar_apos_5xx_usa_a_mesma_chave(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));

        $this->post(route('fiscal-note.emitir', $atendimento->id))->assertStatus(303);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $atendimento->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->estado);

        (new EmitirNfceJob($venue->id, $nota->id))->failed(new RuntimeException('esgotado'));
        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Falhou, $nota->estado);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('fiscal-note.reenviar', $nota->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $nota = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
    }

    public function test_reemitir_apos_422_cria_tentativa_2_com_nova_chave(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $item = OrderItem::query()->where('order_id', $atendimento->orders()->first()->id)->firstOrFail();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsValidacaoException(
            'NotaFlows 422 troco_sem_pagamento_dinheiro: inválido.',
            422,
            'troco_sem_pagamento_dinheiro',
            'titulo',
        ));

        $this->post(route('fiscal-note.emitir', $atendimento->id))->assertStatus(303);

        $nota1 = FiscalNote::withoutGlobalScopes()->where('attendance_id', $atendimento->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Recusada, $nota1->estado);

        Product::query()->whereKey($item->product_id)->update(['ncm' => '22030000']);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('fiscal-note.reemitir', $nota1->id))
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $nota2 = FiscalNote::withoutGlobalScopes()
            ->where('attendance_id', $atendimento->id)
            ->where('tentativa', 2)
            ->firstOrFail();

        $this->assertSame(sprintf('%s:%s:2', $venue->id, $atendimento->id), $nota2->chave_idempotencia);
        $this->assertSame(FiscalNoteEstado::Pendente, $nota2->estado);
        $this->assertSame(FiscalNoteEstado::Recusada, $nota1->fresh()->estado);
        $this->assertSame('22030000', $item->fresh()->fiscal_snapshot['ncm']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertStringEndsWith(':1', (string) $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringEndsWith(':2', (string) $requisicoes[1]['chaveIdempotencia']);
        $this->assertNotSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame('22030000', $requisicoes[1]['corpo']['itens'][0]['ncm']);
    }

    public function test_403_inadimplencia_aparece_no_painel_e_reenvio_funciona_depois(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 emissao_bloqueada_por_inadimplencia: fatura em aberto.',
            403,
            'emissao_bloqueada_por_inadimplencia',
            'titulo',
        ));

        $this->post(route('fiscal-note.emitir', $atendimento->id))->assertStatus(303);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $atendimento->id)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::BloqueadaProvedor, $nota->estado);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('FiscalNote/Index')
                ->where('notas.data.0.estado', 'bloqueada_provedor')
                ->where('notas.data.0.motivo_codigo', 'emissao_bloqueada_por_inadimplencia')
                ->where('notas.data.0.acoes.reenviar', true));

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('fiscal-note.reenviar', $nota->id))->assertStatus(303);

        $this->assertSame(FiscalNoteEstado::Pendente, $nota->fresh()->estado);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_comanda_de_outro_venue_retorna_404(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $venueB = Venue::factory()->create(['tax_id' => '99.888.777/0001-66', 'active' => true]);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);

        $this->postJson(route('fiscal-note.emitir', $atendimentoB->id))->assertNotFound();

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_papeis_sem_permissao_recebem_403(): void
    {
        $venueAttendant = $this->criarVenueComFiscal(UserRole::Attendant);
        $atendimentoAttendant = $this->criarComandaFechadaPaga($venueAttendant);

        $this->get(route('fiscal-note.index'))->assertForbidden();
        $this->postJson(route('fiscal-note.emitir', $atendimentoAttendant->id))->assertForbidden();

        $venueSecao = $this->criarVenueComFiscal(UserRole::SectionManager);
        $atendimentoSecao = $this->criarComandaFechadaPaga($venueSecao);

        $this->get(route('fiscal-note.index'))->assertForbidden();
        $this->postJson(route('fiscal-note.emitir', $atendimentoSecao->id))->assertForbidden();

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_modulo_inativo_bloqueia(): void
    {
        $venue = $this->criarVenueComFiscal(moduloAtivo: false);
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->get(route('fiscal-note.index'))->assertForbidden();
        $this->postJson(route('fiscal-note.emitir', $atendimento->id))->assertForbidden();
    }

    public function test_duplo_clique_nao_duplica(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('fiscal-note.emitir', $atendimento->id))->assertStatus(303);

        $this->postJson(route('fiscal-note.emitir', $atendimento->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'nota_em_andamento')
            ->assertJsonStructure(['codigo', 'message']);

        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_emitir_comanda_aberta_retorna_409(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue, ['status' => 'open']);

        $this->postJson(route('fiscal-note.emitir', $atendimento->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'comanda_nao_fechada');
    }
}
