<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migration de cancelamento idempotente e reversível (T7.2, D3, D6).
 *
 * Referência do plano: MigrationsFase7Test.
 */
class MigrationsFase7Test extends TestCase
{
    use RefreshAllDatabases;

    private const ARQUIVO = '2027_01_01_100000_add_cancelamento_to_fiscal_notes_table.php';

    /**
     * @var list<string>
     */
    private const COLUNAS = [
        'cancelamento_estado',
        'cancelamento_tentativa',
        'cancelamento_chave_idempotencia',
        'cancelamento_justificativa',
        'cancelamento_solicitada_por',
        'cancelamento_solicitada_em',
        'cancelamento_motivo_codigo',
        'cancelamento_motivo_detalhe',
    ];

    public function test_migration_e_idempotente(): void
    {
        $this->noOperacional(function (): void {
            $migration = require database_path('migrations/operational/'.self::ARQUIVO);
            $migration->up();
            $migration->up();

            $schema = Schema::connection('operation_default_1');

            foreach (self::COLUNAS as $coluna) {
                $this->assertTrue($schema->hasColumn('fiscal_notes', $coluna), "Coluna ausente: {$coluna}");
            }

            $indice = DB::selectOne(
                "select 1 from pg_indexes where schemaname = 'public' and tablename = ? and indexname = ?",
                ['fiscal_notes', 'fiscal_notes_cancelamento_estado_proxima_sincronizacao_em_index'],
            );
            $this->assertNotNull($indice, 'Índice de cancelamento ausente.');
        });
    }

    public function test_down_reverte(): void
    {
        $this->noOperacional(function (): void {
            $migration = require database_path('migrations/operational/'.self::ARQUIVO);
            $migration->down();

            $schema = Schema::connection('operation_default_1');

            foreach (self::COLUNAS as $coluna) {
                $this->assertFalse($schema->hasColumn('fiscal_notes', $coluna), "Coluna não removida: {$coluna}");
            }

            $this->assertTrue($schema->hasColumn('fiscal_notes', 'estado'));
            $this->assertTrue($schema->hasColumn('fiscal_notes', 'proxima_sincronizacao_em'));

            $indice = DB::selectOne(
                "select 1 from pg_indexes where schemaname = 'public' and tablename = ? and indexname = ?",
                ['fiscal_notes', 'fiscal_notes_cancelamento_estado_proxima_sincronizacao_em_index'],
            );
            $this->assertNull($indice, 'Índice de cancelamento não removido.');
        });
    }

    private function noOperacional(callable $executar): void
    {
        $anterior = DB::getDefaultConnection();
        DB::setDefaultConnection('operation_default_1');

        try {
            $executar();
        } finally {
            DB::setDefaultConnection($anterior);
        }
    }
}
