<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->json('shift_handoffs')->nullable()->after('handover_notes');
        });
    }

    public function down(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->dropColumn('shift_handoffs');
        });
    }
};

