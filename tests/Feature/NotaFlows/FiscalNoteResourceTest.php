<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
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
}
