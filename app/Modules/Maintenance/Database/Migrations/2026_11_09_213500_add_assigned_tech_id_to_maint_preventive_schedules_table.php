<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_preventive_schedules', function (Blueprint $table) {
            $table->foreignId('assigned_tech_id')
                ->nullable()
                ->after('asset_item_id')
                ->constrained('auth_users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('maint_preventive_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_tech_id');
        });
    }
};

