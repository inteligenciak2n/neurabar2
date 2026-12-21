<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'saas';

    public function up(): void
    {
        Schema::connection('saas')->create('notaflows_organizacoes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('venue_id')->constrained('venues')->cascadeOnDelete();
            $table->string('estado', 24)->default('pendente');
            $table->uuid('organizacao_uuid')->nullable();
            $table->string('estado_remoto', 24)->nullable();
            $table->json('escopos');
            $table->json('corpo_provisionamento')->nullable();
            $table->unsignedSmallInteger('tentativa_credencial')->default(1);
            $table->uuid('credencial_client_id')->nullable();
            $table->text('credencial_secret')->nullable();
            $table->timestamp('credencial_rotacionada_em')->nullable();
            $table->string('rotacao_chave', 128)->nullable();
            $table->string('ultimo_erro_codigo', 64)->nullable();
            $table->timestamp('ultima_reconciliacao_em')->nullable();
            $table->timestamp('provisionado_em')->nullable();
            $table->timestamp('encerrado_em')->nullable();
            $table->timestamps();

            $table->unique('venue_id');
            $table->unique('organizacao_uuid');
            $table->index('estado');
        });
    }

    public function down(): void
    {
        Schema::connection('saas')->dropIfExists('notaflows_organizacoes');
    }
};
