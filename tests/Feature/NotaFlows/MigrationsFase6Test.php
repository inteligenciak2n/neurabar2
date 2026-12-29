<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migrations da fase-6 idempotentes e reversíveis (T6.2, P16/P17).
 *
 * Referência do plano: MigrationsFase6Test.
 */
class MigrationsFase6Test extends TestCase
{
    use RefreshAllDatabases;

    /**
     * @var list<string>
     */
    private const SAAS = [
        '2026_12_31_000000_add_webhook_to_notaflows_organizacoes.php',
        '2026_12_31_000100_add_webhook_to_notaflows_transferencias.php',
        '2026_12_31_000200_create_notaflows_webhook_eventos_table.php',
    ];

    /**
     * @var list<string>
     */
    private const OPERACIONAL = [
        '2026_12_31_100000_add_sincronizacao_to_fiscal_notes_table.php',
        '2026_12_31_100100_add_certificado_alerta_to_venue_fiscal_settings_table.php',
    ];

    public function test_migrations_sao_idempotentes(): void
    {
        foreach (self::SAAS as $arquivo) {
            $migration = require database_path('migrations/saas/'.$arquivo);
            $migration->up();
            $migration->up();
        }

        $this->noOperacional(function (): void {
            foreach (self::OPERACIONAL as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);
                $migration->up();
                $migration->up();
            }
        });

        $saas = Schema::connection('saas');
        $this->assertTrue($saas->hasTable('notaflows_webhook_eventos'));
        $this->assertTrue($saas->hasColumn('notaflows_organizacoes', 'webhook_segredo'));
        $this->assertTrue($saas->hasColumn('notaflows_organizacoes', 'proxima_sincronizacao_em'));
        $this->assertTrue($saas->hasColumn('notaflows_transferencias', 'webhook_habilitado'));

        $this->assertTrue(Schema::connection('operation_default_1')->hasColumn('fiscal_notes', 'sincronizacao_erro_codigo'));
        $this->assertTrue(Schema::connection('operation_default_1')->hasColumn('fiscal_notes', 'proxima_sincronizacao_em'));
        $this->assertTrue(Schema::connection('operation_default_1')->hasColumn('venue_fiscal_settings', 'certificado_alerta_vencimento_em'));
    }

    public function test_down_reverte(): void
    {
        $this->noOperacional(function (): void {
            foreach (array_reverse(self::OPERACIONAL) as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);
                $migration->down();
            }
        });

        foreach (array_reverse(self::SAAS) as $arquivo) {
            $migration = require database_path('migrations/saas/'.$arquivo);
            $migration->down();
        }

        $saas = Schema::connection('saas');
        $this->assertFalse($saas->hasTable('notaflows_webhook_eventos'));
        $this->assertFalse($saas->hasColumn('notaflows_organizacoes', 'webhook_segredo'));
        $this->assertFalse($saas->hasColumn('notaflows_organizacoes', 'webhook_estado'));
        $this->assertFalse($saas->hasColumn('notaflows_organizacoes', 'proxima_sincronizacao_em'));
        $this->assertTrue($saas->hasColumn('notaflows_organizacoes', 'credencial_secret'));
        $this->assertFalse($saas->hasColumn('notaflows_transferencias', 'webhook_habilitado'));
        $this->assertFalse($saas->hasColumn('notaflows_transferencias', 'webhook_segredo'));
        $this->assertTrue($saas->hasColumn('notaflows_transferencias', 'documento'));

        $op = Schema::connection('operation_default_1');
        $this->assertFalse($op->hasColumn('fiscal_notes', 'chave_acesso'));
        $this->assertFalse($op->hasColumn('fiscal_notes', 'sincronizacao_erro_codigo'));
        $this->assertTrue($op->hasColumn('fiscal_notes', 'referencia'));
        $this->assertFalse($op->hasColumn('venue_fiscal_settings', 'certificado_alerta_vencimento_em'));
        $this->assertTrue($op->hasColumn('venue_fiscal_settings', 'certificado_valido_ate'));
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
