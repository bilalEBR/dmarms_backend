<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_repair_log_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_log_id')->constrained('maint_repair_logs')->cascadeOnDelete();
            $table->unsignedInteger('step_number');
            $table->text('description');
            $table->timestamps();

            $table->unique(['repair_log_id', 'step_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_repair_log_steps');
    }
};
