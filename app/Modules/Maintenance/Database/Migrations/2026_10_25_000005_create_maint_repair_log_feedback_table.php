<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_repair_log_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_log_id')->constrained('maint_repair_logs')->cascadeOnDelete();
            $table->foreignId('step_id')->nullable()
                ->constrained('maint_repair_log_steps')->nullOnDelete();
            $table->foreignId('author_id')->nullable()
                ->constrained('auth_users')->nullOnDelete();
            $table->text('message');
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->index(['repair_log_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maint_repair_log_feedback');
    }
};
