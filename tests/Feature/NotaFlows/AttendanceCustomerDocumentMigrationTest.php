<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migration de `attendances.customer_document` idempotente e reversível (T11.1, D1).
 *
 * Referência do plano: AttendanceCustomerDocumentMigrationTest.
 */
class AttendanceCustomerDocumentMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    private const ARQUIVO = '2027_01_02_100000_add_customer_document_to_attendances_table.php';

    public function test_migration_idempotente_e_reversivel(): void
    {
        $this->noOperacional(function (): void {
            $schema = Schema::connection('operation_default_1');

            $this->assertTrue($schema->hasColumn('attendances', 'customer_document'));

            $migration = require database_path('migrations/operational/'.self::ARQUIVO);

            $migration->up();
            $migration->up();

            $this->assertTrue($schema->hasColumn('attendances', 'customer_document'));

            $coluna = DB::connection('operation_default_1')->selectOne(
                "select data_type, character_maximum_length, is_nullable from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = ?",
                ['attendances', 'customer_document'],
            );

            $this->assertNotNull($coluna);
            $this->assertSame('character varying', $coluna->data_type);
            $this->assertSame(14, (int) $coluna->character_maximum_length);
            $this->assertSame('YES', $coluna->is_nullable);

            $migration->down();

            $this->assertFalse($schema->hasColumn('attendances', 'customer_document'));
            $this->assertTrue($schema->hasColumn('attendances', 'customer_identifier'));

            $migration->up();

            $this->assertTrue($schema->hasColumn('attendances', 'customer_document'));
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
