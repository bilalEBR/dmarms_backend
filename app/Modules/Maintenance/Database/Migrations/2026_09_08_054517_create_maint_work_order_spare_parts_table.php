<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_work_order_spare_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('work_order_id')->constrained('maint_work_orders')->cascadeOnDelete();
            $table->foreignId('repair_log_id')->nullable()
                ->constrained('maint_repair_logs')->nullOnDelete();
            $table->foreignId('spare_part_id')->constrained('inv_spare_parts')->cascadeOnDelete();

            $table->integer('quantity_used');
            $table->decimal('unit_cost', 10, 2);  // Cost at the exact time of repair
            $table->decimal('total_cost', 10, 2); // quantity_used * unit_cost

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_work_order_spare_parts');
    }
};
