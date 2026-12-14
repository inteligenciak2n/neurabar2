<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('venue_settings', function (Blueprint $table): void {
            $table->boolean('checkout_discount_enabled')->default(false)->after('service_fee_percent');
            $table->decimal('checkout_discount_max_amount', 10, 2)->nullable()->after('checkout_discount_enabled');
            $table->decimal('checkout_discount_max_percent', 5, 2)->nullable()->after('checkout_discount_max_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('venue_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'checkout_discount_enabled',
                'checkout_discount_max_amount',
                'checkout_discount_max_percent',
            ]);
        });
    }
};
