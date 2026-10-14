<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_stock_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('spare_part_id')->constrained('inv_spare_parts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->enum('transaction_type', ['Stock-In', 'Stock-Out', 'Adjustment']);
            $table->integer('quantity');
            $table->string('reference_note')->nullable(); // e.g., "Consumed in Work Order #104" or "PO-8812"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_stock_transactions');
    }
};