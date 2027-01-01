<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_device_tokens')) {
            Schema::create('user_device_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('auth_users')->cascadeOnDelete();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('plant_id')->nullable()->index();
                $table->string('token', 512)->unique();
                $table->string('platform', 20)->default('web');
                $table->string('device_label', 120)->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'platform']);
            });
        }

        if (! Schema::hasTable('user_notifications')) {
            Schema::create('user_notifications', function (Blueprint $table) {
                $table->id();
                $table->string('event_id', 64);
                $table->foreignId('user_id')->constrained('auth_users')->cascadeOnDelete();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('plant_id')->nullable()->index();
                $table->unsignedBigInteger('work_order_id')->nullable()->index();
                $table->string('category', 32)->default('system');
                $table->string('action', 64)->nullable();
                $table->string('title', 180);
                $table->text('message');
                $table->string('reference', 80)->nullable();
                $table->string('status', 64)->nullable();
                $table->string('href', 255)->nullable();
                $table->timestamp('read_at')->nullable()->index();
                $table->timestamps();

                // Guarantees DB-level deduplication per user for every unique event_id.
                $table->unique(['event_id', 'user_id']);
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('user_device_tokens');
    }
};

