<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_work_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('org_departments')->nullOnDelete();
            $table->foreignId('asset_item_id')->constrained('asset_items')->cascadeOnDelete();
            $table->foreignId('fault_category_id')->nullable()->constrained('maint_fault_categories')->nullOnDelete();

            $table->foreignId('reported_by_user_id')->constrained('auth_users')->cascadeOnDelete();
            $table->foreignId('assigned_tech_id')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->string('work_order_number')->unique(); // e.g. WO-202609-001
            $table->enum('type', ['Corrective_Breakdown', 'Preventive_Scheduled'])->default('Corrective_Breakdown');
            $table->enum('priority', ['Critical', 'High', 'Medium', 'Low'])->default('Medium');
            $table->enum('status', ['Pending', 'In-Progress', 'Completed', 'Rejected'])->default('Pending');

            $table->text('issue_description');
            $table->timestamp('downtime_start_at')->useCurrent();
            $table->timestamp('downtime_end_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_work_orders');
    }
};