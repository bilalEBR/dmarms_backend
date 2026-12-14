<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('tenant_id')
                ->nullable()
                ->after('guard_name')
                ->constrained('org_tenants')
                ->cascadeOnDelete();
            $table->foreignId('plant_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('org_plants')
                ->cascadeOnDelete();
            $table->boolean('is_system')
                ->default(true)
                ->after('plant_id');
            $table->string('description', 255)
                ->nullable()
                ->after('is_system');

            $table->dropUnique('roles_name_guard_name_unique');
            $table->unique(
                ['tenant_id', 'plant_id', 'name', 'guard_name'],
                'roles_scope_name_guard_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique('roles_scope_name_guard_unique');
            $table->unique(['name', 'guard_name'], 'roles_name_guard_name_unique');
            $table->dropConstrainedForeignId('plant_id');
            $table->dropConstrainedForeignId('tenant_id');
            $table->dropColumn(['is_system', 'description']);
        });
    }
};

