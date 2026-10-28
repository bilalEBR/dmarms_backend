<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            // Manual/preventive work orders may not require downtime.
            $table->timestamp('downtime_start_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->timestamp('downtime_start_at')->useCurrent()->change();
        });
    }
};
