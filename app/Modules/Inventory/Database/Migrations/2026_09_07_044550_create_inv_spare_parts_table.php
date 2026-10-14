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

            $table->string('part_name'); // e.g., Hydraulic Pump O-Ring Seal 50mm
            $table->string('part_number')->unique(); // e.g., SP-HYD-9901
            $table->string('category')->default('General'); // Mechanical, Electrical, Hydraulic, Pneumatic
            
            $table->integer('stock_quantity')->default(0);
            $table->integer('minimum_stock_level')->default(5); // Reorder threshold
            $table->decimal('unit_cost', 10, 2)->default(0.00);

            // 🟢 FOREX-AWARE PROCUREMENT ATTRIBUTES
            $table->boolean('is_imported')->default(true);
            $table->integer('lead_time_months')->default(6); // Default 6-month buffer for Forex & import

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_spare_parts');
    }
};