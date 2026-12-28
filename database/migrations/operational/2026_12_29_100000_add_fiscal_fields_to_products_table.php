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
        'ncm',
        'cfop',
        'unidade',
        'origem',
        'csosn',
        'perfil_tributario',
        'gtin',
    ];

    public function up(): void
    {
        $faltantes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => ! Schema::hasColumn('products', $coluna),
        ));

        if ($faltantes === []) {
            return;
        }

        Schema::table('products', function (Blueprint $table) use ($faltantes): void {
            if (in_array('ncm', $faltantes, true)) {
                $table->char('ncm', 8)->nullable();
            }

            if (in_array('cfop', $faltantes, true)) {
                $table->char('cfop', 4)->nullable();
            }

            if (in_array('unidade', $faltantes, true)) {
                $table->string('unidade', 6)->nullable();
            }

            if (in_array('origem', $faltantes, true)) {
                $table->unsignedTinyInteger('origem')->nullable();
            }

            if (in_array('csosn', $faltantes, true)) {
                $table->char('csosn', 3)->nullable();
            }

            if (in_array('perfil_tributario', $faltantes, true)) {
                $table->string('perfil_tributario', 30)->nullable();
            }

            if (in_array('gtin', $faltantes, true)) {
                $table->string('gtin', 14)->nullable();
            }
        });
    }

    public function down(): void
    {
        $existentes = array_values(array_filter(
            self::COLUNAS,
            static fn (string $coluna): bool => Schema::hasColumn('products', $coluna),
        ));

        if ($existentes === []) {
            return;
        }

        Schema::table('products', function (Blueprint $table) use ($existentes): void {
            $table->dropColumn($existentes);
        });
    }
};
