<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Painel de notas fiscais (T5.8, D9, D14).
 *
 * Referência do plano: FiscalNoteDashboardTest.
 */
class FiscalNoteDashboardTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_props_trazem_bloco_cancelamento(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => now(),
            'cancelamento_estado' => null,
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.acoes.cancelar', true)
                ->where('notas.data.0.cancelamento.estado', null)
                ->where('notas.data.0.cancelamento.tentativa', 0)
                ->where('notas.data.0.cancelamento.motivo_codigo', null)
                ->where('notas.data.0.cancelamento.prazo_aviso_vencido', false)
                ->has('notas.data.0.cancelamento.prazo_aviso_ate')
                ->missing('notas.data.0.cancelamento_justificativa')
                ->missing('notas.data.0.cancelamento_chave_idempotencia'));
    }

    public function test_aviso_de_prazo_vencido_na_prop(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => $agora->copy()->subMinutes(31),
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => $agora->copy()->subMinutes(10),
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.cancelamento.prazo_aviso_vencido', false)
                ->where(
                    'notas.data.0.cancelamento.prazo_aviso_ate',
                    $agora->copy()->subMinutes(10)->addMinutes(30)->toIso8601String(),
                )
                ->where('notas.data.1.cancelamento.prazo_aviso_vencido', true)
                ->where(
                    'notas.data.1.cancelamento.prazo_aviso_ate',
                    $agora->copy()->subMinutes(31)->addMinutes(30)->toIso8601String(),
                ));
    }

    public function test_painel_lista_notas_com_estado_e_motivo(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $bloqueada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::BloqueadaProvedor,
            'motivo_codigo' => 'emissao_bloqueada_por_inadimplencia',
            'motivo_detalhe' => ['erros' => [['campo' => 'conta', 'mensagem' => 'Fatura em aberto']]],
        ]);
        $recusada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Recusada,
            'motivo_codigo' => 'troco_sem_pagamento_dinheiro',
        ]);
        $pendente = $this->criarNota($venue, $atendimento, [
            'tentativa' => 3,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('FiscalNote/Index')
                ->has('notas.data', 3)
                ->where('notas.data.0.estado', 'pendente')
                ->where('notas.data.0.codigo_comanda', 'A1')
                ->where('notas.data.0.acoes.reenviar', false)
                ->where('notas.data.0.acoes.reemitir', false)
                ->where('notas.data.1.estado', 'recusada')
                ->where('notas.data.1.mensagem', 'Cash change requires a cash payment.')
                ->where('notas.data.1.acoes.reenviar', false)
                ->where('notas.data.1.acoes.reemitir', true)
                ->where('notas.data.2.estado', 'bloqueada_provedor')
                ->where('notas.data.2.motivo_codigo', 'emissao_bloqueada_por_inadimplencia')
                ->where('notas.data.2.mensagem', 'Issuance is blocked by the fiscal provider due to an open invoice.')
                ->where('notas.data.2.motivo_detalhe.erros.0.campo', 'conta')
                ->where('notas.data.2.acoes.reenviar', true)
                ->where('notas.data.2.acoes.reemitir', false)
                ->where('contagens.bloqueada_provedor', 1)
                ->where('contagens.pendente', 1)
                ->where('contagens.recusada', 1));
    }

    public function test_painel_lista_so_notas_do_venue(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $atendimentoA = $this->criarComandaFechadaPaga($venueA);
        $notaA = $this->criarNota($venueA, $atendimentoA);

        $venueB = Venue::factory()->create(['tax_id' => '88.777.666/0001-55', 'active' => true]);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $this->criarNota($venueB, $atendimentoB, ['tentativa' => 1]);
        $this->criarNota($venueB, $atendimentoB, ['tentativa' => 2]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notas.data', 1)
                ->where('notas.data.0.id', $notaA->id)
                ->where('contagens.aguardando', 1));
    }

    public function test_sem_nota_lista_comandas_fechadas_pagas_sem_nota(): void
    {
        $venue = $this->criarVenueComFiscal();

        $elegivel = $this->criarComandaFechadaPaga($venue, ['code' => 'SEM1']);

        $comNota = $this->criarComandaFechadaPaga($venue, ['code' => 'COMNOTA']);
        $this->criarNota($venue, $comNota);

        $aberta = $this->criarComandaFechadaPaga($venue, ['code' => 'ABERTA', 'status' => 'open']);

        $antiga = $this->criarComandaFechadaPaga($venue, ['code' => 'ANTIGA']);
        $antiga->update(['closed_at' => now()->subDays(31)]);

        $naoLiquidada = $this->criarComandaFechadaPaga($venue, [
            'code' => 'PARCIAL',
            'grand_total' => '10.00',
            'methods' => [['method' => 'cash', 'amount' => '5.00']],
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('semNota', 1)
                ->where('semNota.0.id', $elegivel->id)
                ->where('semNota.0.codigo_comanda', 'SEM1')
                ->where('semNota.0.canal', 'salao')
                ->where('semNota.0.grand_total', '10.00'));

        $payload = $this->get(route('fiscal-note.index'))->viewData('page')['props']['semNota'];
        $ids = array_column($payload, 'id');

        $this->assertContains($elegivel->id, $ids);
        $this->assertNotContains($comNota->id, $ids);
        $this->assertNotContains($aberta->id, $ids);
        $this->assertNotContains($antiga->id, $ids);
        $this->assertNotContains($naoLiquidada->id, $ids);
    }

    public function test_resource_nao_expoe_payload_chave_nem_usuario(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'payload' => ['emitente' => (string) Str::uuid(), 'itens' => []],
            'payload_hash' => str_repeat('a', 64),
            'solicitada_por' => (string) Str::uuid(),
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.id', $nota->id)
                ->missing('notas.data.0.payload')
                ->missing('notas.data.0.payload_hash')
                ->missing('notas.data.0.chave_idempotencia')
                ->missing('notas.data.0.solicitada_por'));

        $conteudo = (string) $this->get(route('fiscal-note.index'))->getContent();
        $this->assertStringNotContainsString($nota->chave_idempotencia, $conteudo);
    }

    public function test_atendente_nao_acessa_o_painel(): void
    {
        $this->criarVenueComFiscal(UserRole::Attendant);

        $this->get(route('fiscal-note.index'))->assertForbidden();
    }

    public function test_props_trazem_estados_novos_documentos_e_alerta(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'documento_xml' => true,
            'documento_pdf' => true,
            'motivo_provedor' => null,
            'sincronizacao_expirada_em' => null,
        ]);

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail();
        $settings->forceFill(['certificado_alerta_vencimento_em' => now()])->save();
        $alertaEsperado = $settings->fresh()->certificado_alerta_vencimento_em->toIso8601String();

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('contagens.autorizada', 1)
                ->where('contagens.rejeitada', 0)
                ->where('contagens.denegada', 0)
                ->where('contagens.cancelada', 0)
                ->where('contagens.erro', 0)
                ->where('contagens.em_contingencia', 0)
                ->where('contagens.indeterminada', 0)
                ->where('certificadoAlerta', $alertaEsperado)
                ->where('notas.data.0.acoes.baixar', true)
                ->where('notas.data.0.acoes.reemitir', false)
                ->where('notas.data.0.documentos.xml', true)
                ->where('notas.data.0.documentos.pdf', true));
    }

    public function test_props_nao_vazam_segredo_nem_url(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        $segredo = 'SEGREDO-PROPS-NAO-VAZA-XYZ';
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill([
            'webhook_segredo' => $segredo,
            'webhook_estado' => 'ativo',
            'webhook_referencia' => (string) Str::uuid(),
            'webhook_ultimo_erro_codigo' => null,
        ])->save();

        $conteudo = (string) $this->get(route('fiscal-note.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString($segredo, $conteudo);
        $this->assertStringNotContainsString('/api/notaflows/webhooks', $conteudo);
    }

    public function test_filtro_por_estado_autorizada(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        $this->get(route('fiscal-note.index', ['estado' => 'autorizada']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notas.data', 1)
                ->where('notas.data.0.estado', 'autorizada')
                ->where('filtro', 'autorizada'));
    }

    public function test_motivo_do_provedor_chega_como_texto(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $motivo = '<script>alert("xss")</script> Rejeição SEFAZ';

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
            'motivo_provedor' => $motivo,
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.motivo_provedor', $motivo));

        $vue = (string) file_get_contents(resource_path('js/Pages/FiscalNote/Index.vue'));
        $this->assertStringNotContainsString('v-html', $vue);
    }

    public function test_sem_alerta_de_certificado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->criarNota($venue, $atendimento, ['estado' => FiscalNoteEstado::Pendente, 'referencia' => (string) Str::uuid()]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('certificadoAlerta', null));
    }

    public function test_filtro_invalido_e_ignorado(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, ['tentativa' => 1]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::BloqueadaProvedor,
            'motivo_codigo' => 'teto_de_consumo_atingido',
        ]);

        $this->get(route('fiscal-note.index', ['estado' => 'xyz']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notas.data', 2)
                ->where('filtro', null));

        $this->get(route('fiscal-note.index', ['estado' => 'bloqueada_provedor']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notas.data', 1)
                ->where('notas.data.0.estado', 'bloqueada_provedor')
                ->where('filtro', 'bloqueada_provedor'));
    }
}
