<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->boolean('apply_cover')->default(true)->after('party_size');
            $table->boolean('apply_service_fee')->default(true)->after('apply_cover');
            $table->json('cover_quantities')->nullable()->after('apply_service_fee');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn(['apply_cover', 'apply_service_fee', 'cover_quantities']);
        });
    }
};
