<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_red_packet_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('chat_id', 32);
            $table->string('telegram_user_id', 32);
            $table->string('status', 24)->default('active');
            $table->decimal('single_packet_limit', 20, 4);
            $table->decimal('daily_budget', 20, 4);
            $table->decimal('total_budget', 20, 4);
            $table->decimal('daily_spent', 20, 4)->default(0);
            $table->decimal('total_spent', 20, 4)->default(0);
            $table->date('daily_spent_date');
            $table->string('timezone', 64)->default('UTC');
            $table->dateTime('authorized_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'chat_id', 'telegram_user_id'], 'uq_auto_packet_auth');
        });

        Schema::create('auto_red_packet_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('telegram_groups')->cascadeOnDelete();
            $table->foreignId('bot_id')->constrained('telegram_bots')->cascadeOnDelete();
            $table->string('chat_id', 32);
            $table->string('owner_telegram_user_id', 32);
            $table->decimal('amount', 20, 4);
            $table->unsignedInteger('total_count');
            $table->unsignedInteger('interval_minutes');
            $table->string('timezone', 64)->default('UTC');
            $table->dateTime('next_run_at');
            $table->dateTime('expires_at');
            $table->string('status', 24)->default('active');
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();
            $table->index(['status', 'next_run_at'], 'idx_auto_schedule_due');
            $table->index(['tenant_id', 'chat_id', 'owner_telegram_user_id'], 'idx_auto_schedule_owner');
        });

        Schema::create('auto_red_packet_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('schedule_id')->constrained('auto_red_packet_schedules')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('idempotency_key', 160);
            $table->unsignedBigInteger('packet_id')->nullable();
            $table->decimal('amount', 20, 4);
            $table->unsignedInteger('total_count');
            $table->string('status', 24);
            $table->string('error', 1000)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('finished_at')->nullable();
            $table->unique(['schedule_id', 'idempotency_key'], 'uq_auto_run_idempotency');
            $table->foreign('packet_id')->references('id')->on('red_packets')->nullOnDelete();
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_red_packet_runs');
        Schema::dropIfExists('auto_red_packet_schedules');
        Schema::dropIfExists('auto_red_packet_authorizations');
    }
};
