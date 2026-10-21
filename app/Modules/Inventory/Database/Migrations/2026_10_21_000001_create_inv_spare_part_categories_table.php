<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_spare_part_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('org_tenants')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('org_plants')->cascadeOnDelete();
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'plant_id', 'name']);
        });

        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->foreignId('spare_part_category_id')
                ->nullable()
                ->after('part_number')
                ->constrained('inv_spare_part_categories')
                ->restrictOnDelete();
        });

        $now = now();

        $legacyCategories = DB::table('inv_spare_parts')
            ->select('tenant_id', 'plant_id', 'category')
            ->distinct()
            ->get();

        foreach ($legacyCategories as $legacy) {
            $name = trim((string) $legacy->category) ?: 'General';

            $categoryId = DB::table('inv_spare_part_categories')->insertGetId([
                'tenant_id' => $legacy->tenant_id,
                'plant_id' => $legacy->plant_id,
                'name' => $name,
                'description' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('inv_spare_parts')
                ->where('tenant_id', $legacy->tenant_id)
                ->where('plant_id', $legacy->plant_id)
                ->where('category', $legacy->category)
                ->update(['spare_part_category_id' => $categoryId]);
        }

        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->unsignedBigInteger('spare_part_category_id')->nullable(false)->change();
        });

        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }

    public function down(): void
    {
        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->string('category')->default('General')->after('part_number');
        });

        $categories = DB::table('inv_spare_part_categories')->get(['id', 'name']);

        foreach ($categories as $category) {
            DB::table('inv_spare_parts')
                ->where('spare_part_category_id', $category->id)
                ->update(['category' => $category->name]);
        }

        Schema::table('inv_spare_parts', function (Blueprint $table) {
            $table->dropForeign(['spare_part_category_id']);
            $table->dropColumn('spare_part_category_id');
        });

        Schema::dropIfExists('inv_spare_part_categories');
    }
};
