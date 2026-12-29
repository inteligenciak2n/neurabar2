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
        'cancelamento_estado',
        'cancelamento_tentativa',
        'cancelamento_chave_idempotencia',
        'cancelamento_justificativa',
        'cancelamento_solicitada_por',
        'cancelamento_solicitada_em',
        'cancelamento_motivo_codigo',
        'cancelamento_motivo_detalhe',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('fiscal_notes')) {
            return;
        }

        Schema::table('fiscal_notes', function (Blueprint $table): void {
            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_estado')) {
                $table->string('cancelamento_estado', 16)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_tentativa')) {
                $table->unsignedSmallInteger('cancelamento_tentativa')->default(0);
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_chave_idempotencia')) {
                $table->string('cancelamento_chave_idempotencia', 128)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_justificativa')) {
                $table->string('cancelamento_justificativa', 255)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_solicitada_por')) {
                $table->uuid('cancelamento_solicitada_por')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_solicitada_em')) {
                $table->timestamp('cancelamento_solicitada_em')->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_motivo_codigo')) {
                $table->string('cancelamento_motivo_codigo', 60)->nullable();
            }

            if (! Schema::hasColumn('fiscal_notes', 'cancelamento_motivo_detalhe')) {
                $table->string('cancelamento_motivo_detalhe', 500)->nullable();
            }
        });

        $this->criarIndice(
            'fiscal_notes_cancelamento_estado_proxima_sincronizacao_em_index',
            'fiscal_notes',
            ['cancelamento_estado', 'proxima_sincronizacao_em'],
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('fiscal_notes')) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS "fiscal_notes_cancelamento_estado_proxima_sincronizacao_em_index"');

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
