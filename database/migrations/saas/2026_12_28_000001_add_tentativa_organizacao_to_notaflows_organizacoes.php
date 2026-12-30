<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'saas';

    public function up(): void
    {
        Schema::connection('saas')->table('notaflows_organizacoes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('tentativa_organizacao')->default(1)->after('tentativa_credencial');
        });
    }

    public function down(): void
    {
        Schema::connection('saas')->table('notaflows_organizacoes', function (Blueprint $table): void {
            $table->dropColumn('tentativa_organizacao');
        });
    }
};
