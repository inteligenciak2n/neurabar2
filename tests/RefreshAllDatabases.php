<?php

namespace Tests;

use App\Console\Commands\DbMigrateAll;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Substituto para o RefreshDatabase do Laravel em ambientes multi-banco.
 *
 * Usa o RefreshDatabase como base (para ser detectado pelo setUpTraits()),
 * sobrescreve migrateDatabases() para migrar todos os bancos e estende
 * connectionsToTransact() para envolver em transação TODAS as conexões
 * (saas + bancos operacionais).
 *
 * TODO teste de Feature que toca banco DEVE usar este trait. O
 * RefreshDatabase nativo do Laravel:
 *   - roda `migrate:fresh` no caminho padrão (que aqui não tem migrations:
 *     elas ficam em database/migrations/saas, .../support e .../operational);
 *   - só transaciona a conexão padrão, então escritas nos bancos
 *     operacionais (operation_default_*) são commitadas e vazam para os
 *     testes seguintes, poluindo asserções de contagem (ex.: MRR,
 *     assertDatabaseCount).
 *
 * Testes que não tocam banco (ex.: circuit breaker com Http::fake,
 * controller de traduções com diretório temporário) podem seguir sem trait.
 *
 * ATENÇÃO: não rode a suíte em paralelo (duas execuções simultâneas) contra
 * os mesmos bancos de teste. Cada processo roda db:migrate-all --fresh uma
 * vez no início; o DROP/re-migração de um processo derruba as tabelas do
 * outro no meio da execução, gerando falhas transitórias (ex.: coluna
 * "preferred_phone_hand" inexistente).
 */
trait RefreshAllDatabases
{
    use RefreshDatabase {
        RefreshDatabase::migrateDatabases as laravelMigrateDatabases;
    }

    protected function migrateDatabases()
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->registerCommand(
            $this->app->make(DbMigrateAll::class)
        );

        $this->artisan('db:migrate-all', ['--fresh' => true, '--force' => true]);
    }

    protected function connectionsToTransact(): array
    {
        return ['saas', 'operation_default_1', 'operation_default_2'];
    }
}
