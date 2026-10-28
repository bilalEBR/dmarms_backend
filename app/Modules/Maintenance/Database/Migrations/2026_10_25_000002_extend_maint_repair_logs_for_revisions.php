<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_repair_logs', function (Blueprint $table) {
            $table->unsignedInteger('revision_number')->default(1)->after('work_order_id');
            $table->string('technical_review_status', 32)->default('Pending')->after('operator_verified');
            $table->foreignId('technical_reviewed_by')->nullable()
                ->constrained('auth_users')->nullOnDelete();
            $table->timestamp('technical_reviewed_at')->nullable();
            $table->text('technical_rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->foreignId('superseded_by')->nullable()
                ->constrained('auth_users')->nullOnDelete();

            $table->unique(['work_order_id', 'revision_number']);
            $table->index('technical_review_status');
            $table->index('superseded_at');
        });
    }

    public function down(): void
    {
        Schema::table('maint_repair_logs', function (Blueprint $table) {
            $table->dropUnique(['work_order_id', 'revision_number']);
            $table->dropIndex(['technical_review_status']);
            $table->dropIndex(['superseded_at']);
            $table->dropColumn([
                'revision_number',
                'technical_review_status',
                'technical_reviewed_by',
                'technical_reviewed_at',
                'technical_rejection_reason',
                'submitted_at',
                'superseded_at',
                'superseded_by',
            ]);
        });
    }
};
