<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('max_plants')->nullable();
            $table->unsignedInteger('max_staff_per_plant')->nullable();
            $table->unsignedInteger('max_roles_per_plant')->nullable();
            $table->unsignedInteger('max_assets_per_plant')->nullable();
            $table->unsignedInteger('max_spare_parts_per_plant')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('auth_users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('org_tenant_subscriptions', function (Blueprint $table) {
            $table->foreignId('subscription_plan_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('org_subscription_plans')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('org_tenant_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_plan_id');
        });

        Schema::dropIfExists('org_subscription_plans');
    }
};

