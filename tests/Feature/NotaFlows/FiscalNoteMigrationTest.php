<?php

namespace Tests\Feature\NotaFlows;

use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migrations da emissão de NFC-e (T5.1, D2, D8, RD11).
 *
 * Referência do plano: FiscalNoteMigrationTest.
 */
class FiscalNoteMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    private const MIGRATION_FISCAL_NOTES = '2026_12_30_100000_create_fiscal_notes_table.php';

    private const MIGRATION_GATILHOS = '2026_12_30_100100_add_nfce_triggers_to_venue_fiscal_settings_table.php';

    /**
     * @return array<string, object>
     */
    private function colunasDe(string $tabela): array
    {
        $linhas = DB::connection('operation_default_1')->select(
            "select column_name, is_nullable, data_type from information_schema.columns where table_schema = 'public' and table_name = ?",
            [$tabela],
        );

        $colunas = [];

        foreach ($linhas as $linha) {
            $colunas[$linha->column_name] = $linha;
        }

        return $colunas;
    }

    public function test_up_cria_tabela_e_colunas_de_gatilho_com_defaults(): void
    {
        $colunas = $this->colunasDe('fiscal_notes');

        foreach ([
            'id', 'venue_id', 'attendance_id', 'tentativa', 'tipo', 'estado', 'origem', 'canal',
            'solicitada_por', 'chave_idempotencia', 'payload', 'payload_hash', 'referencia',
            'ambiente', 'status_provedor', 'motivo_codigo', 'motivo_detalhe', 'valor_total',
            'enviada_em', 'tentativas_envio', 'created_at', 'updated_at',
        ] as $coluna) {
            $this->assertArrayHasKey($coluna, $colunas, "Coluna fiscal_notes.{$coluna} ausente.");
        }

        $venue = Venue::factory()->create();
        $settings = VenueFiscalSettings::factory()->create(['venue_id' => $venue->id])->fresh();

        $this->assertSame('manual', $settings->nfce_gatilho_salao->value);
        $this->assertSame('manual', $settings->nfce_gatilho_delivery->value);

        $this->assertTrue(Schema::connection('operation_default_1')->hasTable('fiscal_notes'));
    }

    public function test_up_e_idempotente(): void
    {
        $this->noOperacional(function (): void {
            foreach ([self::MIGRATION_FISCAL_NOTES, self::MIGRATION_GATILHOS] as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);

                $migration->up();
                $migration->up();
            }
        });

        $this->assertArrayHasKey('estado', $this->colunasDe('fiscal_notes'));
        $this->assertArrayHasKey('nfce_gatilho_salao', $this->colunasDe('venue_fiscal_settings'));
    }

    public function test_down_reverte_sem_tocar_nas_demais_colunas(): void
    {
        $this->noOperacional(function (): void {
            foreach ([self::MIGRATION_GATILHOS, self::MIGRATION_FISCAL_NOTES] as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);
                $migration->down();
            }
        });

        $this->assertFalse(Schema::connection('operation_default_1')->hasTable('fiscal_notes'));

        $settings = $this->colunasDe('venue_fiscal_settings');
        $this->assertArrayNotHasKey('nfce_gatilho_salao', $settings);
        $this->assertArrayNotHasKey('nfce_gatilho_delivery', $settings);
        $this->assertArrayHasKey('crt', $settings);
        $this->assertArrayHasKey('serie_nfce', $settings);
        $this->assertArrayHasKey('emitente_referencia', $settings);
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
