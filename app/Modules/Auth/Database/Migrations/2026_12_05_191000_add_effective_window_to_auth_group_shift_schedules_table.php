<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auth_group_shift_schedules', function (Blueprint $table): void {
            // Ensure FK on shift_group_id keeps a supporting index before dropping the unique index.
            $table->index(['shift_group_id', 'schedule_date'], 'idx_group_sched_group_date');
            $table->dropUnique(['shift_group_id', 'schedule_date']);

            $table->dateTime('effective_from')->nullable()->after('is_rest_day');
            $table->dateTime('effective_to')->nullable()->after('effective_from');
            $table->index(['plant_id', 'schedule_date', 'effective_to'], 'idx_group_sched_active');
        });
    }

    public function down(): void
    {
        Schema::table('auth_group_shift_schedules', function (Blueprint $table): void {
            $table->dropIndex('idx_group_sched_active');
            $table->dropColumn(['effective_from', 'effective_to']);
            $table->unique(['shift_group_id', 'schedule_date']);
            $table->dropIndex('idx_group_sched_group_date');
        });
    }
};

