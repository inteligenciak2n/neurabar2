<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\SincronizarFiscalNoteManualAction;
use App\Enums\FiscalNoteEstado;
use App\Exceptions\NotaFlows\EmissaoNfceNaoPermitidaException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Sincronização manual pelo operador (T6.5, D8).
 *
 * Referência do plano: SincronizarFiscalNoteManualActionTest.
 */
class SincronizarFiscalNoteManualActionTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function action(): SincronizarFiscalNoteManualAction
    {
        return $this->app->make(SincronizarFiscalNoteManualAction::class);
    }

    public function test_recusa_estado_terminal(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
        ]);

        try {
            $this->action()->execute($nota, (string) Str::uuid());
            $this->fail('Esperava sincronizacao_nao_permitida.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('sincronizacao_nao_permitida', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_provedor_indisponivel(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($nota, (string) Str::uuid());
            $this->fail('Esperava provedor_indisponivel.');
        } catch (EmissaoNfceNaoPermitidaException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }
    }

    public function test_sincroniza_estado_pendente(): void
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $referencia, 'estado' => 'autorizada', 'documentos' => ['xml' => true, 'pdf' => true]],
        ]));

        $resultado = $this->action()->execute($nota, (string) Str::uuid());

        $this->assertSame(FiscalNoteEstado::Autorizada, $resultado->fresh()->estado);
        $this->assertTrue($resultado->fresh()->documento_xml);
    }
}
