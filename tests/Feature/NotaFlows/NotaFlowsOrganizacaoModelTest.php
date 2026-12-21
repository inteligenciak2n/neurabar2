<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Vínculo venue ↔ organização NotaFlows na conexão saas (D1, D2).
 *
 * Referência do plano: NotaFlowsOrganizacaoModelTest.
 */
class NotaFlowsOrganizacaoModelTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_secret_fica_criptografado_no_banco(): void
    {
        $venue = Venue::factory()->create();
        $segredo = 'SEGREDO-EM-TEXTO-PLANO-XYZ';

        $organizacao = NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'credencial_secret' => $segredo,
        ]);

        $cru = DB::connection('saas')
            ->table('notaflows_organizacoes')
            ->where('id', $organizacao->id)
            ->value('credencial_secret');

        $this->assertIsString($cru);
        $this->assertNotSame('', $cru);
        $this->assertNotSame($segredo, $cru);
        $this->assertStringNotContainsString($segredo, $cru);
        $this->assertSame($segredo, Crypt::decryptString($cru));
        $this->assertSame($segredo, $organizacao->fresh()->credencial_secret);
    }

    public function test_secret_nao_vaza_em_serializacao(): void
    {
        $venue = Venue::factory()->create();
        $segredo = 'SEGREDO-SERIALIZAR-XYZ';

        $organizacao = NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'credencial_secret' => $segredo,
        ]);

        $array = $organizacao->fresh()->toArray();

        $this->assertArrayNotHasKey('credencial_secret', $array);
        $this->assertStringNotContainsString($segredo, $organizacao->fresh()->toJson());
        $this->assertStringNotContainsString('credencial_secret', $organizacao->fresh()->toJson());
    }

    public function test_mass_assignment_nao_aceita_secret(): void
    {
        $venue = Venue::factory()->create();
        $clientId = (string) Str::uuid();

        $organizacao = NotaFlowsOrganizacao::create([
            'venue_id' => $venue->id,
            'estado' => NotaFlowsVinculoEstado::Pendente,
            'escopos' => ['notas:emitir'],
            'credencial_secret' => 'INJETADO-POR-MASS-ASSIGNMENT',
            'credencial_client_id' => $clientId,
        ]);

        $organizacao->fill([
            'credencial_secret' => 'INJETADO-POR-FILL',
            'credencial_client_id' => $clientId,
        ]);

        $cru = DB::connection('saas')
            ->table('notaflows_organizacoes')
            ->where('id', $organizacao->id)
            ->first();

        $this->assertNotNull($cru);
        $this->assertNull($cru->credencial_secret);
        $this->assertNull($cru->credencial_client_id);
        $this->assertNull($organizacao->fresh()->credencial_secret);
        $this->assertNull($organizacao->fresh()->credencial_client_id);
    }

    public function test_venue_id_e_unico(): void
    {
        $venue = Venue::factory()->create();
        NotaFlowsOrganizacao::factory()->pendente()->create(['venue_id' => $venue->id]);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::connection('saas')->transaction(function () use ($venue): void {
            NotaFlowsOrganizacao::factory()->pendente()->create(['venue_id' => $venue->id]);
        });
    }

    public function test_organizacao_uuid_e_unico(): void
    {
        $uuid = (string) Str::uuid();
        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => Venue::factory()->create()->id,
            'organizacao_uuid' => $uuid,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::connection('saas')->transaction(function () use ($uuid): void {
            NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
                'venue_id' => Venue::factory()->create()->id,
                'organizacao_uuid' => $uuid,
            ]);
        });
    }

    public function test_relacao_venue_e_conexao_saas(): void
    {
        $venue = Venue::factory()->create();
        $organizacao = NotaFlowsOrganizacao::factory()->ativo()->create(['venue_id' => $venue->id]);

        $this->assertSame('saas', $organizacao->getConnectionName());
        $this->assertNotNull($venue->fresh()->notaFlowsOrganizacao);
        $this->assertSame($organizacao->id, $venue->fresh()->notaFlowsOrganizacao->id);
        $this->assertSame($venue->id, $organizacao->venue->id);
    }

    public function test_enum_operavel_e_estados_da_factory(): void
    {
        foreach (NotaFlowsVinculoEstado::cases() as $estado) {
            $this->assertSame($estado === NotaFlowsVinculoEstado::Ativo, $estado->operavel());
        }

        $this->assertSame('pendente', NotaFlowsVinculoEstado::Pendente->value);
        $this->assertSame('organizacao_criada', NotaFlowsVinculoEstado::OrganizacaoCriada->value);
        $this->assertSame('ativo', NotaFlowsVinculoEstado::Ativo->value);
        $this->assertSame('suspenso', NotaFlowsVinculoEstado::Suspenso->value);
        $this->assertSame('encerrado', NotaFlowsVinculoEstado::Encerrado->value);

        $ativo = NotaFlowsOrganizacao::factory()->ativo()->create();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $ativo->estado);
        $this->assertNotNull($ativo->organizacao_uuid);
        $this->assertNotNull($ativo->credencial_client_id);
        $this->assertNotNull($ativo->credencial_secret);

        $pendente = NotaFlowsOrganizacao::factory()->pendente()->create();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $pendente->estado);

        $criada = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $criada->estado);
        $this->assertNotNull($criada->organizacao_uuid);
        $this->assertNull($criada->credencial_secret);

        $suspenso = NotaFlowsOrganizacao::factory()->suspenso()->create();
        $this->assertSame(NotaFlowsVinculoEstado::Suspenso, $suspenso->estado);

        $encerrado = NotaFlowsOrganizacao::factory()->encerrado()->create();
        $this->assertSame(NotaFlowsVinculoEstado::Encerrado, $encerrado->estado);
        $this->assertNull($encerrado->credencial_secret);
        $this->assertNotNull($encerrado->encerrado_em);
    }

    public function test_estado_default_e_pendente(): void
    {
        $venue = Venue::factory()->create();

        $organizacao = NotaFlowsOrganizacao::query()->create([
            'venue_id' => $venue->id,
            'escopos' => ['notas:emitir'],
        ]);

        $organizacao->refresh();

        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $organizacao->estado);
        $this->assertSame(1, $organizacao->tentativa_credencial);
    }
}
