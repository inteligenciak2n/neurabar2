<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $colunas = [
        'chave_acesso',
        'numero',
        'protocolo',
        'codigo_status',
        'motivo_provedor',
        'autorizada_em',
        'cancelada_em',
        'documento_xml',
        'documento_pdf',
        'sincronizada_em',
        'proxima_sincronizacao_em',
        'tentativas_sync',
        'sincronizacao_expirada_em',
        'sincronizacao_erro_codigo',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('fiscal_notes')) {
            return;
        }

        Schema::table('fiscal_notes', function (Blueprint $table): void {
            if (! Schema::hasColumn('fiscal_notes', 'chave_acesso')) {
                $table->char('chave_acesso', 44)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'numero')) {
                $table->unsignedInteger('numero')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'protocolo')) {
                $table->string('protocolo', 40)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'codigo_status')) {
                $table->unsignedSmallInteger('codigo_status')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'motivo_provedor')) {
                $table->string('motivo_provedor', 500)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'autorizada_em')) {
                $table->timestamp('autorizada_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelada_em')) {
                $table->timestamp('cancelada_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'documento_xml')) {
                $table->boolean('documento_xml')->default(false);
            }

            if (! Schema::hasColumn('fiscal_notes', 'documento_pdf')) {
                $table->boolean('documento_pdf')->default(false);
            }

            if (! Schema::hasColumn('fiscal_notes', 'sincronizada_em')) {
                $table->timestamp('sincronizada_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'proxima_sincronizacao_em')) {
                $table->timestamp('proxima_sincronizacao_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'tentativas_sync')) {
                $table->unsignedSmallInteger('tentativas_sync')->default(0);
            }

            if (! Schema::hasColumn('fiscal_notes', 'sincronizacao_expirada_em')) {
                $table->timestamp('sincronizacao_expirada_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'sincronizacao_erro_codigo')) {
                $table->string('sincronizacao_erro_codigo', 60)->nullable();
            }
        });

        $this->criarIndice('fiscal_notes_venue_id_referencia_index', 'fiscal_notes', ['venue_id', 'referencia']);
        $this->criarIndice('fiscal_notes_estado_proxima_sincronizacao_em_index', 'fiscal_notes', ['estado', 'proxima_sincronizacao_em']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('fiscal_notes')) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS "fiscal_notes_venue_id_referencia_index"');
        DB::statement('DROP INDEX IF EXISTS "fiscal_notes_estado_proxima_sincronizacao_em_index"');

        $existentes = array_values(array_filter(
            $this->colunas,
            static fn (string $coluna): bool => Schema::hasColumn('fiscal_notes', $coluna),
        ));

        if ($existentes !== []) {
            Schema::table('fiscal_notes', function (Blueprint $table) use ($existentes): void {
                $table->dropColumn($existentes);
            });
        }
    }

    /**
     * @param  list<string>  $colunas
     */
    private function criarIndice(string $nome, string $tabela, array $colunas): void
    {
        $existe = DB::selectOne(
            "select 1 from pg_indexes where schemaname = 'public' and tablename = ? and indexname = ?",
            [$tabela, $nome],
        );

        if ($existe !== null) {
            return;
        }

        Schema::table($tabela, function (Blueprint $table) use ($colunas): void {
            $table->index($colunas);
        });
    }
};
