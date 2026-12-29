<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'saas';

    /**
     * @var list<string>
     */
    private array $colunas = [
        'webhook_referencia',
        'webhook_segredo',
        'webhook_estado',
        'webhook_tentativa',
        'webhook_registrado_em',
        'webhook_verificado_em',
        'webhook_ultima_entrega_em',
        'webhook_ultimo_erro_codigo',
        'proxima_sincronizacao_em',
    ];

    public function up(): void
    {
        $schema = Schema::connection('saas');

        if (! $schema->hasTable('notaflows_organizacoes')) {
            return;
        }

        $schema->table('notaflows_organizacoes', function (Blueprint $table) use ($schema): void {
            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_referencia')) {
                $table->uuid('webhook_referencia')->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_segredo')) {
                $table->text('webhook_segredo')->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_estado')) {
                $table->string('webhook_estado', 24)->default('ausente');
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_tentativa')) {
                $table->unsignedSmallInteger('webhook_tentativa')->default(1);
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_registrado_em')) {
                $table->timestamp('webhook_registrado_em')->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_verificado_em')) {
                $table->timestamp('webhook_verificado_em')->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_ultima_entrega_em')) {
                $table->timestamp('webhook_ultima_entrega_em')->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'webhook_ultimo_erro_codigo')) {
                $table->string('webhook_ultimo_erro_codigo', 64)->nullable();
            }

            if (! $schema->hasColumn('notaflows_organizacoes', 'proxima_sincronizacao_em')) {
                $table->timestamp('proxima_sincronizacao_em')->nullable();
            }
        });

        $this->criarIndice('notaflows_organizacoes_webhook_estado_index', 'notaflows_organizacoes', 'webhook_estado');
        $this->criarIndice('notaflows_organizacoes_proxima_sincronizacao_em_index', 'notaflows_organizacoes', 'proxima_sincronizacao_em');
    }

    public function down(): void
    {
        $schema = Schema::connection('saas');

        if (! $schema->hasTable('notaflows_organizacoes')) {
            return;
        }

        $this->removerIndice('notaflows_organizacoes_webhook_estado_index');
        $this->removerIndice('notaflows_organizacoes_proxima_sincronizacao_em_index');

        $existentes = array_values(array_filter(
            $this->colunas,
            static fn (string $coluna): bool => $schema->hasColumn('notaflows_organizacoes', $coluna),
        ));

        if ($existentes !== []) {
            $schema->table('notaflows_organizacoes', function (Blueprint $table) use ($existentes): void {
                $table->dropColumn($existentes);
            });
        }
    }

    private function criarIndice(string $nome, string $tabela, string $coluna): void
    {
        $existe = DB::connection('saas')->selectOne(
            "select 1 from pg_indexes where schemaname = 'public' and tablename = ? and indexname = ?",
            [$tabela, $nome],
        );

        if ($existe !== null) {
            return;
        }

        if (! Schema::connection('saas')->hasColumn($tabela, $coluna)) {
            return;
        }

        Schema::connection('saas')->table($tabela, function (Blueprint $table) use ($coluna): void {
            $table->index($coluna);
        });
    }

    private function removerIndice(string $nome): void
    {
        DB::connection('saas')->statement('DROP INDEX IF EXISTS "'.$nome.'"');
    }
};
