<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_shift_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            
            $table->string('name');
            $table->string('code', 50)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 30)->default('#3b82f6');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['plant_id', 'name']);
        });

        Schema::table('auth_users', function (Blueprint $table) {
            $table->foreignId('shift_group_id')->nullable()->after('default_shift_template_id')->constrained('auth_shift_groups')->nullOnDelete();
        });

        Schema::create('auth_group_shift_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('shift_group_id')->constrained('auth_shift_groups')->cascadeOnDelete();
            $table->foreignId('shift_template_id')->nullable()->constrained('auth_shift_templates')->nullOnDelete();
            
            $table->date('schedule_date');
            $table->boolean('is_rest_day')->default(false);
            $table->timestamps();

            $table->unique(['shift_group_id', 'schedule_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_group_shift_schedules');

        Schema::table('auth_users', function (Blueprint $table) {
            $table->dropForeign(['shift_group_id']);
            $table->dropColumn('shift_group_id');
        });

        Schema::dropIfExists('auth_shift_groups');
    }
};
