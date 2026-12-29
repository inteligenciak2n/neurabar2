<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ReemitirNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\OrderItem;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Reemissão com nova tentativa/chave e bloqueio de duplicidade (T5.7, D4c, D9).
 *
 * Referência do plano: ReemitirNfceActionTest.
 */
class ReemitirNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_recusa_quando_ha_nota_com_referencia(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
        ]);

        try {
            app(ReemitirNfceAction::class)->execute($nota, (string) Str::uuid());
            $this->fail('Nota com referência bloqueia reemissão.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_ja_existe_no_provedor', $e->codigo());
        }

        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_reemite_apos_rejeitada_com_referencia(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $rejeitada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Rejeitada,
            'referencia' => (string) Str::uuid(),
            'motivo_provedor' => 'Rejeição: Duplicidade de NF-e',
            'payload' => null,
        ]);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $nova = app(ReemitirNfceAction::class)->execute($rejeitada, (string) Str::uuid());

        $this->assertSame(2, $nova->tentativa);
        $this->assertSame(sprintf('%s:%s:2', $venue->id, $atendimento->id), $nova->chave_idempotencia);
        $this->assertNotSame($rejeitada->chave_idempotencia, $nova->chave_idempotencia);
        $this->assertSame(FiscalNoteEstado::Pendente, $nova->fresh()->estado);
        $this->assertSame(FiscalNoteEstado::Rejeitada, $rejeitada->fresh()->estado);
        $this->assertSame(2, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_recusa_com_nota_viva(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $recusada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Recusada,
            'motivo_codigo' => 'validacao_falhou',
        ]);
        $viva = $this->criarNota($venue, $atendimento, [
            'tentativa' => 2,
            'estado' => FiscalNoteEstado::Aguardando,
        ]);

        try {
            app(ReemitirNfceAction::class)->execute($recusada, (string) Str::uuid());
            $this->fail('Nota viva bloqueia reemissão.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_em_andamento', $e->codigo());
        }

        $this->assertSame(2, FiscalNote::withoutGlobalScopes()->count());
        $this->assertSame(FiscalNoteEstado::Aguardando, $viva->fresh()->estado);
    }

    public function test_bloqueada_por_venue_incompleto_nao_pode_reemitir(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Bloqueada,
            'motivo_codigo' => 'venue_fiscal_incompleto',
        ]);

        try {
            app(ReemitirNfceAction::class)->execute($nota, (string) Str::uuid());
            $this->fail('Bloqueio por venue incompleto é reenvio, não reemissão.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('estado_nao_permite_reemissao', $e->codigo());
        }
    }

    public function test_reemitir_bloqueada_por_dado_cria_tentativa_2_com_nova_chave(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $item = OrderItem::query()->where('order_id', $atendimento->orders()->first()->id)->firstOrFail();

        // Snapshot antigo com NCM obsoleto deve ser substituído na tentativa 2.
        $item->gravarSnapshotFiscal([
            'versao' => 1,
            'gerado_em' => now()->utc()->toIso8601ZuluString(),
            'origem_item' => 'produto',
            'origem_id' => (string) $item->product_id,
            'crt' => 1,
            'codigo' => (string) $item->product_id,
            'descricao' => 'Antigo',
            'ncm' => '11111111',
            'cfop' => '5102',
            'unidade' => 'UN',
            'gtin' => null,
            'origem' => 0,
            'perfil_tributario' => 'padrao',
            'csosn' => '102',
            'tributacao' => ['icms' => ['origem' => 0, 'csosn' => '102'], 'pis' => ['cst' => '49'], 'cofins' => ['cst' => '49']],
            'fontes' => [],
        ]);

        $bloqueada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Bloqueada,
            'motivo_codigo' => 'catalogo_fiscal_incompleto',
        ]);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $nova = app(ReemitirNfceAction::class)->execute($bloqueada, (string) Str::uuid());

        $this->assertSame(2, $nova->tentativa);
        $this->assertSame(sprintf('%s:%s:2', $venue->id, $atendimento->id), $nova->chave_idempotencia);
        $this->assertNotSame($bloqueada->chave_idempotencia, $nova->chave_idempotencia);
        $this->assertSame(FiscalNoteEstado::Pendente, $nova->fresh()->estado);
        $this->assertSame(FiscalNoteEstado::Bloqueada, $bloqueada->fresh()->estado);
        $this->assertSame(2, FiscalNote::withoutGlobalScopes()->count());

        $this->assertSame('21069090', $item->fresh()->fiscal_snapshot['ncm']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame($nova->chave_idempotencia, $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('21069090', $requisicoes[0]['corpo']['itens'][0]['ncm']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'notaflows.nfce.reemitida']);
    }

    public function test_reemissao_nunca_gera_duas_notas_com_referencia(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $recusada = $this->criarNota($venue, $atendimento, [
            'tentativa' => 1,
            'estado' => FiscalNoteEstado::Recusada,
            'motivo_codigo' => 'validacao_falhou',
            'payload' => null,
        ]);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $reemitida = app(ReemitirNfceAction::class)->execute($recusada, (string) Str::uuid());
        $this->assertNotNull($reemitida->fresh()->referencia);

        try {
            app(ReemitirNfceAction::class)->execute($recusada->fresh(), (string) Str::uuid());
            $this->fail('Com referência existente, reemissão deve ser recusada.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('nota_ja_existe_no_provedor', $e->codigo());
        }

        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->whereNotNull('referencia')->count());
    }
}
