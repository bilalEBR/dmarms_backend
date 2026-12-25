<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_users', function (Blueprint $table) {
            $table->id();
            // Organization Context (Nullable for Managers & Super Admins)
            $table->foreignId('tenant_id')->nullable()->constrained('org_tenants')->nullOnDelete();
            $table->foreignId('plant_id')->nullable()->constrained('org_plants')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('org_departments')->nullOnDelete();
            
            // Default Shift Fallback Context (Nullable for Managers)
            $table->foreignId('default_shift_template_id')->nullable()->constrained('auth_shift_templates')->nullOnDelete();

            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone_number')->nullable();
            $table->string('avatar_path')->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_users');
    }
};