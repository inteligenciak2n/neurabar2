<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'saas';

    public function up(): void
    {
        Schema::connection('saas')->create('notaflows_transferencias', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('venue_id')->constrained('venues')->cascadeOnDelete();
            $table->uuid('venue_aberta_id')->nullable()->unique();
            $table->string('documento', 14);
            $table->unsignedSmallInteger('tentativa')->default(1);
            $table->string('chave_idempotencia', 128);
            $table->uuid('transferencia_uuid')->nullable()->unique();
            $table->string('estado', 32)->default('pendente');
            $table->json('escopos');
            $table->string('motivo_recusa', 32)->nullable();
            $table->timestamp('expira_em')->nullable();
            $table->timestamp('solicitada_em')->nullable();
            $table->timestamp('encerrada_em')->nullable();
            $table->timestamp('retomada_em')->nullable();
            $table->string('ultimo_erro_codigo', 64)->nullable();
            $table->unsignedSmallInteger('falhas_consecutivas')->default(0);
            $table->timestamp('ultima_consulta_em')->nullable();
            $table->timestamp('proxima_consulta_em')->nullable();
            $table->timestamps();

            $table->unique(['venue_id', 'documento', 'tentativa']);
            $table->index(['estado', 'proxima_consulta_em']);
        });
    }

    public function down(): void
    {
        Schema::connection('saas')->dropIfExists('notaflows_transferencias');
    }
};
