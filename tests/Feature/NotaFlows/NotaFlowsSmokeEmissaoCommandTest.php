<?php

namespace Tests\Feature\NotaFlows;

use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Smoke de emissão de NFC-e em homologação (T5.9, D5, G2).
 *
 * Referência do plano: NotaFlowsSmokeEmissaoCommandTest.
 */
class NotaFlowsSmokeEmissaoCommandTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const CNPJ_DIGITOS = '11222333000181';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    private function criarProdutoDoVenue(Venue $venue): Product
    {
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $categoria = Category::factory()->create(['menu_id' => $menu->id]);

        return Product::factory()->comDadosFiscais()->create([
            'category_id' => $categoria->id,
            'price' => 10.00,
            'name' => 'Produto Smoke',
        ]);
    }

    private function programarSituacao(Venue $venue, string $ambiente = 'homologacao'): void
    {
        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail();

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->emitente_referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'ambiente' => $ambiente,
                'ativo' => true,
                'csc_configurado' => true,
                'series' => [['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true]],
            ]],
        ]));

        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $settings->certificado_referencia,
                'titular_cnpj' => self::CNPJ_DIGITOS,
                'valido_ate' => now()->addYear()->toDateString(),
                'estado' => 'ativo',
            ]],
        ]));
    }

    /**
     * @return list<array{principal: string, metodo: string, caminho: string, corpo: array<string, mixed>, chaveIdempotencia: ?string, consulta: array<string, mixed>, multipart: bool}>
     */
    private function postsNfce(): array
    {
        return array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $req): bool => $req['metodo'] === 'POST' && $req['caminho'] === '/v1/nfce',
        ));
    }

    public function test_emite_e_confirma_replay_com_fake(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->criarProdutoDoVenue($venue);
        $referencia = (string) Str::uuid();

        $this->programarSituacao($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente($referencia));

        $exit = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
            '--confirmo-homologacao' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);
        $this->assertStringContainsString('estado: pendente', $saida);
        $this->assertStringContainsString('referencia: '.$referencia, $saida);
        $this->assertStringContainsString('ambiente: homologacao', $saida);
        $this->assertStringContainsString('replay: true', $saida);

        $posts = $this->postsNfce();
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0]['chaveIdempotencia'], $posts[1]['chaveIdempotencia']);
        $this->assertSame($posts[0]['corpo'], $posts[1]['corpo']);
        $this->assertStringStartsWith($venue->id.':', (string) $posts[0]['chaveIdempotencia']);
        $this->assertStringEndsWith(':1', (string) $posts[0]['chaveIdempotencia']);

        $nota = FiscalNote::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pendente', $nota->estado->value);
        $this->assertSame($referencia, $nota->referencia);
        $this->assertSame(1, FiscalNote::withoutGlobalScopes()->count());
    }

    public function test_saida_nao_contem_segredo_nem_payload(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->criarProdutoDoVenue($venue);

        $this->programarSituacao($venue);
        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $exit = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
            '--confirmo-homologacao' => true,
        ]);
        $saida = Artisan::output();

        $this->assertSame(0, $exit, $saida);

        foreach ([
            'SEGREDO-VINCULO-XYZ',
            'token',
            '21069090',
            'ncm',
            'emitente',
            'valor_total',
            'Produto Smoke',
            'payload',
            'itens',
        ] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $saida);
        }
    }

    public function test_recusa_sem_confirmacao(): void
    {
        $venue = $this->criarVenueComFiscal();

        $exit = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('confirmacao_obrigatoria', Artisan::output());
        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_recusa_ambiente_de_producao(): void
    {
        $venue = $this->criarVenueComFiscal();
        $this->criarProdutoDoVenue($venue);
        $this->programarSituacao($venue, 'producao');

        $exit = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
            '--confirmo-homologacao' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ambiente_nao_homologacao', Artisan::output());
        $this->assertCount(0, $this->postsNfce());

        $this->app->detectEnvironment(fn () => 'production');

        $exitProd = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
            '--confirmo-homologacao' => true,
        ]);

        $this->assertSame(1, $exitProd);
        $this->assertStringContainsString('ambiente_proibido', Artisan::output());
        $this->assertCount(0, $this->postsNfce());
    }

    public function test_recusa_venue_sem_emitente(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: [
            'emitente_referencia' => null,
            'emitente_cadastrado_em' => null,
        ]);

        $exit = Artisan::call('notaflows:smoke-emissao', [
            'venue' => $venue->id,
            '--confirmo-homologacao' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('emitente_ausente', Artisan::output());
        $this->assertCount(0, $this->fake->requisicoes());
    }
}
