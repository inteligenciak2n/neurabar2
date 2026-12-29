<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fiscal_notes')) {
            return;
        }

        Schema::create('fiscal_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('venue_id')->index();
            $table->foreignUuid('attendance_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('tentativa')->default(1);
            $table->string('tipo', 10)->default('nfce');
            $table->string('estado', 30);
            $table->string('origem', 12);
            $table->string('canal', 10);
            $table->uuid('solicitada_por')->nullable();
            $table->string('chave_idempotencia', 128);
            $table->json('payload')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->uuid('referencia')->nullable();
            $table->string('ambiente', 20)->nullable();
            $table->string('status_provedor', 30)->nullable();
            $table->string('motivo_codigo', 60)->nullable();
            $table->json('motivo_detalhe')->nullable();
            $table->decimal('valor_total', 10, 2);
            $table->timestamp('enviada_em')->nullable();
            $table->unsignedSmallInteger('tentativas_envio')->default(0);
            $table->timestamps();

            $table->unique(['attendance_id', 'tentativa']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_notes');
    }
};
