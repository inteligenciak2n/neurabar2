<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const COLUNAS = [
        'ncm_padrao',
        'cfop_padrao',
        'unidade_padrao',
        'origem_padrao',
        'csosn_padrao',
        'perfil_tributario_padrao',
    ];

    public function up(): void
    {
        $faltantes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => ! Schema::hasColumn('venue_fiscal_settings', $coluna),
        ));

        if ($faltantes === []) {
            return;
        }

        Schema::table('venue_fiscal_settings', function (Blueprint $table) use ($faltantes): void {
            if (in_array('ncm_padrao', $faltantes, true)) {
                $table->char('ncm_padrao', 8)->nullable();
            }

            if (in_array('cfop_padrao', $faltantes, true)) {
                $table->char('cfop_padrao', 4)->default('5102');
            }

            if (in_array('unidade_padrao', $faltantes, true)) {
                $table->string('unidade_padrao', 6)->default('UN');
            }

            if (in_array('origem_padrao', $faltantes, true)) {
                $table->unsignedTinyInteger('origem_padrao')->default(0);
            }

            if (in_array('csosn_padrao', $faltantes, true)) {
                $table->char('csosn_padrao', 3)->default('102');
            }

            if (in_array('perfil_tributario_padrao', $faltantes, true)) {
                $table->string('perfil_tributario_padrao', 30)->default('padrao');
            }
        });
    }

    public function down(): void
    {
        $existentes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => Schema::hasColumn('venue_fiscal_settings', $coluna),
        ));

        if ($existentes === []) {
            return;
        }

        Schema::table('venue_fiscal_settings', function (Blueprint $table) use ($existentes): void {
            $table->dropColumn($existentes);
        });
    }
};
