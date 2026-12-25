<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_tenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained('org_cities')->cascadeOnDelete();
            $table->string('company_name');
            $table->string('industry_type');
            $table->string('logo_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_tenants');
    }
};