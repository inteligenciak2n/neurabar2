<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * RD20/D15/D16: validação local do e-mail do titular e nova chave após 422.
 */
class EmailTitularVenueNotaFlowsTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.dominios_email_representante' => [],
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): ProvisionarOrganizacaoNotaFlowsAction
    {
        return $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class);
    }

    private function criarVenueComOwner(string $emailOwner): Venue
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar E-mail',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Titular Teste',
            'email' => $emailOwner,
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return $venue;
    }

    private function responderOrganizacao(string $uuid): void
    {
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsResposta(201, [
            'uuid' => $uuid,
            'estado' => 'ativa',
        ]));
    }

    private function responderCredencial(string $organizacaoUuid, string $clientId, string $segredo): void
    {
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));
    }

    public function test_dominio_do_representante_falha_localmente(): void
    {
        config(['notaflows.dominios_email_representante' => ['neurabar.com']]);

        $venue = $this->criarVenueComOwner('titular@neurabar.com');

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('email_dominio_do_representante', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_dominio_nao_listado_segue(): void
    {
        config(['notaflows.dominios_email_representante' => ['neurabar.com']]);

        $venue = $this->criarVenueComOwner('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, (string) Str::uuid(), 'SEGREDO-OK-XYZ');

        $vinculo = $this->action()->execute($venue);

        $this->assertNotNull($vinculo->organizacao_uuid);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_lista_vazia_desliga_validacao(): void
    {
        config(['notaflows.dominios_email_representante' => []]);

        $venue = $this->criarVenueComOwner('titular@neurabar.com');
        $organizacaoUuid = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, (string) Str::uuid(), 'SEGREDO-OK-XYZ');

        $vinculo = $this->action()->execute($venue);

        $this->assertNotNull($vinculo->organizacao_uuid);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_comparacao_case_insensitive_e_dominio_exato(): void
    {
        config(['notaflows.dominios_email_representante' => ['rep.com']]);

        $venueMaiusculo = $this->criarVenueComOwner('Titular@REP.COM');

        try {
            $this->action()->execute($venueMaiusculo);
            $this->fail('Esperava falha local para domínio em maiúsculas.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('email_dominio_do_representante', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());

        // Subdomínio não casa com o domínio listado.
        $venueSubdominio = $this->criarVenueComOwner('titular@sub.rep.com');
        $organizacaoUuid = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, (string) Str::uuid(), 'SEGREDO-SUB-XYZ');

        $vinculo = $this->action()->execute($venueSubdominio);

        $this->assertNotNull($vinculo->organizacao_uuid);
        $this->assertCount(2, $this->fake->requisicoes());
    }

    public function test_422_email_dominio_incrementa_tentativa_e_zera_corpo(): void
    {
        $venue = $this->criarVenueComOwner('titular@example.com');

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsValidacaoException(
            'NotaFlows 422 email_dominio_do_representante: e-mail no domínio do representante.',
            422,
            'email_dominio_do_representante',
            'E-mail no domínio do representante',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame('email_dominio_do_representante', $e->codigo());
        }

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();

        $this->assertSame(2, $linha->tentativa_organizacao);
        $this->assertNull($linha->corpo_provisionamento);
        $this->assertSame('email_dominio_do_representante', $linha->ultimo_erro_codigo);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $linha->id)->first();
        $this->assertNull($cru->corpo_provisionamento);
        $this->assertSame(2, (int) $cru->tentativa_organizacao);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('neurabar:org:'.$venue->id, $requisicoes[0]['chaveIdempotencia']);
    }

    public function test_correcao_usa_nova_chave_e_novo_corpo(): void
    {
        $venue = $this->criarVenueComOwner('titular@example.com');

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsValidacaoException(
            'NotaFlows 422 email_dominio_do_representante: e-mail no domínio do representante.',
            422,
            'email_dominio_do_representante',
            'E-mail no domínio do representante',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException) {
            // esperado
        }

        $organizacaoUuid = (string) Str::uuid();
        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, (string) Str::uuid(), 'SEGREDO-CORRIGIDO-XYZ');

        $vinculo = $this->action()->execute($venue, [
            'nome' => 'Titular Corrigido',
            'email' => 'titular.corrigido@example.com',
        ]);

        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame(2, $vinculo->tentativa_organizacao);

        $requisicoes = $this->fake->requisicoes();
        $postsOrganizacao = array_values(array_filter(
            $requisicoes,
            static fn (array $r): bool => $r['metodo'] === 'POST' && $r['caminho'] === '/v1/organizacoes',
        ));

        $this->assertCount(2, $postsOrganizacao);
        $this->assertSame('neurabar:org:'.$venue->id, $postsOrganizacao[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:org:'.$venue->id.':2', $postsOrganizacao[1]['chaveIdempotencia']);
        $this->assertSame('titular@example.com', $postsOrganizacao[0]['corpo']['usuario_inicial']['email']);
        $this->assertSame('titular.corrigido@example.com', $postsOrganizacao[1]['corpo']['usuario_inicial']['email']);
    }

    public function test_tentativa_1_mantem_chave_legada(): void
    {
        $venue = $this->criarVenueComOwner('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, (string) Str::uuid(), 'SEGREDO-LEGADO-XYZ');

        $this->action()->execute($venue);

        $requisicoes = $this->fake->requisicoes();
        $this->assertSame('neurabar:org:'.$venue->id, $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringNotContainsString(':1', $requisicoes[0]['chaveIdempotencia']);
    }
}
