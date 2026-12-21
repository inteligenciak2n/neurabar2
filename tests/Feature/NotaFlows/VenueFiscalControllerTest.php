<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Support\NotaFlowsMensagensFiscais;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Tela/HTTP de Settings fiscal com checklist e sem exposição de segredos (T3.8).
 *
 * Referência do plano: VenueFiscalControllerTest.
 */
class VenueFiscalControllerTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_DIGITOS = '11222333000181';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function prepararVenue(
        UserRole $role = UserRole::Owner,
        array $atributos = [],
        bool $moduloAtivo = true,
        bool $comVinculo = true,
    ): Venue {
        $venue = Venue::factory()->create(array_merge([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ], $atributos));

        $this->loginAs($role, $venue);

        if ($moduloAtivo) {
            CorporationModule::factory()->create([
                'corporation_id' => $venue->corporation_id,
                'module_code' => ModuleCode::FiscalNote->value,
                'status' => ModuleStatus::Active,
            ]);
            VenueModule::factory()->create([
                'venue_id' => $venue->id,
                'module_code' => ModuleCode::FiscalNote->value,
                'status' => ModuleStatus::Active,
            ]);
        }

        if ($comVinculo) {
            NotaFlowsOrganizacao::factory()->ativo()->create([
                'venue_id' => $venue->id,
                'organizacao_uuid' => (string) Str::uuid(),
                'credencial_client_id' => (string) Str::uuid(),
                'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
            ]);
        }

        Cache::flush();

        return $venue;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'razao_social' => 'Bar Fiscal Ltda',
            'nome_fantasia' => 'Bar Fiscal',
            'inscricao_estadual' => '123456789',
            'crt' => 1,
            'regime_pis_cofins' => null,
            'uf' => 'SP',
            'codigo_municipio' => '3550308',
            'municipio' => 'São Paulo',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'complemento' => null,
            'cep' => '01001000',
            'telefone' => '11999999999',
            'serie_nfce' => 1,
            'ultimo_numero_nfce' => 0,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function emitenteResposta(string $referencia, bool $cscConfigurado = false): array
    {
        return [
            'referencia' => $referencia,
            'cnpj' => self::CNPJ_DIGITOS,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => $cscConfigurado,
            'series' => [
                ['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function certificadoResposta(string $referencia): array
    {
        return [
            'referencia' => $referencia,
            'titular_cnpj' => self::CNPJ_DIGITOS,
            'valido_ate' => now()->addYear()->toDateString(),
            'estado' => 'ativo',
        ];
    }

    public function test_fluxo_completo_emitente_certificado_csc_pronto(): void
    {
        $venue = $this->prepararVenue();
        $emitenteRef = (string) Str::uuid();
        $certificadoRef = (string) Str::uuid();

        $this->put(route('settings.fiscal.update'), $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, $this->emitenteResposta($emitenteRef)));
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => $this->certificadoResposta($certificadoRef),
        ]));
        $this->fake->responder('PUT', "/v1/emitentes/{$emitenteRef}/csc", new NotaFlowsResposta(204, []));
        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [$this->emitenteResposta($emitenteRef, true)],
        ]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [$this->certificadoResposta($certificadoRef)],
        ]));

        $this->post(route('settings.fiscal.emitente'))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('a.pfx', 'PFXSENTINELA'),
            'senha' => 'SenhaSentinela!',
        ])->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '123456',
            'csc_codigo' => 'CSCSENTINELA',
        ])->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $situacao = $this->getJson(route('settings.fiscal.situacao'));
        $situacao->assertOk();
        $situacao->assertJsonPath('pronto', true);
        $situacao->assertJsonPath('indisponivel', false);
        $situacao->assertJsonPath('pendencias', []);
        $this->assertStringNotContainsString('PFXSENTINELA', (string) $situacao->getContent());
        $this->assertStringNotContainsString('SenhaSentinela!', (string) $situacao->getContent());
        $this->assertStringNotContainsString('CSCSENTINELA', (string) $situacao->getContent());

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame($emitenteRef, $settings->emitente_referencia);
        $this->assertNotNull($settings->emitente_cadastrado_em);
        $this->assertSame($certificadoRef, $settings->certificado_referencia);
        $this->assertNotNull($settings->certificado_enviado_em);
        $this->assertSame('123456', $settings->csc_id);
        $this->assertNotNull($settings->csc_configurado_em);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(5, $requisicoes);

        foreach ($requisicoes as $requisicao) {
            $this->assertStringStartsWith('delegado:', $requisicao['principal']);
        }

        $this->assertSame([
            ['POST', '/v1/emitentes'],
            ['POST', '/v1/certificados'],
            ['PUT', "/v1/emitentes/{$emitenteRef}/csc"],
            ['GET', '/v1/emitentes'],
            ['GET', '/v1/certificados'],
        ], array_map(
            static fn (array $r): array => [$r['metodo'], $r['caminho']],
            $requisicoes,
        ));
    }

    public function test_segredos_nao_vazam_em_resposta_sessao_log_banco_storage(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $venue = $this->prepararVenue();
        $emitenteRef = (string) Str::uuid();
        $certificadoRef = (string) Str::uuid();
        $pfx = 'PFXSENTINELA-CONTEUDO';
        $senha = 'SenhaSentinela!';
        $csc = 'CSCSENTINELA';

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, $this->emitenteResposta($emitenteRef)));
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => $this->certificadoResposta($certificadoRef),
        ]));
        $this->fake->responder('PUT', "/v1/emitentes/{$emitenteRef}/csc", new NotaFlowsResposta(204, []));
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: senha '.$senha.' inválida.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe '.$senha,
            ['senha' => ['Senha inválida: '.$senha]],
        ));

        $respostas = [];

        $respostas[] = $this->put(route('settings.fiscal.update'), $this->payload());
        $respostas[] = $this->post(route('settings.fiscal.emitente'));
        $respostas[] = $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('a.pfx', $pfx),
            'senha' => $senha,
        ]);
        $respostas[] = $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '123456',
            'csc_codigo' => $csc,
        ]);
        $respostas[] = $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('a.pfx', $pfx.'-OUTRO'),
            'senha' => $senha,
        ]);

        foreach ($respostas as $resposta) {
            $resposta->assertRedirect();
            $conteudo = (string) $resposta->getContent();

            foreach ([$pfx, $senha, $csc] as $sentinela) {
                $this->assertStringNotContainsString($sentinela, $conteudo);
            }
        }

        $ultima = end($respostas);
        $ultima->assertSessionHasErrors('senha');

        $sessionDump = (string) json_encode(session()->all());

        foreach ([$pfx, $senha, $csc] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $sessionDump);
        }

        $old = session()->getOldInput();
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertArrayNotHasKey('csc_codigo', $old);

        $logs = (string) json_encode(array_map(
            static fn ($registro) => [$registro->message, $registro->context],
            $handler->getRecords(),
        ));

        foreach ([$pfx, $senha, $csc] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $logs);
        }

        foreach (['saas', 'operation_default_1', 'operation_default_2'] as $conexao) {
            $dump = $this->dumpDoBanco($conexao);

            foreach ([$pfx, $senha, $csc] as $sentinela) {
                $this->assertStringNotContainsString($sentinela, $dump, "Segredo encontrado em {$conexao}.");
            }
        }

        foreach ($this->arquivosDe(storage_path()) as $arquivo) {
            $conteudo = $this->lerArquivoSeguro($arquivo);

            foreach ([$pfx, $senha, $csc] as $sentinela) {
                $this->assertStringNotContainsString($sentinela, $conteudo, "Segredo encontrado em {$arquivo}.");
            }
        }

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame($emitenteRef, $settings->emitente_referencia);
        $this->assertSame($certificadoRef, $settings->certificado_referencia);
        $this->assertSame('123456', $settings->csc_id);
    }

    public function test_edit_expoe_apenas_allow_list(): void
    {
        $venue = $this->prepararVenue();
        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);
        $settings->forceFill([
            'certificado_referencia' => (string) Str::uuid(),
            'certificado_titular_cnpj' => self::CNPJ_DIGITOS,
            'certificado_valido_ate' => '2031-05-10',
            'certificado_enviado_em' => now(),
            'csc_id' => '123456',
            'csc_configurado_em' => now(),
        ])->save();

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [$this->emitenteResposta((string) $settings->emitente_referencia, true)],
        ]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, [
            'dados' => [$this->certificadoResposta((string) $settings->certificado_referencia)],
        ]));

        $response = $this->get(route('settings.fiscal.edit'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Settings/Fiscal')
            ->where('cnpj', '11.222.333/0001-81')
            ->where('emitente_cadastrado', true)
            ->where('certificado_valido_ate', '2031-05-10')
            ->where('csc_configurado', true)
            ->where('vinculo_operavel', true)
            ->where('settings.razao_social', 'Bar Fiscal Ltda')
            ->where('situacao.pronto', true)
        );

        $props = $response->inertiaProps();
        $this->assertArrayNotHasKey('credencial_secret', $props);
        $this->assertArrayNotHasKey('credencial_client_id', $props);
        $this->assertArrayNotHasKey('organizacao_uuid', $props);
        $this->assertArrayNotHasKey('senha', $props);
        $this->assertArrayNotHasKey('csc_codigo', $props);
        $this->assertArrayNotHasKey('arquivo', $props);
        $this->assertArrayNotHasKey('venue_id', $props);

        $this->assertSame([
            'razao_social',
            'nome_fantasia',
            'inscricao_estadual',
            'crt',
            'regime_pis_cofins',
            'uf',
            'codigo_municipio',
            'municipio',
            'logradouro',
            'numero',
            'bairro',
            'complemento',
            'cep',
            'telefone',
            'serie_nfce',
            'ultimo_numero_nfce',
        ], array_keys($props['settings']));

        $conteudo = (string) $response->getContent();
        $this->assertStringNotContainsString('SEGREDO-VINCULO-XYZ', $conteudo);
        $this->assertStringNotContainsString('credencial_secret', $conteudo);
        $this->assertStringNotContainsString('credencial_client_id', $conteudo);
    }

    public function test_update_bloqueado_apos_emitente(): void
    {
        $venue = $this->prepararVenue();
        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);

        $this->put(route('settings.fiscal.update'), $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('Bar Fiscal Ltda', $settings->fresh()->razao_social);

        $mensagem = NotaFlowsMensagensFiscais::paraCodigo('fiscal_emitente_ja_cadastrado');

        $this->put(route('settings.fiscal.update'), $this->payload(['razao_social' => 'Outra Razão Social']))
            ->assertRedirect()
            ->assertSessionHasErrors(['fiscal' => $mensagem]);

        $this->assertSame('Bar Fiscal Ltda', $settings->fresh()->razao_social);

        $this->put(route('settings.fiscal.update'), $this->payload(['serie_nfce' => 2]))
            ->assertRedirect()
            ->assertSessionHasErrors(['fiscal' => $mensagem]);

        $this->assertSame(1, $settings->fresh()->serie_nfce);
    }

    public function test_isolamento_entre_venues(): void
    {
        $venueA = $this->prepararVenue();
        $venueB = Venue::factory()->create(['tax_id' => '99.999.999/0001-99', 'active' => true]);
        $settingsB = VenueFiscalSettings::factory()->completo()->create([
            'venue_id' => $venueB->id,
            'razao_social' => 'Bar B Ltda',
        ]);

        $this->put(route('settings.fiscal.update'), $this->payload(['razao_social' => 'Bar A Ltda']))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $settingsA = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venueA->id)->firstOrFail();
        $this->assertSame('Bar A Ltda', $settingsA->razao_social);
        $this->assertSame('Bar B Ltda', $settingsB->fresh()->razao_social);
        $this->assertDatabaseMissing('venue_fiscal_settings', ['venue_id' => $venueB->id, 'razao_social' => 'Bar A Ltda']);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, ['dados' => []]));

        $this->get(route('settings.fiscal.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Fiscal')
                ->where('settings.razao_social', 'Bar A Ltda')
            );
    }

    public function test_papel_sem_permissao_e_negado(): void
    {
        $this->prepararVenue(role: UserRole::SectionManager);

        $this->get(route('settings.fiscal.edit'))->assertStatus(403);
        $this->put(route('settings.fiscal.update'), $this->payload())->assertStatus(403);
        $this->post(route('settings.fiscal.emitente'))->assertStatus(403);
        $this->post(route('settings.fiscal.certificado'), [])->assertStatus(403);
        $this->put(route('settings.fiscal.csc'), [])->assertStatus(403);
        $this->get(route('settings.fiscal.situacao'))->assertStatus(403);

        $this->assertDatabaseMissing('venue_fiscal_settings', ['razao_social' => 'Bar Fiscal Ltda']);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_general_manager_pode_acessar(): void
    {
        $venue = $this->prepararVenue(role: UserRole::GeneralManager);

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, ['dados' => []]));
        $this->fake->responder('GET', '/v1/certificados', new NotaFlowsResposta(200, ['dados' => []]));

        $this->get(route('settings.fiscal.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/Fiscal'));

        $this->assertSame($venue->id, app('tenant')->id);
    }

    public function test_modulo_inativo_e_negado(): void
    {
        $venue = $this->prepararVenue(moduloAtivo: false);

        $this->get(route('settings.fiscal.edit'))->assertStatus(403);
        $this->put(route('settings.fiscal.update'), $this->payload())->assertStatus(403);
        $this->post(route('settings.fiscal.emitente'))->assertStatus(403);

        $this->assertDatabaseMissing('venue_fiscal_settings', ['venue_id' => $venue->id]);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_payload_nao_escolhe_o_venue(): void
    {
        $venue = $this->prepararVenue();
        $outroVenue = Venue::factory()->create();
        $referenciaAlheia = (string) Str::uuid();

        $this->put(route('settings.fiscal.update'), $this->payload([
            'venue_id' => $outroVenue->id,
            'emitente_referencia' => $referenciaAlheia,
        ]))->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('venue_fiscal_settings', [
            'venue_id' => $venue->id,
            'razao_social' => 'Bar Fiscal Ltda',
        ]);
        $this->assertDatabaseMissing('venue_fiscal_settings', ['venue_id' => $outroVenue->id]);

        $settings = VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertNull($settings->emitente_referencia);
    }

    public function test_vinculo_nao_operacional_orienta_suporte(): void
    {
        $venue = $this->prepararVenue(comVinculo: false);
        VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);

        $this->post(route('settings.fiscal.emitente'))
            ->assertRedirect()
            ->assertSessionHasErrors([
                'fiscal' => NotaFlowsMensagensFiscais::paraCodigo('fiscal_vinculo_nao_operacional'),
            ]);

        $erros = session('errors')->getBag('default')->toArray();
        $this->assertStringContainsString('support', strtolower($erros['fiscal'][0]));
        $this->assertSame([], $this->fake->requisicoes());

        $this->getJson(route('settings.fiscal.situacao'))
            ->assertOk()
            ->assertJsonPath('pronto', false)
            ->assertJsonPath('pendencias', ['vinculo']);

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_422_do_provedor_vira_erro_de_campo(): void
    {
        $venue = $this->prepararVenue();
        VenueFiscalSettings::factory()->semEmitente()->create(['venue_id' => $venue->id]);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: validação.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe',
            [
                'razao_social' => ['Razão social inválida.'],
                'campo_desconhecido' => ['Desconhecido.'],
            ],
        ));

        $this->post(route('settings.fiscal.emitente'))
            ->assertRedirect()
            ->assertSessionHasErrors([
                'razao_social' => NotaFlowsMensagensFiscais::paraCodigo('validacao_falhou'),
                'fiscal' => NotaFlowsMensagensFiscais::paraCodigo('validacao_falhou'),
            ]);

        $this->assertNull(
            VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->value('emitente_referencia'),
        );

        $venue2 = $this->prepararVenue();
        $settings2 = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue2->id]);
        $referencia = (string) $settings2->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: validação.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe',
            ['id' => ['ID inválido.'], 'codigo' => ['Código inválido.']],
        ));

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '123456',
            'csc_codigo' => 'CODIGO-XYZ',
        ])->assertRedirect()
            ->assertSessionHasErrors([
                'csc_id' => NotaFlowsMensagensFiscais::paraCodigo('validacao_falhou'),
                'csc_codigo' => NotaFlowsMensagensFiscais::paraCodigo('validacao_falhou'),
            ]);

        $this->assertNull($settings2->fresh()->csc_id);
    }

    public function test_5xx_preserva_form_sem_segredos(): void
    {
        $venue = $this->prepararVenue();
        $settings = VenueFiscalSettings::factory()->completo()->create(['venue_id' => $venue->id]);
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('PUT', "/v1/emitentes/{$referencia}/csc", new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => '654321',
            'csc_codigo' => 'CSCSENTINELA',
            'observacao' => 'manter',
        ])->assertRedirect()
            ->assertSessionHasErrors([
                'fiscal' => NotaFlowsMensagensFiscais::paraCodigo('provedor_indisponivel'),
            ]);

        $old = session()->getOldInput();
        $this->assertSame('654321', $old['csc_id'] ?? null);
        $this->assertArrayNotHasKey('csc_codigo', $old);
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertStringNotContainsString('CSCSENTINELA', (string) json_encode(session()->all()));

        $this->assertNull($settings->fresh()->csc_id);
        $this->assertNull($settings->fresh()->csc_configurado_em);
    }

    public function test_certificado_exige_senha(): void
    {
        $this->prepararVenue();

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('certificado.pfx', 'PFX'),
        ])->assertSessionHasErrors('senha');

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_campos_secretos_fora_do_flash(): void
    {
        $this->prepararVenue();

        $this->post(route('settings.fiscal.certificado'), [
            'arquivo' => UploadedFile::fake()->createWithContent('certificado.txt', 'texto'),
            'senha' => 'SenhaSentinela!',
        ])->assertSessionHasErrors('arquivo');

        $old = session()->getOldInput();
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertArrayNotHasKey('csc_codigo', $old);
        $this->assertStringNotContainsString('SenhaSentinela!', (string) json_encode(session()->all()));

        $this->put(route('settings.fiscal.csc'), [
            'csc_id' => 'ID-INVALIDO-LONGO',
            'csc_codigo' => 'CSCSENTINELA',
        ])->assertSessionHasErrors('csc_id');

        $old = session()->getOldInput();
        $this->assertArrayNotHasKey('csc_codigo', $old);
        $this->assertArrayNotHasKey('senha', $old);
        $this->assertArrayNotHasKey('arquivo', $old);
        $this->assertStringNotContainsString('CSCSENTINELA', (string) json_encode(session()->all()));
    }

    /**
     * @return list<string>
     */
    private function arquivosDe(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $arquivos = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $arquivo) {
            if ($arquivo instanceof SplFileInfo && $arquivo->isFile()) {
                $arquivos[] = $arquivo->getPathname();
            }
        }

        return $arquivos;
    }

    private function lerArquivoSeguro(string $caminho): string
    {
        if (! is_file($caminho) || filesize($caminho) > 5_000_000) {
            return '';
        }

        return (string) @file_get_contents($caminho);
    }

    private function dumpDoBanco(string $conexao): string
    {
        $tabelas = DB::connection($conexao)->select(
            "select tablename from pg_tables where schemaname = 'public'",
        );

        $dump = [];

        foreach ($tabelas as $tabela) {
            $linhas = DB::connection($conexao)->table($tabela->tablename)->get();
            $dump[] = (string) json_encode($linhas);
        }

        return implode("\n", $dump);
    }
}
