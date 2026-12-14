<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('table_credit_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('venue_id')->index();
            $table->uuid('service_location_id')->index();
            $table->uuid('attendance_id')->nullable()->index();
            $table->uuid('payment_id')->nullable()->index();
            $table->string('type');
            $table->decimal('amount', 10, 2);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['venue_id', 'service_location_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_credit_entries');
    }
};
