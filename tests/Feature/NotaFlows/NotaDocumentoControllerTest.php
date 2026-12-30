<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Download de XML/PDF via proxy sob demanda (T6.8, D6).
 *
 * Referência do plano: NotaDocumentoControllerTest.
 */
class NotaDocumentoControllerTest extends TestCase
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
     * @return array{venue: Venue, nota: FiscalNote}
     */
    private function prepararNota(array $overrides = [], UserRole $role = UserRole::Owner): array
    {
        $venue = $this->criarVenueComFiscal($role);
        $atendimento = $this->criarComandaFechadaPaga($venue);

        $nota = $this->criarNota($venue, $atendimento, array_merge([
            'estado' => FiscalNoteEstado::Autorizada,
            'referencia' => (string) Str::uuid(),
            'numero' => 42,
            'ambiente' => 'homologacao',
            'status_provedor' => 'autorizada',
            'documento_xml' => true,
            'documento_pdf' => true,
        ], $overrides));

        return ['venue' => $venue, 'nota' => $nota];
    }

    public function test_baixa_xml_e_pdf_com_cabecalhos_seguros(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsArquivo('<nfce/>', 'application/xml'),
        );
        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/pdf',
            new NotaFlowsArquivo('%PDF-1.4', 'application/pdf'),
        );

        $xml = $this->get(route('fiscal-note.notas.xml', $nota->id));
        $xml->assertOk();
        $this->assertSame('<nfce/>', $xml->getContent());
        $this->assertSame('application/xml', $xml->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $xml->headers->get('Content-Disposition'));
        $this->assertStringContainsString('filename="nfce-42.xml"', (string) $xml->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', (string) $xml->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $xml->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $xml->headers->get('X-Content-Type-Options'));

        $pdf = $this->get(route('fiscal-note.notas.pdf', $nota->id));
        $pdf->assertOk();
        $this->assertSame('%PDF-1.4', $pdf->getContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('filename="nfce-42.pdf"', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $pdf->headers->get('X-Content-Type-Options'));
    }

    public function test_nome_do_arquivo_usa_referencia_sanitizada_sem_numero(): void
    {
        ['nota' => $nota] = $this->prepararNota(['numero' => null]);

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsArquivo('<nfce/>', 'application/xml'),
        );

        $xml = $this->get(route('fiscal-note.notas.xml', $nota->id));

        $xml->assertOk();
        $this->assertMatchesRegularExpression(
            '/^attachment; filename="nfce-[A-Za-z0-9._-]+\.xml"$/',
            (string) $xml->headers->get('Content-Disposition'),
        );
    }

    public function test_nao_armazena_documento(): void
    {
        ['nota' => $nota] = $this->prepararNota();
        Storage::fake('local');

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsArquivo('<nfce/>', 'application/xml'),
        );

        $this->get(route('fiscal-note.notas.xml', $nota->id))->assertOk();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_auditoria_sem_conteudo(): void
    {
        ['nota' => $nota] = $this->prepararNota();
        $conteudoXml = '<nfce>CONTEUDO-SENSIVEL-DO-XML</nfce>';

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsArquivo($conteudoXml, 'application/xml'),
        );

        $this->get(route('fiscal-note.notas.xml', $nota->id))->assertOk();

        $auditoria = AuditLog::query()->where('action', 'fiscal_note.documento_baixado')->firstOrFail();
        $this->assertEquals(['tipo' => 'xml'], $auditoria->after);
        $this->assertStringNotContainsString('CONTEUDO-SENSIVEL-DO-XML', (string) json_encode($auditoria->toArray()));
    }

    public function test_redirect_de_url_assinada_nao_expoe_url_ao_cliente(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        Http::preventStrayRequests();
        $urlAssinada = 'https://storage.exemplo.com/doc?assinatura=SEGREDO-URL-ASSINADA';

        Http::fake(function (Request $request) use ($nota, $urlAssinada) {
            if ($request->url() === config('notaflows.token_url')) {
                return Http::response([
                    'access_token' => 'token-delegado',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            if ($request->url() === 'https://api.nota-flows.com/api/v1/nfce/'.$nota->referencia.'/xml') {
                return Http::response('', 302, ['Location' => $urlAssinada]);
            }

            if ($request->url() === $urlAssinada) {
                return Http::response('<nfce/>', 200, ['Content-Type' => 'application/xml']);
            }

            $this->fail('URL inesperada: '.$request->url());
        });

        $cliente = new NotaFlowsClient($this->app->make(NotaFlowsTokenManager::class));
        $this->app->instance(NotaFlowsContract::class, $cliente);

        $response = $this->get(route('fiscal-note.notas.xml', $nota->id));

        $response->assertOk();
        $this->assertSame('<nfce/>', $response->getContent());
        $this->assertStringNotContainsString($urlAssinada, (string) $response->getContent());
        $this->assertStringNotContainsString('SEGREDO-URL-ASSINADA', (string) json_encode($response->headers->all()));
        $this->assertNull($response->headers->get('Location'));
    }

    public function test_sem_referencia_409(): void
    {
        ['nota' => $nota] = $this->prepararNota(['referencia' => null]);

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'documento_indisponivel');

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_estado_sem_documento_409_sem_http(): void
    {
        ['nota' => $nota] = $this->prepararNota(['estado' => FiscalNoteEstado::Pendente]);

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'documento_indisponivel');

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_flag_do_documento_falso_409(): void
    {
        ['nota' => $nota] = $this->prepararNota(['documento_pdf' => false]);

        $this->getJson(route('fiscal-note.notas.pdf', $nota->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'documento_indisponivel');

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_content_type_invalido_502(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsArquivo('<html/>', 'text/html'),
        );

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))
            ->assertStatus(502)
            ->assertJsonPath('codigo', 'documento_resposta_invalida');
    }

    public function test_provedor_indisponivel_503_com_retry_after(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/xml',
            new NotaFlowsServidorException('NotaFlows 503 servico_indisponivel.', 503, 'servico_indisponivel'),
        );

        $response = $this->getJson(route('fiscal-note.notas.xml', $nota->id));

        $response->assertStatus(503)
            ->assertJsonPath('codigo', 'documento_temporariamente_indisponivel');
        $this->assertSame('10', $response->headers->get('Retry-After'));
    }

    public function test_provedor_nao_encontrado_409(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$nota->referencia.'/pdf',
            new NotaFlowsNaoEncontradoException('NotaFlows 404 nota_nao_encontrada.', 404, 'nota_nao_encontrada'),
        );

        $this->getJson(route('fiscal-note.notas.pdf', $nota->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'documento_indisponivel');
    }

    public function test_nota_de_outro_venue_404(): void
    {
        ['nota' => $nota] = $this->prepararNota();

        $venueB = Venue::factory()->create(['tax_id' => '99.888.777/0001-66', 'active' => true]);
        $this->loginAs(UserRole::Owner, $venueB);

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))->assertNotFound();
    }

    public function test_papel_sem_permissao_403(): void
    {
        ['nota' => $nota] = $this->prepararNota([], UserRole::Attendant);

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))->assertForbidden();
    }

    public function test_vinculo_indisponivel_409(): void
    {
        ['venue' => $venue, 'nota' => $nota] = $this->prepararNota();

        NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->update(['estado' => 'encerrado']);

        $this->getJson(route('fiscal-note.notas.xml', $nota->id))
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'vinculo_indisponivel');
    }
}
