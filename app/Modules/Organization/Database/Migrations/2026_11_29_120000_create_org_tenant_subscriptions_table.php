<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_tenant_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('org_tenants')->cascadeOnDelete();
            $table->string('plan_name', 80)->default('Custom');
            $table->string('status', 32)->default('active');
            $table->unsignedInteger('max_plants')->nullable();
            $table->unsignedInteger('max_staff_per_plant')->nullable();
            $table->unsignedInteger('max_roles_per_plant')->nullable();
            $table->unsignedInteger('max_assets_per_plant')->nullable();
            $table->unsignedInteger('max_spare_parts_per_plant')->nullable();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('auth_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_tenant_subscriptions');
    }
};

