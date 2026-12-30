<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migration nova do vínculo na conexão saas (P16/P17).
 *
 * Referência do plano: NotaFlowsOrganizacaoMigrationTest.
 */
class NotaFlowsOrganizacaoMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_down_remove_a_tabela(): void
    {
        $schema = Schema::connection('saas');

        $this->assertTrue($schema->hasTable('notaflows_organizacoes'));

        $this->artisan('migrate:rollback', [
            '--database' => 'saas',
            '--path' => 'database/migrations/saas/2026_12_22_000000_create_notaflows_organizacoes_table.php',
            '--batch' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($schema->hasTable('notaflows_organizacoes'));
    }
}
