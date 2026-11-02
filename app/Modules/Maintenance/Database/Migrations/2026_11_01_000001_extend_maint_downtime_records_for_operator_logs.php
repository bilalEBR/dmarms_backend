<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_downtime_records', function (Blueprint $table) {
            // Who registered the downtime. Work-order downtime rows keep this
            // null because the reporter is already on the work order.
            $table->foreignId('reported_by_user_id')
                ->nullable()
                ->after('work_order_id')
                ->constrained('auth_users')
                ->nullOnDelete();

            // Operator-facing downtime reasons. Breakdown and planned
            // maintenance keep their dedicated flows and enum values.
            $table->enum('downtime_category', [
                'Breakdown_Unplanned',
                'Utility_Outage',
                'Planned_Maintenance',
                'Operational_Delay',
                'Production_Issue_Startup',
                'Quality_Issue',
                'Autonomous_Proactive_Issue',
            ])->default('Breakdown_Unplanned')->change();
        });

        Schema::table('maint_downtime_records', function (Blueprint $table) {
            // Matches the tenant/plant global scope plus overlap lookups.
            $table->index(
                ['tenant_id', 'plant_id', 'asset_item_id', 'started_at'],
                'maint_downtime_scope_asset_time_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->dropIndex('maint_downtime_scope_asset_time_index');
        });

        // Fold operator-only reasons back into the legacy category so the
        // narrower enum can be restored without truncating rows.
        DB::table('maint_downtime_records')
            ->whereIn('downtime_category', [
                'Production_Issue_Startup',
                'Quality_Issue',
                'Autonomous_Proactive_Issue',
            ])
            ->update(['downtime_category' => 'Operational_Delay']);

        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->enum('downtime_category', [
                'Breakdown_Unplanned',
                'Utility_Outage',
                'Planned_Maintenance',
                'Operational_Delay',
            ])->default('Breakdown_Unplanned')->change();

            $table->dropConstrainedForeignId('reported_by_user_id');
        });
    }
};
