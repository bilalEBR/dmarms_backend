<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_plants') && ! Schema::hasColumn('org_plants', 'deleted_at')) {
            Schema::table('org_plants', function (Blueprint $table): void {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('org_plants') && Schema::hasColumn('org_plants', 'deleted_at')) {
            Schema::table('org_plants', function (Blueprint $table): void {
                $table->dropSoftDeletes();
            });
        }
    }
};

