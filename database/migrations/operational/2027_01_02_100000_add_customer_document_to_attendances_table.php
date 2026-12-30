<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendances')) {
            return;
        }

        Schema::table('attendances', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendances', 'customer_document')) {
                $table->string('customer_document', 14)->nullable()->after('customer_identifier');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('attendances')) {
            return;
        }

        $existe = Schema::hasColumn('attendances', 'customer_document');

        if ($existe) {
            Schema::table('attendances', function (Blueprint $table): void {
                $table->dropColumn('customer_document');
            });
        }
    }
};
