<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            // The workflow now needs more states than the original enum allowed.
            $table->string('status', 32)->default('Pending')->change();
            $table->string('source', 32)->default('Operator_Report')->after('status');
            $table->boolean('requires_downtime')->default(true)->after('source');

            $table->timestamp('assigned_at')->nullable()->after('assigned_tech_id');
            $table->foreignId('assigned_by')->nullable()->after('assigned_at')
                ->constrained('auth_users')->nullOnDelete();

            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('handover_at')->nullable();
            $table->text('handover_notes')->nullable();
            $table->timestamp('ready_for_verification_at')->nullable();

            $table->string('production_verification_status', 32)->default('Pending');
            $table->timestamp('production_verified_at')->nullable();
            $table->foreignId('production_verified_by')->nullable()
                ->constrained('auth_users')->nullOnDelete();
            $table->text('production_rejection_reason')->nullable();

            $table->timestamp('soft_closed_at')->nullable();
            $table->integer('mttr_minutes')->nullable();

            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('auth_users')->nullOnDelete();

            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();

            // No FK here because repair logs already point back to work orders.
            $table->unsignedBigInteger('selected_repair_log_id')->nullable()->index();

            $table->index('status');
            $table->index('production_verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('maint_work_orders', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['production_verification_status']);
            $table->dropColumn([
                'source',
                'requires_downtime',
                'assigned_at',
                'assigned_by',
                'accepted_at',
                'started_at',
                'handover_at',
                'handover_notes',
                'ready_for_verification_at',
                'production_verification_status',
                'production_verified_at',
                'production_verified_by',
                'production_rejection_reason',
                'soft_closed_at',
                'mttr_minutes',
                'closed_at',
                'closed_by',
                'reopened_at',
                'reopen_reason',
                'selected_repair_log_id',
            ]);

            $table->enum('status', ['Pending', 'In-Progress', 'Completed', 'Rejected'])
                ->default('Pending')->change();
        });
    }
};
