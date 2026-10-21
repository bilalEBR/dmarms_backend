<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->dropUnique('inv_spare_parts_part_number_unique');
            $table->unique(['tenant_id', 'plant_id', 'part_number']);
        });
    }

    public function down(): void
    {
        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'plant_id', 'part_number']);
            $table->unique('part_number');
        });
    }
};
