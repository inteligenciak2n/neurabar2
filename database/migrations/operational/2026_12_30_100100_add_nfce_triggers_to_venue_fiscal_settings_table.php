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
        'nfce_gatilho_salao',
        'nfce_gatilho_delivery',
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
            if (in_array('nfce_gatilho_salao', $faltantes, true)) {
                $table->string('nfce_gatilho_salao', 12)->default('manual');
            }

            if (in_array('nfce_gatilho_delivery', $faltantes, true)) {
                $table->string('nfce_gatilho_delivery', 12)->default('manual');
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
