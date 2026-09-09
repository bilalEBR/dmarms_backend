<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_repair_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('work_order_id')->constrained('maint_work_orders')->cascadeOnDelete();
            $table->foreignId('technician_user_id')->constrained('auth_users')->cascadeOnDelete();

            $table->string('repair_action_summary'); // e.g. Replaced Hydraulic O-Ring Seal
            $table->text('repair_secret_notes'); // Detailed troubleshooting knowledge preservation
            $table->decimal('labor_hours', 5, 2)->default(1.00);
            $table->string('photo_path')->nullable(); // Photo of completed fix

            // 🟢 DUAL-GATE VALIDATION STATUS
            $table->boolean('technical_manager_approved')->default(false); // Gate 2 (Technical Quality)
            $table->boolean('operator_verified')->default(false);          // Gate 1 (Production Status)

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_repair_logs');
    }
};