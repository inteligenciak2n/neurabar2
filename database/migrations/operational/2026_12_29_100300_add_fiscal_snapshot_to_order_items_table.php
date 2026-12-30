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
        'fiscal_snapshot',
        'fiscal_snapshot_gravado_em',
    ];

    public function up(): void
    {
        $faltantes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => ! Schema::hasColumn('order_items', $coluna),
        ));

        if ($faltantes === []) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table) use ($faltantes): void {
            if (in_array('fiscal_snapshot', $faltantes, true)) {
                $table->json('fiscal_snapshot')->nullable();
            }

            if (in_array('fiscal_snapshot_gravado_em', $faltantes, true)) {
                $table->timestamp('fiscal_snapshot_gravado_em')->nullable();
            }
        });
    }

    public function down(): void
    {
        $existentes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => Schema::hasColumn('order_items', $coluna),
        ));

        if ($existentes === []) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table) use ($existentes): void {
            $table->dropColumn($existentes);
        });
    }
};
