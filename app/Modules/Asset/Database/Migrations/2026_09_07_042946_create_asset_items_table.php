<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('org_departments')->nullOnDelete();
            $table->foreignId('asset_category_id')->constrained('asset_categories')->cascadeOnDelete();

            $table->string('name');
            $table->string('manufacturer')->nullable(); // 🟢 Approved
            $table->string('model_number')->nullable();
            $table->string('serial_number')->unique();
            $table->string('qr_code_uid')->unique();
            
            $table->enum('status', ['Operating', 'Breakdown', 'In-Maintenance'])->default('Operating');
            $table->enum('criticality_level', ['High', 'Medium', 'Low'])->default('Medium'); // 🟢 Approved
            
            $table->date('installation_date')->nullable();
            $table->decimal('purchase_cost', 12, 2)->nullable();
            $table->string('image_path')->nullable(); // 🟢 Approved
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_items');
    }
};