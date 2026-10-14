<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->foreignId('spare_part_id')->constrained('inv_spare_parts')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('auth_users')->cascadeOnDelete();

            $table->integer('requested_quantity');
            // Forex Procurement Status Tracking
            $table->enum('status', [
                'Pending', 
                'Approved', 
                'Bank_Forex_Processing', 
                'Import_In_Transit', 
                'Completed', 
                'Rejected'
            ])->default('Pending');
            
            $table->date('bank_permit_date')->nullable();
            $table->date('expected_arrival_date')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_purchase_requests');
    }
};