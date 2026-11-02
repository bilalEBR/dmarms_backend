<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_downtime_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();

            // Manual downtime is production-wide and has no single asset.
            $table->foreignId('asset_item_id')->nullable()->constrained('asset_items')->cascadeOnDelete();

            // Work order is nullable because a power outage has no work order!
            $table->foreignId('work_order_id')->nullable()->constrained('maint_work_orders')->nullOnDelete();

            // Who registered the downtime. Work-order downtime rows keep this
            // null because the reporter is already on the work order.
            $table->foreignId('reported_by_user_id')->nullable()
                ->constrained('auth_users')->nullOnDelete();

            // 🟢 DOWNTIME CATEGORIZATION ATTRIBUTES
            $table->enum('downtime_category', [
                'Breakdown_Unplanned',   // 📊 Used by Analytics for MTBF & MTTR!
                'Utility_Outage',        // Power grid blackout, water/gas shortage
                'Planned_Maintenance',   // Scheduled PM servicing
                'Operational_Delay',     // Raw material delay, shift changeover
                'Production_Issue_Startup',
                'Quality_Issue',
                'Autonomous_Proactive_Issue',
            ])->default('Breakdown_Unplanned');

            $table->string('utility_type')->nullable();            // Power_Outage, Water_Shortage, etc.
            $table->boolean('is_unplanned_failure')->default(true); // Index flag for MTBF/MTTR calculations

            // DATETIME avoids MySQL's implicit ON UPDATE CURRENT_TIMESTAMP
            // behaviour on the first TIMESTAMP column.
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->integer('total_downtime_minutes')->nullable();
            $table->text('root_cause_notes')->nullable();

            $table->timestamps();

            // Matches the tenant/plant global scope plus overlap lookups.
            $table->index(
                ['tenant_id', 'plant_id', 'asset_item_id', 'started_at'],
                'maint_downtime_scope_asset_time_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_downtime_records');
    }
};
