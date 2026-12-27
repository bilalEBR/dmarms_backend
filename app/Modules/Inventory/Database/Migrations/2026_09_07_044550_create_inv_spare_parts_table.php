<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_spare_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('spare_part_category_id')
                ->constrained('inv_spare_part_categories')
                ->restrictOnDelete();

            $table->string('part_name');
            $table->integer('stock_quantity')->default(0);
            $table->integer('minimum_stock_level')->default(5);
            $table->decimal('unit_cost', 10, 2)->default(0.00);

            $table->boolean('is_imported')->default(true);
            $table->integer('lead_time_months')->default(6);

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_spare_parts');
    }
};
