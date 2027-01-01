<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_preventive_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('asset_item_id')->constrained('asset_items')->cascadeOnDelete();
            $table->foreignId('assigned_tech_id')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->string('title'); // e.g. Monthly Hydraulic Oil Filter Replacement
            $table->enum('frequency_type', ['Calendar_Days', 'Runtime_Hours'])->default('Calendar_Days');
            $table->integer('frequency_interval')->default(30); // Every 30 days or 500 hours

            $table->date('last_performed_at')->nullable();
            $table->date('next_due_date');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_preventive_schedules');
    }
};
