<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ReenviarEmissaoNfceAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Jobs\NotaFlows\EmitirNfceJob;
use App\Models\Fiscal\FiscalNote;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Reenvio idempotente da mesma tentativa (T5.7, D9).
 *
 * Referência do plano: ReenviarEmissaoNfceActionTest.
 */
class ReenviarEmissaoNfceActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_pendente_nao_pode_ser_reenviada(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => (string) Str::uuid(),
        ]);

        try {
            app(ReenviarEmissaoNfceAction::class)->execute($nota, (string) Str::uuid());
            $this->fail('Pendente não pode ser reenviada.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('estado_nao_permite_reenvio', $e->codigo());
        }

        $this->assertSame(FiscalNoteEstado::Pendente, $nota->fresh()->estado);
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_bloqueada_por_catalogo_nao_pode_ser_reenviada(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Bloqueada,
            'motivo_codigo' => 'catalogo_fiscal_incompleto',
        ]);

        try {
            app(ReenviarEmissaoNfceAction::class)->execute($nota, (string) Str::uuid());
            $this->fail('Bloqueada por catálogo não pode ser reenviada.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('estado_nao_permite_reenvio', $e->codigo());
        }
    }

    public function test_falhou_pode_ser_reenviada_preservando_chave_e_payload(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento);
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: fora do ar.',
            503,
            'servico_indisponivel',
            'titulo',
        ));
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        EmitirNfceJob::dispatch($venue->id, $nota->id);
        $this->assertSame(FiscalNoteEstado::Aguardando, $nota->fresh()->estado);

        (new EmitirNfceJob($venue->id, $nota->id))->failed(new RuntimeException('esgotou'));
        $this->assertSame(FiscalNoteEstado::Falhou, $nota->fresh()->estado);

        $atualizada = app(ReenviarEmissaoNfceAction::class)->execute($nota->fresh(), (string) Str::uuid());

        $this->assertSame(1, $atualizada->tentativa);
        $this->assertSame($nota->chave_idempotencia, $atualizada->chave_idempotencia);
        $this->assertSame(FiscalNoteEstado::Pendente, $atualizada->fresh()->estado);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'notaflows.nfce.reenviada']);
    }
}
