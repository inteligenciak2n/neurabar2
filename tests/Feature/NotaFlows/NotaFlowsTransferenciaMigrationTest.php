<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\NotaFlowsVinculoEstado;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migrations novas da fase-9 (tabela notaflows_transferencias + tentativa_organizacao).
 */
class NotaFlowsTransferenciaMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_colunas_e_indices_existem(): void
    {
        $schema = Schema::connection('saas');

        $this->assertTrue($schema->hasTable('notaflows_transferencias'));

        $colunasEsperadas = [
            'id',
            'venue_id',
            'venue_aberta_id',
            'documento',
            'tentativa',
            'chave_idempotencia',
            'transferencia_uuid',
            'estado',
            'escopos',
            'motivo_recusa',
            'expira_em',
            'solicitada_em',
            'encerrada_em',
            'retomada_em',
            'ultimo_erro_codigo',
            'falhas_consecutivas',
            'ultima_consulta_em',
            'proxima_consulta_em',
            'created_at',
            'updated_at',
        ];

        foreach ($colunasEsperadas as $coluna) {
            $this->assertTrue($schema->hasColumn('notaflows_transferencias', $coluna), "coluna {$coluna} ausente");
        }

        $this->assertFalse($schema->hasColumn('notaflows_transferencias', 'webhook_url'));
        $this->assertFalse($schema->hasColumn('notaflows_transferencias', 'segredo_assinatura'));

        $indices = collect(DB::connection('saas')->select(
            "SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'notaflows_transferencias'",
        ))->keyBy('indexname');

        $esperados = [
            'notaflows_transferencias_venue_aberta_id_unique' => '(venue_aberta_id)',
            'notaflows_transferencias_transferencia_uuid_unique' => '(transferencia_uuid)',
            'notaflows_transferencias_venue_id_documento_tentativa_unique' => '(venue_id, documento, tentativa)',
            'notaflows_transferencias_estado_proxima_consulta_em_index' => '(estado, proxima_consulta_em)',
        ];

        foreach ($esperados as $nome => $colunas) {
            $this->assertTrue($indices->has($nome), "índice {$nome} ausente");
            $def = (string) $indices[$nome]->indexdef;
            $this->assertStringContainsString($colunas, $def);
            if (str_ends_with($nome, '_unique')) {
                $this->assertStringContainsString('UNIQUE', $def);
            }
        }
    }

    public function test_venue_aberta_id_e_unico(): void
    {
        $venue = Venue::factory()->create();

        NotaFlowsTransferencia::factory()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'tentativa' => 1,
        ]);

        // Controle: dois pedidos finais (NULL) do mesmo venue são permitidos.
        NotaFlowsTransferencia::factory()->recusada()->create([
            'venue_id' => $venue->id,
            'tentativa' => 2,
        ]);
        NotaFlowsTransferencia::factory()->recusada()->create([
            'venue_id' => $venue->id,
            'tentativa' => 3,
        ]);

        try {
            DB::connection('saas')->transaction(function () use ($venue): void {
                NotaFlowsTransferencia::factory()->create([
                    'venue_id' => $venue->id,
                    'venue_aberta_id' => $venue->id,
                    'tentativa' => 4,
                ]);
            });
            $this->fail('Unique de venue_aberta_id não foi aplicado.');
        } catch (UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(3, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());
    }

    public function test_down_remove_e_up_recria(): void
    {
        $schema = Schema::connection('saas');
        $pathTransferencia = 'database/migrations/saas/2026_12_28_000000_create_notaflows_transferencias_table.php';
        $pathTentativa = 'database/migrations/saas/2026_12_28_000001_add_tentativa_organizacao_to_notaflows_organizacoes.php';

        $this->assertTrue($schema->hasTable('notaflows_transferencias'));

        $this->artisan('migrate:rollback', [
            '--database' => 'saas',
            '--path' => $pathTransferencia,
            '--batch' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($schema->hasTable('notaflows_transferencias'));

        $this->artisan('migrate', [
            '--database' => 'saas',
            '--path' => $pathTransferencia,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($schema->hasTable('notaflows_transferencias'));

        $this->assertTrue($schema->hasColumn('notaflows_organizacoes', 'tentativa_organizacao'));

        $this->artisan('migrate:rollback', [
            '--database' => 'saas',
            '--path' => $pathTentativa,
            '--batch' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($schema->hasColumn('notaflows_organizacoes', 'tentativa_organizacao'));

        $this->artisan('migrate', [
            '--database' => 'saas',
            '--path' => $pathTentativa,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($schema->hasColumn('notaflows_organizacoes', 'tentativa_organizacao'));
    }

    public function test_tentativa_organizacao_default_1(): void
    {
        $organizacao = NotaFlowsOrganizacao::factory()->create();

        $cru = DB::connection('saas')
            ->table('notaflows_organizacoes')
            ->where('id', $organizacao->id)
            ->value('tentativa_organizacao');

        $this->assertSame(1, (int) $cru);
        $this->assertSame(1, $organizacao->fresh()->tentativa_organizacao);

        $venue = Venue::factory()->create();
        $linha = NotaFlowsOrganizacao::create([
            'venue_id' => $venue->id,
            'estado' => NotaFlowsVinculoEstado::Pendente,
            'escopos' => ['notas:emitir'],
            'tentativa_organizacao' => 2,
        ]);
        $this->assertSame(2, $linha->fresh()->tentativa_organizacao);
    }
}
