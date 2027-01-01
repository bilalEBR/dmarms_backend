<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_subscription_plans', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('org_subscription_plans', function (Blueprint $table) {
            $table->dropColumn('price');
        });
    }
};

