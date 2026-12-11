<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('venue_id')->index();
            $table->uuid('attendance_id')->nullable()->index();
            $table->string('event_type', 40)->index();
            $table->string('location_label', 120)->nullable();
            $table->string('summary', 255);
            $table->string('from_label', 120)->nullable();
            $table->string('to_label', 120)->nullable();
            $table->string('reason', 500)->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->integer('quantity')->default(0);
            $table->uuid('performed_by')->nullable();
            $table->string('performed_by_name', 120)->nullable();
            $table->timestamps();

            $table->index(['venue_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_audit_logs');
    }
};
