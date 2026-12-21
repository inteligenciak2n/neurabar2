<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_fiscal_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('venue_id')->unique();
            $table->string('razao_social', 255)->nullable();
            $table->string('nome_fantasia', 255)->nullable();
            $table->string('inscricao_estadual', 20)->nullable();
            $table->unsignedTinyInteger('crt')->nullable();
            $table->string('regime_pis_cofins', 20)->nullable();
            $table->char('uf', 2)->nullable();
            $table->char('codigo_municipio', 7)->nullable();
            $table->string('municipio', 120)->nullable();
            $table->string('logradouro', 255)->nullable();
            $table->string('bairro', 120)->nullable();
            $table->string('numero', 20)->nullable();
            $table->string('complemento', 120)->nullable();
            $table->char('cep', 8)->nullable();
            $table->string('telefone', 20)->nullable();
            $table->unsignedSmallInteger('serie_nfce')->default(1);
            $table->unsignedInteger('ultimo_numero_nfce')->default(0);
            $table->uuid('emitente_referencia')->nullable();
            $table->timestamp('emitente_cadastrado_em')->nullable();
            $table->uuid('certificado_referencia')->nullable();
            $table->string('certificado_titular_cnpj', 14)->nullable();
            $table->date('certificado_valido_ate')->nullable();
            $table->timestamp('certificado_enviado_em')->nullable();
            $table->string('csc_id', 6)->nullable();
            $table->timestamp('csc_configurado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_fiscal_settings');
    }
};
