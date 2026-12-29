<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'saas';

    public function up(): void
    {
        $schema = Schema::connection('saas');

        if ($schema->hasTable('notaflows_webhook_eventos')) {
            return;
        }

        $schema->create('notaflows_webhook_eventos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('origem_tipo', 16);
            $table->uuid('origem_id');
            $table->string('evento', 64)->nullable();
            $table->uuid('referencia')->nullable();
            $table->char('dedup_hash', 64)->unique();
            $table->string('status', 16)->default('recebido');
            $table->string('erro_codigo', 64)->nullable();
            $table->json('dados_minimos')->nullable();
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->timestamp('recebido_em');
            $table->timestamp('processado_em')->nullable();
            $table->timestamps();

            $table->index(['status', 'recebido_em']);
            $table->index(['origem_tipo', 'origem_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('saas')->dropIfExists('notaflows_webhook_eventos');
    }
};
