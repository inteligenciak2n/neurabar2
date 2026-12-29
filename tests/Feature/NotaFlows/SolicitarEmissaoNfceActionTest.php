<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SolicitarEmissaoNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Models\Fiscal\FiscalNote;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Criação da tentativa de emissão com lock da comanda (T5.6, D3, D4).
 *
 * Referência do plano: SolicitarEmissaoNfceActionTest.
 */
class SolicitarEmissaoNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_chave_segue_a_d3(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $nota = app(SolicitarEmissaoNfceAction::class)->execute($atendimento, 'manual', (string) Str::uuid());

        $this->assertSame(
            sprintf('%s:%s:1', $venue->id, $atendimento->id),
            $nota->chave_idempotencia,
        );
        $this->assertSame(1, $nota->tentativa);
        $this->assertSame('manual', $nota->origem);
        $this->assertSame('salao', $nota->canal->value);
        $this->assertSame('nfce', $nota->tipo);
        $this->assertNotNull($nota->solicitada_por);
        $this->assertSame('10.00', (string) $nota->valor_total);

        $atual = $nota->fresh();
        $this->assertSame(FiscalNoteEstado::Pendente, $atual->estado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame($nota->chave_idempotencia, $requisicoes[0]['chaveIdempotencia']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'notaflows.nfce.solicitada',
        ]);
    }

    public function test_segunda_solicitacao_com_nota_viva_nao_cria_outra(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $action = app(SolicitarEmissaoNfceAction::class);
        $action->execute($atendimento, 'manual');

        try {
            $action->execute($atendimento, 'manual');
            $this->fail('Deveria recusar segunda nota viva.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_em_andamento', $e->codigo());
        }

        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_comanda_aberta_recusa(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue, ['status' => 'open']);

        try {
            app(SolicitarEmissaoNfceAction::class)->execute($atendimento, 'manual');
            $this->fail('Deveria recusar comanda aberta.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('comanda_nao_fechada', $e->codigo());
        }

        $this->assertSame(0, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_pagamento_nao_liquidado_recusa(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue, [
            'grand_total' => '10.00',
            'methods' => [['method' => 'cash', 'amount' => '5.00']],
        ]);

        try {
            app(SolicitarEmissaoNfceAction::class)->execute($atendimento, 'manual');
            $this->fail('Deveria recusar pagamento não liquidado.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('pagamento_nao_liquidado', $e->codigo());
        }
    }

    public function test_modulo_inativo_recusa(): void
    {
        $venue = $this->criarVenueComFiscal(moduloAtivo: false);
        $atendimento = $this->criarComandaFechadaPaga($venue);

        try {
            app(SolicitarEmissaoNfceAction::class)->execute($atendimento, 'manual');
            $this->fail('Deveria recusar módulo inativo.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('modulo_indisponivel', $e->codigo());
        }
    }
}
