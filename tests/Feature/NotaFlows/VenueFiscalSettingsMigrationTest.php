<?php

namespace Tests\Feature\NotaFlows;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Migration operacional `venue_fiscal_settings` (T3.2, D1, D7).
 *
 * Referência do plano: VenueFiscalSettingsMigrationTest.
 */
class VenueFiscalSettingsMigrationTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_colunas_existem_sem_colunas_secretas(): void
    {
        $colunas = Schema::connection('operation_default_1')->getColumnListing('venue_fiscal_settings');

        $esperadas = [
            'id',
            'venue_id',
            'razao_social',
            'nome_fantasia',
            'inscricao_estadual',
            'crt',
            'regime_pis_cofins',
            'uf',
            'codigo_municipio',
            'municipio',
            'logradouro',
            'bairro',
            'numero',
            'complemento',
            'cep',
            'telefone',
            'serie_nfce',
            'ultimo_numero_nfce',
            'emitente_referencia',
            'emitente_cadastrado_em',
            'certificado_referencia',
            'certificado_titular_cnpj',
            'certificado_valido_ate',
            'certificado_enviado_em',
            'csc_id',
            'csc_configurado_em',
            'created_at',
            'updated_at',
        ];

        foreach ($esperadas as $coluna) {
            $this->assertContains($coluna, $colunas, "Coluna ausente: {$coluna}.");
        }

        foreach ($colunas as $coluna) {
            $this->assertDoesNotMatchRegularExpression(
                '/pfx|senha|password|csc_codigo|csc_code/i',
                $coluna,
                "Coluna secreta encontrada: {$coluna}.",
            );
        }
    }

    public function test_venue_id_e_unico(): void
    {
        $venueId = (string) Str::uuid();
        $agora = now();

        DB::connection('operation_default_1')->table('venue_fiscal_settings')->insert([
            'id' => (string) Str::uuid(),
            'venue_id' => $venueId,
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::connection('operation_default_1')->table('venue_fiscal_settings')->insert([
            'id' => (string) Str::uuid(),
            'venue_id' => $venueId,
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);
    }

    public function test_rollback_remove_tabela(): void
    {
        $schema = Schema::connection('operation_default_1');

        $this->assertTrue($schema->hasTable('venue_fiscal_settings'));

        $this->artisan('migrate:rollback', [
            '--database' => 'operation_default_1',
            '--path' => 'database/migrations/operational/2026_12_22_100000_create_venue_fiscal_settings_table.php',
            '--batch' => 1,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($schema->hasTable('venue_fiscal_settings'));
    }
}
