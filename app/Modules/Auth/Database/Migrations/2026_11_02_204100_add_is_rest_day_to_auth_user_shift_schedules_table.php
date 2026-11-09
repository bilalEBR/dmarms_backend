<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auth_user_shift_schedules', function (Blueprint $table) {
            $table->foreignId('shift_template_id')->nullable()->change();
            $table->boolean('is_rest_day')->default(false)->after('shift_template_id');
        });
    }

    public function down(): void
    {
        Schema::table('auth_user_shift_schedules', function (Blueprint $table) {
            $table->dropColumn('is_rest_day');
            $table->foreignId('shift_template_id')->nullable(false)->change();
        });
    }
};
