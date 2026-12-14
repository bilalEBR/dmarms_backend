<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_plant_thresholds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->unique()->constrained('org_plants')->cascadeOnDelete();
            $table->decimal('baseline_hours', 8, 2)->default(24.00);
            $table->decimal('mtbf_healthy_hours', 8, 2)->default(16.00);
            $table->decimal('mtbf_moderate_hours', 8, 2)->default(6.00);
            $table->unsignedInteger('mttr_healthy_minutes')->default(60);
            $table->unsignedInteger('mttr_moderate_minutes')->default(180);
            $table->decimal('availability_healthy_percent', 5, 2)->default(95.00);
            $table->decimal('availability_moderate_percent', 5, 2)->default(85.00);
            $table->decimal('cost_healthy_etb', 14, 2)->default(5000.00);
            $table->decimal('cost_moderate_etb', 14, 2)->default(15000.00);
            $table->decimal('cost_watchlist_percent', 5, 2)->default(50.00);
            $table->decimal('cost_replace_percent', 5, 2)->default(70.00);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('auth_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_plant_thresholds');
    }
};
