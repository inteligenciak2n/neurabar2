<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Recursos e ações do painel apos sincronizacao (T6.5, D8).
 *
 * Referência do plano: FiscalNoteResourceTest.
 */
class FiscalNoteResourceTest extends TestCase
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

    public function test_acao_cancelar_e_bloco_cancelamento(): void
    {
        $agora = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $autorizadaEm = $agora->copy()->subMinutes(5);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => $autorizadaEm,
            'cancelamento_estado' => null,
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => $agora->copy()->subMinutes(31),
            'cancelamento_estado' => 'solicitado',
            'cancelamento_tentativa' => 1,
            'cancelamento_solicitada_em' => $agora->copy()->subMinutes(10),
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 3,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => $autorizadaEm,
            'cancelamento_estado' => 'recusado',
            'cancelamento_tentativa' => 1,
            'cancelamento_motivo_codigo' => 'nota_nao_cancelavel',
            'cancelamento_motivo_detalhe' => 'Fora do prazo',
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 4,
            'estado' => FiscalNoteEstado::EmContingencia,
            'referencia' => (string) Str::uuid(),
            'autorizada_em' => null,
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.estado', 'em_contingencia')
                ->where('notas.data.0.acoes.cancelar', false)
                ->where('notas.data.0.cancelamento.prazo_aviso_ate', null)
                ->where('notas.data.0.cancelamento.prazo_aviso_vencido', false)
                ->where('notas.data.1.estado', 'autorizada')
                ->where('notas.data.1.acoes.cancelar', true)
                ->where('notas.data.1.cancelamento.estado', 'recusado')
                ->where('notas.data.1.cancelamento.motivo_codigo', 'nota_nao_cancelavel')
                ->where('notas.data.1.cancelamento.motivo', 'Fora do prazo')
                ->where('notas.data.1.cancelamento.mensagem', 'This NFC-e cannot be cancelled in its current state.')
                ->where('notas.data.1.cancelamento.prazo_aviso_vencido', false)
                ->where('notas.data.2.estado', 'autorizada')
                ->where('notas.data.2.acoes.cancelar', false)
                ->where('notas.data.2.cancelamento.estado', 'solicitado')
                ->where('notas.data.2.cancelamento.tentativa', 1)
                ->where('notas.data.2.cancelamento.prazo_aviso_vencido', true)
                ->where('notas.data.3.estado', 'autorizada')
                ->where('notas.data.3.acoes.cancelar', true)
                ->where('notas.data.3.cancelamento.estado', null)
                ->where('notas.data.3.cancelamento.prazo_aviso_ate', $autorizadaEm->copy()->addMinutes(30)->toIso8601String())
                ->where('notas.data.3.cancelamento.prazo_aviso_vencido', false));
    }

    public function test_campos_e_acoes_apos_sincronizacao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'chave_acesso' => str_repeat('3', 44),
            'numero' => 55,
            'protocolo' => '135240000000055',
            'motivo_provedor' => null,
            'autorizada_em' => now(),
            'documento_xml' => true,
            'documento_pdf' => true,
            'sincronizacao_expirada_em' => null,
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
            'motivo_provedor' => 'Rejeição: Duplicidade',
            'documento_xml' => false,
            'documento_pdf' => false,
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 3,
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
            'documento_xml' => false,
            'documento_pdf' => false,
            'sincronizacao_expirada_em' => now(),
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.estado', 'pendente')
                ->where('notas.data.0.acoes.sincronizar', true)
                ->where('notas.data.0.acoes.reemitir', false)
                ->where('notas.data.0.acoes.baixar', false)
                ->where('notas.data.0.sincronizacao_expirada', true)
                ->where('notas.data.1.estado', 'rejeitada')
                ->where('notas.data.1.acoes.reemitir', true)
                ->where('notas.data.1.acoes.baixar', false)
                ->where('notas.data.1.motivo_provedor', 'Rejeição: Duplicidade')
                ->where('notas.data.2.estado', 'autorizada')
                ->where('notas.data.2.acoes.reemitir', false)
                ->where('notas.data.2.acoes.baixar', true)
                ->where('notas.data.2.acoes.sincronizar', false)
                ->where('notas.data.2.numero', 55)
                ->where('notas.data.2.chave_acesso', str_repeat('3', 44))
                ->where('notas.data.2.protocolo', '135240000000055')
                ->where('notas.data.2.documentos.xml', true)
                ->where('notas.data.2.documentos.pdf', true));
    }

    public function test_gate_producao_exposto_para_erro_em_producao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $motivo = 'Falha na emissão: certificado_nao_testado (teste o certificado)';

        $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Erro,
            'ambiente' => 'producao',
            'motivo_provedor' => $motivo,
            'created_at' => now(),
        ]);
        $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Erro,
            'ambiente' => 'homologacao',
            'motivo_provedor' => $motivo,
            'created_at' => now()->subMinute(),
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notas.data', 2)
                ->where('notas.data.0.estado', 'erro')
                ->where('notas.data.0.ambiente', 'producao')
                ->where('notas.data.0.motivo_provedor', $motivo)
                ->where('notas.data.0.gate_producao.codigo', 'certificado_nao_testado')
                ->where('notas.data.0.gate_producao.tipo', 'venue')
                ->where('notas.data.0.gate_producao.mensagem', 'Test the certificate in Settings > Fiscal before issuing in production.')
                ->where('notas.data.1.estado', 'erro')
                ->where('notas.data.1.ambiente', 'homologacao')
                ->where('notas.data.1.motivo_provedor', $motivo)
                ->where('notas.data.1.gate_producao', null));
    }

    public function test_gate_so_em_producao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Erro,
            'ambiente' => 'homologacao',
            'motivo_provedor' => 'producao_desabilitada',
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.ambiente', 'homologacao')
                ->where('notas.data.0.gate_producao', null));
    }

    public function test_mascara_documento_e_nao_expoe_payload(): void
    {
        $venue = $this->criarVenueComFiscal();

        $atendimentoSem = $this->criarComandaFechadaPaga($venue);
        $notaSem = $this->criarNota($venue, $atendimentoSem, [
            'estado' => FiscalNoteEstado::Rejeitada,
            'created_at' => now()->subMinutes(3),
        ]);

        $atendimentoCpf = $this->criarComandaFechadaPaga($venue);
        $atendimentoCpf->update(['customer_document' => '52998224725']);
        $notaCpf = $this->criarNota($venue, $atendimentoCpf, [
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
            'payload' => [
                'emitente' => (string) Str::uuid(),
                'destinatario' => ['documento' => '52998224725', 'indicador_ie' => 9],
            ],
            'created_at' => now()->subMinutes(2),
        ]);

        $atendimentoCnpj = $this->criarComandaFechadaPaga($venue);
        $atendimentoCnpj->update(['customer_document' => '11222333000181']);
        $notaCnpj = $this->criarNota($venue, $atendimentoCnpj, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'payload' => [
                'emitente' => (string) Str::uuid(),
                'destinatario' => ['documento' => '11222333000181', 'indicador_ie' => 9],
            ],
            'created_at' => now()->subMinute(),
        ]);

        $resposta = $this->get(route('fiscal-note.index'));
        $resposta->assertOk()->assertInertia(fn ($page) => $page
            ->where('notas.data.0.id', (string) $notaCnpj->id)
            ->where('notas.data.0.documento_consumidor_mascarado', '**.***.333/0001-**')
            ->where('notas.data.0.acoes.editar_documento', false)
            ->where('notas.data.1.id', (string) $notaCpf->id)
            ->where('notas.data.1.documento_consumidor_mascarado', '***.982.247-**')
            ->where('notas.data.1.acoes.editar_documento', true)
            ->missing('notas.data.1.payload')
            ->where('notas.data.2.id', (string) $notaSem->id)
            ->where('notas.data.2.documento_consumidor_mascarado', null));

        $conteudo = (string) $resposta->getContent();
        $this->assertStringNotContainsString('52998224725', $conteudo);
        $this->assertStringNotContainsString('11222333000181', $conteudo);
    }

    public function test_gate_so_em_estado_erro(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Rejeitada,
            'ambiente' => 'producao',
            'motivo_provedor' => 'csrt_nao_configurado',
        ]);

        $this->get(route('fiscal-note.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notas.data.0.estado', 'rejeitada')
                ->where('notas.data.0.ambiente', 'producao')
                ->where('notas.data.0.gate_producao', null));
    }
}
