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

        if (! $schema->hasTable('notaflows_transferencias')) {
            return;
        }

        $schema->table('notaflows_transferencias', function (Blueprint $table) use ($schema): void {
            if (! $schema->hasColumn('notaflows_transferencias', 'webhook_habilitado')) {
                $table->boolean('webhook_habilitado')->default(false);
            }

            if (! $schema->hasColumn('notaflows_transferencias', 'webhook_segredo')) {
                $table->text('webhook_segredo')->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('saas');

        if (! $schema->hasTable('notaflows_transferencias')) {
            return;
        }

        $existentes = array_values(array_filter(
            ['webhook_habilitado', 'webhook_segredo'],
            static fn (string $coluna): bool => $schema->hasColumn('notaflows_transferencias', $coluna),
        ));

        if ($existentes !== []) {
            $schema->table('notaflows_transferencias', function (Blueprint $table) use ($existentes): void {
                $table->dropColumn($existentes);
            });
        }
    }
};
