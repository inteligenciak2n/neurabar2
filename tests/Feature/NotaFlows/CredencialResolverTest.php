<?php

namespace Tests\Feature\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\NotaFlowsCredencialResolver;
use App\Services\NotaFlows\NotaFlowsPrincipalTipo;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Ponto único de obtenção do principal delegado de um venue (T2.7, D8).
 *
 * Referência do plano: CredencialResolverTest.
 */
class CredencialResolverTest extends TestCase
{
    use RefreshAllDatabases;

    private function resolver(): NotaFlowsCredencialResolver
    {
        return $this->app->make(NotaFlowsCredencialResolver::class);
    }

    public function test_devolve_principal_delegado_com_escopos(): void
    {
        $venue = Venue::factory()->create();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-RESOLVER-XYZ';

        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'credencial_client_id' => $clientId,
            'credencial_secret' => $segredo,
        ]);

        $principal = $this->resolver()->principalDoVenue($venue);

        $this->assertSame(NotaFlowsPrincipalTipo::Delegado, $principal->tipo());
        $this->assertSame($clientId, $principal->clientId());
        $this->assertSame($segredo, $principal->clientSecret());
        $this->assertSame([
            'notas:emitir',
            'notas:consultar',
            'certificados:gerir',
            'organizacoes:gerir',
            'webhooks:gerir',
        ], $principal->escopos());
        $this->assertNotContains('organizacoes:provisionar', (array) $principal->escopos());
    }

    public function test_isolamento_entre_venues(): void
    {
        $venueA = Venue::factory()->create();
        $venueB = Venue::factory()->create();
        $venueRuido = Venue::factory()->create();

        $clientA = (string) Str::uuid();
        $clientB = (string) Str::uuid();

        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venueA->id,
            'credencial_client_id' => $clientA,
            'credencial_secret' => 'SEGREDO-A-XYZ',
        ]);
        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venueB->id,
            'credencial_client_id' => $clientB,
            'credencial_secret' => 'SEGREDO-B-XYZ',
        ]);
        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venueRuido->id,
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-RUIDO-XYZ',
        ]);

        $principalA = $this->resolver()->principalDoVenue($venueA);
        $principalB = $this->resolver()->principalDoVenue($venueB);

        $this->assertSame($clientA, $principalA->clientId());
        $this->assertSame('SEGREDO-A-XYZ', $principalA->clientSecret());
        $this->assertSame($clientB, $principalB->clientId());
        $this->assertSame('SEGREDO-B-XYZ', $principalB->clientSecret());
        $this->assertNotSame($principalA->clientId(), $principalB->clientId());
        $this->assertNotSame($principalA->clientSecret(), $principalB->clientSecret());
    }

    public function test_sem_vinculo_falha_fechado(): void
    {
        $venue = Venue::factory()->create();

        try {
            $this->resolver()->principalDoVenue($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function estadosNaoOperaveisProvider(): array
    {
        return [
            'pendente' => ['pendente'],
            'organizacao_criada' => ['organizacaoCriada'],
            'suspenso' => ['suspenso'],
            'encerrado' => ['encerrado'],
        ];
    }

    #[DataProvider('estadosNaoOperaveisProvider')]
    public function test_estados_nao_operaveis_falham_fechado(string $estadoFactory): void
    {
        $venue = Venue::factory()->create();

        NotaFlowsOrganizacao::factory()->{$estadoFactory}()->create(['venue_id' => $venue->id]);

        try {
            $this->resolver()->principalDoVenue($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }
    }

    public function test_ativo_sem_credencial_falha_fechado(): void
    {
        foreach (['client_id', 'secret'] as $campoAusente) {
            $venue = Venue::factory()->create();

            $overrides = $campoAusente === 'client_id'
                ? ['credencial_client_id' => null]
                : ['credencial_secret' => null];

            NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
                'venue_id' => $venue->id,
            ], $overrides));

            try {
                $this->resolver()->principalDoVenue($venue);
                $this->fail("Esperava NotaFlowsProvisionamentoException sem {$campoAusente}.");
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
            }
        }
    }

    public function test_principal_nao_e_serializavel(): void
    {
        $venue = Venue::factory()->create();

        NotaFlowsOrganizacao::factory()->ativo()->create(['venue_id' => $venue->id]);

        $principal = $this->resolver()->principalDoVenue($venue);

        $this->expectException(LogicException::class);
        serialize($principal);
    }

    public function test_cada_chamada_cria_principal_novo(): void
    {
        $venue = Venue::factory()->create();

        NotaFlowsOrganizacao::factory()->ativo()->create(['venue_id' => $venue->id]);

        $primeiro = $this->resolver()->principalDoVenue($venue);
        $segundo = $this->resolver()->principalDoVenue($venue);

        $this->assertNotSame($primeiro, $segundo);
    }
}
