<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_user_shift_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('auth_users')->cascadeOnDelete();
            $table->foreignId('shift_template_id')->nullable()->constrained('auth_shift_templates')->cascadeOnDelete();
            $table->boolean('is_rest_day')->default(false);
            
            $table->date('work_date');
            $table->timestamps();

            // Prevent double-booking a worker on the same work date
            $table->unique(['user_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_user_shift_schedules');
    }
};