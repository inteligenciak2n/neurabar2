<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Smoke de cancelamento em homologação (T7.7, D-6, D-7).
 *
 * Referência do plano: NotaFlowsSmokeCancelamentoCommandTest.
 */
class NotaFlowsSmokeCancelamentoCommandTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{venue: Venue, nota: FiscalNote, referencia: string}
     */
    private function prepararNota(array $overrides = []): array
    {
        $venue = $this->criarVenueComFiscal();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $nota = $this->criarNota($venue, $atendimento, array_merge([
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'autorizada_em' => now(),
            'enviada_em' => now()->subMinute(),
        ], $overrides));

        return ['venue' => $venue, 'nota' => $nota, 'referencia' => $referencia];
    }

    public function test_sem_confirmar_nao_cancela(): void
    {
        $ctx = $this->prepararNota();

        $exit = Artisan::call('notaflows:smoke-cancelamento', [
            'venue' => $ctx['venue']->id,
            'referencia' => $ctx['referencia'],
        ]);
        $saida = Artisan::output();

        $this->assertSame(2, $exit, $saida);
        $this->assertStringContainsString('--confirmar', $saida);
        $this->assertSame([], $this->fake->requisicoes());
        $this->assertNull($ctx['nota']->fresh()->cancelamento_estado);
    }

    public function test_cancela_em_homologacao_e_confirma(): void
    {
        $ctx = $this->prepararNota();

        $this->fake->responder('POST', '/v1/nfce/'.$ctx['referencia'].'/cancelamento', new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada'],
        ]));
        $this->fake->responder('GET', '/v1/nfce/'.$ctx['referencia'], new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $ctx['referencia'],
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
                'cancelada_em' => '2026-12-29T12:30:00-03:00',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $exit = Artisan::call('notaflows:smoke-cancelamento', [
            'venue' => $ctx['venue']->id,
            'referencia' => $ctx['referencia'],
            '--confirmar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringContainsString('estado: cancelada', $saida);
        $this->assertStringContainsString('cancelamento_estado: confirmado', $saida);
        $this->assertStringContainsString('status_http: 200', $saida);

        $atual = $ctx['nota']->fresh();
        $this->assertSame(FiscalNoteEstado::Cancelada, $atual->estado);
        $this->assertSame('confirmado', $atual->cancelamento_estado?->value);

        $metodos = array_map(static fn (array $req): string => $req['metodo'], $this->fake->requisicoes());
        $this->assertContains('POST', $metodos);
        $this->assertContains('GET', $metodos);
    }

    public function test_recusa_producao(): void
    {
        $ctx = $this->prepararNota(['ambiente' => 'producao']);

        $exit = Artisan::call('notaflows:smoke-cancelamento', [
            'venue' => $ctx['venue']->id,
            'referencia' => $ctx['referencia'],
            '--confirmar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit, $saida);
        $this->assertStringContainsString('ambiente_nao_homologacao', $saida);
        $this->assertSame([], array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        )));
        $this->assertNull($ctx['nota']->fresh()->cancelamento_estado);
    }

    public function test_nota_inexistente(): void
    {
        $venue = $this->criarVenueComFiscal();

        $exit = Artisan::call('notaflows:smoke-cancelamento', [
            'venue' => $venue->id,
            'referencia' => (string) Str::uuid(),
            '--confirmar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(1, $exit, $saida);
        $this->assertStringContainsString('nota_inexistente', $saida);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_saida_nao_vaza_justificativa_nem_corpo(): void
    {
        $ctx = $this->prepararNota();
        $justificativaSecreta = 'JUSTIFICATIVA-SECRETA-SMOKE-XYZ';

        $this->fake->responder('POST', '/v1/nfce/'.$ctx['referencia'].'/cancelamento', new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada', 'campo_sensivel' => 'VALOR-POST-NAO-PODE-VAZAR'],
        ]));
        $this->fake->responder('GET', '/v1/nfce/'.$ctx['referencia'], new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $ctx['referencia'],
                'estado' => 'cancelada',
                'ambiente' => 'homologacao',
                'campo_sensivel' => 'VALOR-GET-NAO-PODE-VAZAR',
            ],
        ]));

        $exit = Artisan::call('notaflows:smoke-cancelamento', [
            'venue' => $ctx['venue']->id,
            'referencia' => $ctx['referencia'],
            '--justificativa' => $justificativaSecreta,
            '--confirmar' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);

        $chave = (string) FiscalNote::withoutGlobalScopes()->whereKey($ctx['nota']->id)->value('cancelamento_chave_idempotencia');

        foreach ([
            $justificativaSecreta,
            'VALOR-POST-NAO-PODE-VAZAR',
            'VALOR-GET-NAO-PODE-VAZAR',
            'SEGREDO-VINCULO-XYZ',
            $chave,
        ] as $sentinela) {
            if ($sentinela === '') {
                continue;
            }

            $this->assertStringNotContainsString($sentinela, $saida);
        }

        $this->assertStringContainsString('campo_sensivel', $saida);
    }
}
