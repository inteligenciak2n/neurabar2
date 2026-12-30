<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\FiscalNoteCancelamentoEstado;
use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\Fiscal\FiscalNote;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Rota de cancelamento: papel, venue, validação, throttle e erros (T7.5, D6, D9, D11).
 *
 * Referência do plano: NotasControllerCancelamentoTest.
 */
class NotasControllerCancelamentoTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const JUSTIFICATIVA = 'Cancelamento solicitado pelo operador da loja';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{venue: Venue, nota: FiscalNote, referencia: string}
     */
    private function prepararNotaAutorizada(UserRole $role = UserRole::Owner, array $overrides = []): array
    {
        $venue = $this->criarVenueComFiscal($role);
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

    private function responderCancelamentoOk(string $referencia): void
    {
        $this->fake->responder('POST', '/v1/nfce/'.$referencia.'/cancelamento', new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada'],
        ]));
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));
    }

    public function test_owner_cancela_e_redireciona_303(): void
    {
        $ctx = $this->prepararNotaAutorizada();
        $this->responderCancelamentoOk($ctx['referencia']);

        $this->post(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $this->assertSame(
            FiscalNoteCancelamentoEstado::Solicitado,
            $ctx['nota']->fresh()->cancelamento_estado,
        );

        $posts = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST',
        ));
        $this->assertCount(1, $posts);
        $this->assertSame('/v1/nfce/'.$ctx['referencia'].'/cancelamento', $posts[0]['caminho']);
        $this->assertSame(['justificativa' => self::JUSTIFICATIVA], $posts[0]['corpo']);
    }

    public function test_general_manager_cancela(): void
    {
        $ctx = $this->prepararNotaAutorizada(UserRole::GeneralManager);
        $this->responderCancelamentoOk($ctx['referencia']);

        $this->post(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])
            ->assertRedirect(route('fiscal-note.index'))
            ->assertStatus(303);

        $this->assertSame(
            FiscalNoteCancelamentoEstado::Solicitado,
            $ctx['nota']->fresh()->cancelamento_estado,
        );
    }

    public function test_papeis_sem_permissao_recebem_403(): void
    {
        foreach ([UserRole::Attendant, UserRole::SectionManager] as $role) {
            $ctx = $this->prepararNotaAutorizada($role);
            $antes = count($this->fake->requisicoes());

            $this->postJson(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
                'justificativa' => self::JUSTIFICATIVA,
            ])->assertForbidden();

            $this->assertCount($antes, $this->fake->requisicoes(), 'Papel '.$role->value.' não pode chamar o provedor.');
            $this->assertNull($ctx['nota']->fresh()->cancelamento_estado);
        }
    }

    public function test_justificativa_invalida_422(): void
    {
        $ctx = $this->prepararNotaAutorizada();
        $rota = route('fiscal-note.notas.cancelamento', $ctx['nota']->id);

        $casos = [
            [],
            ['justificativa' => str_repeat('a', 14)],
            ['justificativa' => str_repeat('a', 256)],
            ['justificativa' => 'Justificativa valida com'.chr(10).'quebra de linha'],
            ['justificativa' => '               '],
        ];

        foreach ($casos as $indice => $payload) {
            $this->postJson($rota, $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['justificativa']);
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertNull($ctx['nota']->fresh()->cancelamento_estado);
    }

    public function test_guest_nao_acessa(): void
    {
        $response = $this->postJson(route('fiscal-note.notas.cancelamento', (string) Str::uuid()), [
            'justificativa' => self::JUSTIFICATIVA,
        ]);

        $this->assertContains($response->getStatusCode(), [302, 401]);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_nota_de_outro_venue_404(): void
    {
        $this->prepararNotaAutorizada();

        $venueB = Venue::factory()->create(['tax_id' => '99.888.777/0001-66', 'active' => true]);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $notaB = $this->criarNota($venueB, $atendimentoB, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
        ]);

        $this->postJson(route('fiscal-note.notas.cancelamento', $notaB->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])->assertNotFound();

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_modulo_inativo_bloqueia(): void
    {
        $venue = $this->criarVenueComFiscal(moduloAtivo: false);
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $nota = $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'ambiente' => 'homologacao',
        ]);

        $this->postJson(route('fiscal-note.notas.cancelamento', $nota->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])->assertForbidden();

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_em_contingencia_responde_409_nota_nao_cancelavel(): void
    {
        $ctx = $this->prepararNotaAutorizada(UserRole::Owner, [
            'estado' => FiscalNoteEstado::EmContingencia,
        ]);

        $this->postJson(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'nota_nao_cancelavel')
            ->assertJsonPath('message', 'This NFC-e cannot be cancelled in its current state.');

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(FiscalNoteEstado::EmContingencia, $ctx['nota']->fresh()->estado);
    }

    public function test_throttle_cinco_por_minuto(): void
    {
        $ctx = $this->prepararNotaAutorizada(UserRole::Owner, [
            'estado' => FiscalNoteEstado::EmContingencia,
        ]);
        $rota = route('fiscal-note.notas.cancelamento', $ctx['nota']->id);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($rota, ['justificativa' => self::JUSTIFICATIVA])->assertStatus(409);
        }

        $this->postJson($rota, ['justificativa' => self::JUSTIFICATIVA])->assertStatus(429);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_provedor_indisponivel_503(): void
    {
        $ctx = $this->prepararNotaAutorizada();
        $this->fake->responder(
            'POST',
            '/v1/nfce/'.$ctx['referencia'].'/cancelamento',
            new NotaFlowsServidorException('NotaFlows 503 servico_indisponivel.', 503, 'servico_indisponivel'),
        );

        $this->postJson(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
            'justificativa' => self::JUSTIFICATIVA,
        ])
            ->assertStatus(503)
            ->assertJsonPath('codigo', 'provedor_indisponivel')
            ->assertJsonPath('message', 'The fiscal provider is unavailable. Please try again later.');

        $this->assertSame(
            FiscalNoteCancelamentoEstado::Solicitando,
            $ctx['nota']->fresh()->cancelamento_estado,
        );
    }

    public function test_resposta_e_props_nao_vazam_justificativa_nem_chave(): void
    {
        $ctx = $this->prepararNotaAutorizada();
        $this->responderCancelamentoOk($ctx['referencia']);

        $justificativaSecreta = 'JUSTIFICATIVA-SECRETA-HTTP-123456';
        $resposta = $this->postJson(route('fiscal-note.notas.cancelamento', $ctx['nota']->id), [
            'justificativa' => $justificativaSecreta,
        ])->assertOk()->assertJsonPath('cancelamento_estado', 'solicitado');

        $chave = (string) $ctx['nota']->fresh()->cancelamento_chave_idempotencia;
        $this->assertNotSame('', $chave);
        $corpo = (string) $resposta->getContent();
        $this->assertStringNotContainsString($justificativaSecreta, $corpo);
        $this->assertStringNotContainsString($chave, $corpo);
        $this->assertStringNotContainsString('cancelamento_justificativa', $corpo);
        $this->assertStringNotContainsString('cancelamento_chave_idempotencia', $corpo);

        $inertia = $this->get(route('fiscal-note.index'))->assertOk();
        $inertia->assertInertia(fn ($page) => $page
            ->where('notas.data.0.cancelamento.estado', 'solicitado')
            ->missing('notas.data.0.cancelamento_justificativa')
            ->missing('notas.data.0.cancelamento_chave_idempotencia'));

        $html = (string) $inertia->getContent();
        $this->assertStringNotContainsString($justificativaSecreta, $html);
        $this->assertStringNotContainsString($chave, $html);
    }
}
