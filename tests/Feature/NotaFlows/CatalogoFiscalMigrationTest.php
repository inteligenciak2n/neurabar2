<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\PerfilTributario;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshAllDatabases;
use Tests\TestCase;
use Throwable;

/**
 * Migrations operacionais do catálogo fiscal (T4.1, D1, D2, D6).
 *
 * Referência do plano: CatalogoFiscalMigrationTest.
 */
class CatalogoFiscalMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    /**
     * @var list<string>
     */
    private const MIGRATIONS = [
        '2026_12_29_100000_add_fiscal_fields_to_products_table.php',
        '2026_12_29_100100_add_fiscal_fields_to_combos_table.php',
        '2026_12_29_100200_add_catalog_defaults_to_venue_fiscal_settings_table.php',
        '2026_12_29_100300_add_fiscal_snapshot_to_order_items_table.php',
    ];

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

    public function test_up_adiciona_colunas_fiscais_em_produtos_e_combos(): void
    {
        foreach (['products', 'combos'] as $tabela) {
            $colunas = $this->colunasDe($tabela);

            foreach (['ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario', 'gtin'] as $coluna) {
                $this->assertArrayHasKey($coluna, $colunas, "Coluna {$tabela}.{$coluna} ausente.");
                $this->assertSame('YES', $colunas[$coluna]->is_nullable, "Coluna {$tabela}.{$coluna} deveria aceitar nulo.");
            }
        }
    }

    public function test_up_adiciona_padroes_ao_venue_fiscal_settings_com_defaults(): void
    {
        $venue = Venue::factory()->create();

        $settings = VenueFiscalSettings::factory()->create(['venue_id' => $venue->id])->fresh();

        $this->assertNull($settings->ncm_padrao);
        $this->assertSame('5102', $settings->cfop_padrao);
        $this->assertSame('UN', $settings->unidade_padrao);
        $this->assertSame(0, $settings->origem_padrao);
        $this->assertSame('102', $settings->csosn_padrao);
        $this->assertSame(PerfilTributario::Padrao, $settings->perfil_tributario_padrao);
    }

    public function test_up_adiciona_snapshot_em_order_items(): void
    {
        $colunas = $this->colunasDe('order_items');

        $this->assertArrayHasKey('fiscal_snapshot', $colunas);
        $this->assertSame('YES', $colunas['fiscal_snapshot']->is_nullable);
        $this->assertSame('json', $colunas['fiscal_snapshot']->data_type);

        $this->assertArrayHasKey('fiscal_snapshot_gravado_em', $colunas);
        $this->assertSame('YES', $colunas['fiscal_snapshot_gravado_em']->is_nullable);
        $this->assertStringStartsWith('timestamp', $colunas['fiscal_snapshot_gravado_em']->data_type);
    }

    public function test_up_e_idempotente(): void
    {
        $this->noOperacional(function (): void {
            foreach (self::MIGRATIONS as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);

                $migration->up();
                $migration->up();
            }
        });

        $this->assertArrayHasKey('ncm', $this->colunasDe('products'));
        $this->assertArrayHasKey('ncm', $this->colunasDe('combos'));
        $this->assertArrayHasKey('cfop_padrao', $this->colunasDe('venue_fiscal_settings'));
        $this->assertArrayHasKey('fiscal_snapshot', $this->colunasDe('order_items'));
    }

    public function test_down_remove_as_colunas_sem_tocar_nas_demais(): void
    {
        $this->noOperacional(function (): void {
            foreach (self::MIGRATIONS as $arquivo) {
                $migration = require database_path('migrations/operational/'.$arquivo);
                $migration->down();
            }
        });

        $produtos = $this->colunasDe('products');
        $combos = $this->colunasDe('combos');
        $settings = $this->colunasDe('venue_fiscal_settings');
        $items = $this->colunasDe('order_items');

        foreach (['ncm', 'cfop', 'unidade', 'origem', 'csosn', 'perfil_tributario', 'gtin'] as $coluna) {
            $this->assertArrayNotHasKey($coluna, $produtos);
            $this->assertArrayNotHasKey($coluna, $combos);
        }

        foreach (['ncm_padrao', 'cfop_padrao', 'unidade_padrao', 'origem_padrao', 'csosn_padrao', 'perfil_tributario_padrao'] as $coluna) {
            $this->assertArrayNotHasKey($coluna, $settings);
        }

        $this->assertArrayNotHasKey('fiscal_snapshot', $items);
        $this->assertArrayNotHasKey('fiscal_snapshot_gravado_em', $items);

        $this->assertArrayHasKey('name', $produtos);
        $this->assertArrayHasKey('price', $produtos);
        $this->assertArrayHasKey('name', $combos);
        $this->assertArrayHasKey('price', $combos);
        $this->assertArrayHasKey('crt', $settings);
        $this->assertArrayHasKey('unit_price', $items);

        $this->assertTrue(Schema::connection('operation_default_1')->hasTable('products'));
        $this->assertTrue(Schema::connection('operation_default_1')->hasTable('combos'));
        $this->assertTrue(Schema::connection('operation_default_1')->hasTable('venue_fiscal_settings'));
        $this->assertTrue(Schema::connection('operation_default_1')->hasTable('order_items'));
    }

    /**
     * Migrations operacionais usam a conexão padrão do Schema; nos testes o
     * banco operacional é `operation_default_1`.
     */
    private function noOperacional(callable $executar): void
    {
        $anterior = DB::getDefaultConnection();
        DB::setDefaultConnection('operation_default_1');

        try {
            $executar();
        } catch (Throwable $e) {
            throw $e;
        } finally {
            DB::setDefaultConnection($anterior);
        }
    }
}
