<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_shift_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            
            $table->string('shift_name'); // e.g., Morning Shift, Night Crew
            $table->time('start_time');   // e.g., 08:00:00
            $table->time('end_time');     // e.g., 16:00:00
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['plant_id', 'shift_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_shift_templates');
    }
};