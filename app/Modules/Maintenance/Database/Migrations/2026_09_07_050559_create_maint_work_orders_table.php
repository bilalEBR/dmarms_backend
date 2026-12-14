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
            $table->timestamp('assigned_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->string('work_order_number')->unique(); // e.g. WO-202609-001
            $table->enum('type', ['Corrective_Breakdown', 'Preventive_Scheduled'])->default('Corrective_Breakdown');
            $table->enum('priority', ['Critical', 'High', 'Medium', 'Low'])->default('Medium');

            // The workflow needs more states than a plain enum could hold.
            $table->string('status', 32)->default('Pending');
            $table->string('source', 32)->default('Operator_Report');
            $table->boolean('requires_downtime')->default(true);

            $table->text('issue_description');
            // Manual/preventive work orders may not require downtime.
            $table->timestamp('downtime_start_at')->nullable();
            $table->timestamp('downtime_end_at')->nullable();

            $table->timestamps();

            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('handover_at')->nullable();
            $table->text('handover_notes')->nullable();
            $table->timestamp('ready_for_verification_at')->nullable();

            $table->string('production_verification_status', 32)->default('Pending');
            $table->timestamp('production_verified_at')->nullable();
            $table->foreignId('production_verified_by')->nullable()
                ->constrained('auth_users')->nullOnDelete();
            $table->text('production_rejection_reason')->nullable();

            $table->timestamp('soft_closed_at')->nullable();
            $table->integer('mttr_minutes')->nullable();

            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();

            // No FK here because repair logs already point back to work orders.
            $table->unsignedBigInteger('selected_repair_log_id')->nullable()->index();

            $table->index('status');
            $table->index('production_verification_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_work_orders');
    }
};
