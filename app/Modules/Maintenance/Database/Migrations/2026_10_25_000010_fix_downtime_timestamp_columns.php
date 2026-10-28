<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL gives the first TIMESTAMP column implicit ON UPDATE CURRENT_TIMESTAMP
        // behaviour when explicit_defaults_for_timestamp is disabled. That made
        // started_at jump every time a downtime row was closed. DATETIME avoids it.
        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->dateTime('started_at')->change();
            $table->dateTime('ended_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->timestamp('started_at')->change();
            $table->timestamp('ended_at')->nullable()->change();
        });
    }
};
