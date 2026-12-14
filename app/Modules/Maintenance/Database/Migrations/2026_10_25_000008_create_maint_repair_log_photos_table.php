<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maint_repair_log_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_log_id')->constrained('maint_repair_logs')->cascadeOnDelete();
            $table->string('photo_path');
            $table->string('caption')->nullable();
            $table->timestamps();
        });

        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->text('cancellation_reason')->nullable()->after('reopen_reason');
        });
    }

    public function down(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->dropColumn('cancellation_reason');
        });

        Schema::dropIfExists('maint_repair_log_photos');
    }
};
