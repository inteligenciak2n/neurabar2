<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\CadastrarEmitenteNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Cadastro idempotente e confirmável do emitente (+ série NFC-e) (T3.4).
 *
 * Referência do plano: CadastrarEmitenteNotaFlowsActionTest.
 */
class CadastrarEmitenteNotaFlowsActionTest extends TestCase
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

    private function action(): CadastrarEmitenteNotaFlowsAction
    {
        return $this->app->make(CadastrarEmitenteNotaFlowsAction::class);
    }

    private function criarVenue(array $atributos = []): Venue
    {
        return Venue::factory()->create(array_merge([
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ], $atributos));
    }

    private function criarVinculoAtivo(Venue $venue, array $overrides = []): NotaFlowsOrganizacao
    {
        return NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-VINCULO-XYZ',
        ], $overrides));
    }

    private function criarSettings(Venue $venue, array $overrides = [], string $estado = 'semEmitente'): VenueFiscalSettings
    {
        $factory = VenueFiscalSettings::factory();

        $factory = $estado === 'completo' ? $factory->completo() : $factory->semEmitente();

        return $factory->create(array_merge(['venue_id' => $venue->id], $overrides));
    }

    private function responderEmitenteCriado(string $referencia, array $series = [['modelo' => 65, 'serie' => 1, 'ativa' => true, 'ultimo_numero' => 0]]): void
    {
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsResposta(201, [
            'referencia' => $referencia,
            'ambiente' => 'homologacao',
            'ativo' => true,
            'csc_configurado' => false,
            'series' => $series,
        ]));
    }

    public function test_cadastra_e_grava_referencia(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();
        $this->responderEmitenteCriado($referencia);

        $resultado = $this->action()->execute($venue);

        $this->assertSame([
            'referencia' => $referencia,
            'ja_configurado' => false,
            'serie_reparada' => false,
        ], $resultado);

        $atualizado = $settings->fresh();
        $this->assertSame($referencia, $atualizado->emitente_referencia);
        $this->assertNotNull($atualizado->emitente_cadastrado_em);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $requisicao = $requisicoes[0];
        $this->assertStringStartsWith('delegado:', $requisicao['principal']);
        $this->assertStringNotContainsString('revendedor', $requisicao['principal']);
        $this->assertSame('POST', $requisicao['metodo']);
        $this->assertSame('/v1/emitentes', $requisicao['caminho']);
        $this->assertMatchesRegularExpression('/^neurabar:emit:'.preg_quote($venue->id, '/').':[0-9a-f]{12}$/', (string) $requisicao['chaveIdempotencia']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', (string) $requisicao['chaveIdempotencia']);

        $corpo = $requisicao['corpo'];
        $this->assertSame(self::CNPJ_DIGITOS, $corpo['cnpj']);
        $this->assertSame('Bar Fiscal Ltda', $corpo['razao_social']);
        $this->assertSame('Bar Fiscal', $corpo['nome_fantasia']);
        $this->assertSame('123456789', $corpo['inscricao_estadual']);
        $this->assertSame(1, $corpo['crt']);
        $this->assertNull($corpo['regime_pis_cofins']);
        $this->assertSame('SP', $corpo['uf']);
        $this->assertSame('3550308', $corpo['codigo_municipio']);
        $this->assertSame('São Paulo', $corpo['municipio']);
        $this->assertSame('Rua A', $corpo['logradouro']);
        $this->assertSame('100', $corpo['numero']);
        $this->assertSame('Centro', $corpo['bairro']);
        $this->assertNull($corpo['complemento']);
        $this->assertSame('01001000', $corpo['cep']);
        $this->assertSame('11999999999', $corpo['telefone']);
        $this->assertSame(1, $corpo['serie_nfce']);
        $this->assertSame(0, $corpo['ultimo_numero_nfce']);
        $this->assertArrayNotHasKey('ambiente', $corpo);
        $this->assertEqualsCanonicalizing([
            'cnpj',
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
        ], array_keys($corpo));

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.emitente_cadastrado')->firstOrFail();
        $this->assertEqualsCanonicalizing(['emitente_referencia', 'ja_configurado'], array_keys($auditoria->after));
        $this->assertSame($referencia, $auditoria->after['emitente_referencia']);
        $this->assertFalse($auditoria->after['ja_configurado']);
    }

    public function test_mesma_entrada_gera_mesma_chave_e_replay_nao_duplica(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();
        $this->responderEmitenteCriado($referencia);

        $this->action()->execute($venue);

        // Simula falha após 201 e antes da gravação local: referência nula.
        $settings->refresh()->forceFill(['emitente_referencia' => null, 'emitente_cadastrado_em' => null])->save();

        $segunda = $this->action()->execute($venue);

        $this->assertSame($referencia, $segunda['referencia']);
        $this->assertFalse($segunda['ja_configurado']);
        $this->assertNotNull($settings->fresh()->emitente_referencia);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
        $this->assertSame(1, VenueFiscalSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->count());
    }

    public function test_corpo_alterado_gera_nova_chave(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $settings->refresh()->forceFill(['razao_social' => 'Bar Fiscal Alterado Ltda'])->save();
        $referencia = (string) Str::uuid();
        $this->responderEmitenteCriado($referencia);

        $resultado = $this->action()->execute($venue);

        $this->assertSame($referencia, $resultado['referencia']);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertNotSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertStringStartsWith('neurabar:emit:'.$venue->id.':', (string) $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringStartsWith('neurabar:emit:'.$venue->id.':', (string) $requisicoes[1]['chaveIdempotencia']);
    }

    public function test_nao_loga_nem_audita_dados_fiscais(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue, [
            'razao_social' => 'SENTINELA-RAZAO-SOCIAL-XYZ',
            'nome_fantasia' => 'SENTINELA-FANTASIA-XYZ',
            'inscricao_estadual' => '987654321',
        ]);
        $this->responderEmitenteCriado((string) Str::uuid());

        $this->action()->execute($venue);

        $logs = (string) json_encode(array_map(
            static fn ($registro) => [$registro->message, $registro->context],
            $handler->getRecords(),
        ));

        $auditoria = AuditLog::query()->where('action', 'notaflows.fiscal.emitente_cadastrado')->firstOrFail();
        $auditJson = (string) json_encode([$auditoria->before, $auditoria->after]);

        foreach (['SENTINELA-RAZAO-SOCIAL-XYZ', 'SENTINELA-FANTASIA-XYZ', '987654321'] as $sentinela) {
            $this->assertStringNotContainsString($sentinela, $logs);
            $this->assertStringNotContainsString($sentinela, $auditJson);
        }

        $registros = $handler->getRecords();
        $this->assertNotEmpty($registros);
        $contexto = $registros[0]->context;
        $this->assertSame($venue->id, $contexto['venue_id']);
        $this->assertSame('emitente', $contexto['etapa']);
        $this->assertSame('ok', $contexto['codigo']);
        $this->assertFalse($contexto['ja_configurado']);
    }

    public function test_nao_usa_principal_revendedor(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);
        $this->responderEmitenteCriado((string) Str::uuid());

        $this->action()->execute($venue);

        $requisicao = $this->fake->requisicoes()[0];
        $this->assertStringStartsWith('delegado:', $requisicao['principal']);
        $this->assertNotSame('revendedor', $requisicao['principal']);
    }

    public function test_estado_local_so_apos_confirmacao(): void
    {
        $venueA = $this->criarVenue();
        $this->criarVinculoAtivo($venueA);
        $settingsA = $this->criarSettings($venueA);

        $venueB = $this->criarVenue();
        $referenciaB = (string) Str::uuid();
        $settingsB = $this->criarSettings($venueB, [
            'emitente_referencia' => $referenciaB,
            'emitente_cadastrado_em' => now(),
        ]);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: indisponível.',
            503,
            'servico_indisponivel',
            'servico_indisponivel',
        ));

        try {
            $this->action()->execute($venueA);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $this->assertNull($settingsA->fresh()->emitente_referencia);
        $this->assertNull($settingsA->fresh()->emitente_cadastrado_em);
        $this->assertSame($referenciaB, $settingsB->fresh()->emitente_referencia);
    }

    public function test_dados_incompletos_nao_chamam_api(): void
    {
        $venueSemSettings = $this->criarVenue();
        $this->criarVinculoAtivo($venueSemSettings);

        try {
            $this->action()->execute($venueSemSettings);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_incompleto', $e->codigo());
        }

        $venueIncompleto = $this->criarVenue();
        $this->criarVinculoAtivo($venueIncompleto);
        $this->criarSettings($venueIncompleto, ['razao_social' => '']);

        try {
            $this->action()->execute($venueIncompleto);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_incompleto', $e->codigo());
        }

        $venueCrt3SemRegime = $this->criarVenue();
        $this->criarVinculoAtivo($venueCrt3SemRegime);
        $this->criarSettings($venueCrt3SemRegime, ['crt' => 3, 'regime_pis_cofins' => null]);

        try {
            $this->action()->execute($venueCrt3SemRegime);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('fiscal_incompleto', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_cnpj_invalido_falha_local(): void
    {
        $venue = $this->criarVenue(['tax_id' => '123.456']);
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('venue_sem_cnpj_valido', $e->codigo());
        }

        $venueSemCnpj = $this->criarVenue(['tax_id' => null]);
        $this->criarVinculoAtivo($venueSemCnpj);
        $this->criarSettings($venueSemCnpj);

        try {
            $this->action()->execute($venueSemCnpj);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('venue_sem_cnpj_valido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_vinculo_nao_operacional(): void
    {
        $venueSemVinculo = $this->criarVenue();
        $this->criarSettings($venueSemVinculo);

        try {
            $this->action()->execute($venueSemVinculo);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $venueSuspenso = $this->criarVenue();
        NotaFlowsOrganizacao::factory()->suspenso()->create(['venue_id' => $venueSuspenso->id]);
        $this->criarSettings($venueSuspenso);

        try {
            $this->action()->execute($venueSuspenso);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_422_mapeia_erros_por_campo(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: validação.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            'detalhe',
            ['razao_social' => ['Razão social inválida.']],
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame('validacao_falhou', $e->codigo());
            $this->assertSame(422, $e->status());
            $this->assertSame(['razao_social' => ['Razão social inválida.']], $e->erros());
        }

        $this->assertNull($settings->fresh()->emitente_referencia);
    }

    public function test_409_confirmado_vira_ja_configurado(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);
        $referencia = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsConflitoException(
            'NotaFlows 409 emitente_ja_cadastrado: já cadastrado.',
            409,
            'emitente_ja_cadastrado',
            'emitente_ja_cadastrado',
        ));
        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [
                ['referencia' => (string) Str::uuid(), 'cnpj' => '99.999.999/0001-99', 'series' => []],
                [
                    'referencia' => $referencia,
                    'cnpj' => '11.222.333/0001-81',
                    'ambiente' => 'homologacao',
                    'ativo' => true,
                    'csc_configurado' => false,
                    'series' => [['modelo' => 65, 'serie' => 1, 'ativa' => true]],
                ],
            ],
        ]));

        $resultado = $this->action()->execute($venue);

        $this->assertSame([
            'referencia' => $referencia,
            'ja_configurado' => true,
            'serie_reparada' => false,
        ], $resultado);
        $this->assertSame($referencia, $settings->fresh()->emitente_referencia);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame(['POST', '/v1/emitentes'], [$requisicoes[0]['metodo'], $requisicoes[0]['caminho']]);
        $this->assertSame(['GET', '/v1/emitentes'], [$requisicoes[1]['metodo'], $requisicoes[1]['caminho']]);
    }

    public function test_409_sem_confirmacao_falha(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsConflitoException(
            'NotaFlows 409 emitente_ja_cadastrado: já cadastrado.',
            409,
            'emitente_ja_cadastrado',
            'emitente_ja_cadastrado',
        ));
        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [
                ['referencia' => (string) Str::uuid(), 'cnpj' => '99.999.999/0001-99', 'series' => []],
            ],
        ]));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('emitente_inconsistente', $e->codigo());
        }

        $this->assertNull($settings->fresh()->emitente_referencia);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_403_escopo(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 escopo_insuficiente: escopo.',
            403,
            'escopo_insuficiente',
            'escopo_insuficiente',
        ));
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 requer_usuario: requer usuário.',
            403,
            'requer_usuario',
            'requer_usuario',
        ));
        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 emissao_bloqueada_por_inadimplencia: bloqueada.',
            403,
            'emissao_bloqueada_por_inadimplencia',
            'emissao_bloqueada_por_inadimplencia',
        ));

        foreach (['credencial_sem_permissao', 'credencial_sem_permissao', 'provedor_indisponivel_para_o_venue'] as $codigoEsperado) {
            try {
                $this->action()->execute($venue);
                $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
            } catch (NotaFlowsConfiguracaoFiscalException $e) {
                $this->assertSame($codigoEsperado, $e->codigo());
            }
        }
    }

    public function test_401_persistente(): void
    {
        $venue = $this->criarVenue();
        $vinculo = $this->criarVinculoAtivo($venue, ['ultimo_erro_codigo' => 'anterior']);
        $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsAutenticacaoException(
            'NotaFlows 401 nao_autenticado: não autenticado.',
            401,
            'nao_autenticado',
            'nao_autenticado',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('credencial_invalida', $e->codigo());
        }

        $this->assertSame('anterior', $vinculo->fresh()->ultimo_erro_codigo);
    }

    public function test_5xx_nao_grava(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue);

        $this->fake->responder('POST', '/v1/emitentes', new NotaFlowsServidorException(
            'NotaFlows 500 erro_interno: erro.',
            500,
            'erro_interno',
            'erro_interno',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConfiguracaoFiscalException.');
        } catch (NotaFlowsConfiguracaoFiscalException $e) {
            $this->assertSame('provedor_indisponivel', $e->codigo());
        }

        $this->assertNull($settings->fresh()->emitente_referencia);
    }

    public function test_lock_ocupado(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $this->criarSettings($venue);

        $lock = Cache::lock('notaflows:fiscal:'.$venue->id, 120);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue);
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('fiscal_em_andamento', $e->codigo());
            }
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_reparo_de_serie(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue, [], 'completo');
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'ambiente' => 'homologacao',
                'ativo' => true,
                'csc_configurado' => false,
                'series' => [],
            ]],
        ]));
        $this->fake->responder('POST', "/v1/emitentes/{$referencia}/series", new NotaFlowsResposta(201, [
            'dados' => ['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true],
        ]));

        $resultado = $this->action()->execute($venue);

        $this->assertSame([
            'referencia' => $referencia,
            'ja_configurado' => true,
            'serie_reparada' => true,
        ], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame(['GET', '/v1/emitentes'], [$requisicoes[0]['metodo'], $requisicoes[0]['caminho']]);
        $this->assertSame('POST', $requisicoes[1]['metodo']);
        $this->assertSame("/v1/emitentes/{$referencia}/series", $requisicoes[1]['caminho']);
        $this->assertSame(['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0], $requisicoes[1]['corpo']);
        $this->assertSame('neurabar:serie:'.$venue->id.':65:1', $requisicoes[1]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[1]['principal']);
    }

    public function test_409_serie_confirmada_por_listagem(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue, [], 'completo');
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $referencia,
                'cnpj' => self::CNPJ_DIGITOS,
                'series' => [['modelo' => 65, 'serie' => 1, 'ativa' => false]],
            ]],
        ]));
        $this->fake->responder('POST', "/v1/emitentes/{$referencia}/series", new NotaFlowsConflitoException(
            'NotaFlows 409 serie_ja_existe: já existe.',
            409,
            'serie_ja_existe',
            'serie_ja_existe',
        ));
        $this->fake->responder('GET', "/v1/emitentes/{$referencia}/series", new NotaFlowsResposta(200, [
            'dados' => [['modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0, 'ativa' => true]],
        ]));

        $resultado = $this->action()->execute($venue);

        $this->assertTrue($resultado['ja_configurado']);
        $this->assertTrue($resultado['serie_reparada']);
        $this->assertCount(3, $this->fake->requisicoes());
    }

    public function test_emitente_ja_confirmado_nao_faz_post(): void
    {
        $venue = $this->criarVenue();
        $this->criarVinculoAtivo($venue);
        $settings = $this->criarSettings($venue, [], 'completo');
        $referencia = (string) $settings->emitente_referencia;

        $this->fake->responder('GET', '/v1/emitentes', new NotaFlowsResposta(200, [
            'dados' => [
                ['referencia' => (string) Str::uuid(), 'cnpj' => '99.999.999/0001-99', 'series' => []],
                [
                    'referencia' => $referencia,
                    'cnpj' => self::CNPJ_DIGITOS,
                    'ambiente' => 'homologacao',
                    'ativo' => true,
                    'csc_configurado' => true,
                    'series' => [['modelo' => 65, 'serie' => 1, 'ativa' => true]],
                ],
            ],
        ]));

        $resultado = $this->action()->execute($venue);

        $this->assertSame([
            'referencia' => $referencia,
            'ja_configurado' => true,
            'serie_reparada' => false,
        ], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('GET', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/emitentes', $requisicoes[0]['caminho']);
        $this->assertNotNull($settings->fresh()->emitente_cadastrado_em);
    }
}
