<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('venue_fiscal_settings')) {
            return;
        }

        if (! Schema::hasColumn('venue_fiscal_settings', 'certificado_alerta_vencimento_em')) {
            Schema::table('venue_fiscal_settings', function (Blueprint $table): void {
                $table->timestamp('certificado_alerta_vencimento_em')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('venue_fiscal_settings')
            && Schema::hasColumn('venue_fiscal_settings', 'certificado_alerta_vencimento_em')) {
            Schema::table('venue_fiscal_settings', function (Blueprint $table): void {
                $table->dropColumn('certificado_alerta_vencimento_em');
            });
        }
    }
};
