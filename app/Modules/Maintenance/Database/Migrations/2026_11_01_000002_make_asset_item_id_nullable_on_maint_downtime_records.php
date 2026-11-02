<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Manual downtime is production-wide (power, quality, startup...),
        // so it is not tied to a single asset. Work-order downtime keeps
        // its asset reference.
        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->foreignId('asset_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('maint_downtime_records')
            ->whereNull('asset_item_id')
            ->delete();

        Schema::table('maint_downtime_records', function (Blueprint $table) {
            $table->foreignId('asset_item_id')->nullable(false)->change();
        });
    }
};
