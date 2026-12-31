<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('telegram_groups')) {
            Schema::create('telegram_groups', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('bot_id');
                $table->string('chat_id', 32);
                $table->string('title')->default('');
                $table->string('status', 24)->default('active');
                $table->string('bound_by_telegram_user_id', 32);
                $table->dateTime('bound_at');
                $table->unique(['tenant_id', 'chat_id'], 'uq_tenant_group');
                $table->foreign('tenant_id')->references('id')->on('tenants');
                $table->foreign('bot_id')->references('id')->on('telegram_bots');
            });
        }

        if (!Schema::hasTable('user_wallets')) {
            Schema::create('user_wallets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('chat_id', 32);
                $table->string('telegram_user_id', 32);
                $table->decimal('available', 20, 4)->default(0);
                $table->decimal('frozen', 20, 4)->default(0);
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
                $table->unique(['tenant_id', 'chat_id', 'telegram_user_id'], 'uq_wallet');
                $table->foreign('tenant_id')->references('id')->on('tenants');
            });
        }

        if (!Schema::hasTable('red_packets')) {
            Schema::create('red_packets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('chat_id', 32);
                $table->string('owner_telegram_user_id', 32);
                $table->decimal('total_amount', 20, 4);
                $table->decimal('remaining_amount', 20, 4);
                $table->unsignedInteger('total_count');
                $table->unsignedInteger('remaining_count');
                $table->string('status', 24);
                $table->string('idempotency_key', 160)->nullable();
                $table->dateTime('expires_at');
                $table->string('next_round_candidate_telegram_user_id', 32)->nullable();
                $table->decimal('next_round_candidate_amount', 20, 4)->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at')->nullable();
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_packet_idempotency');
                $table->index(['tenant_id', 'chat_id', 'status'], 'idx_packet_chat_status');
                $table->foreign('tenant_id')->references('id')->on('tenants');
            });
        }

        if (!Schema::hasTable('red_packet_claims')) {
            Schema::create('red_packet_claims', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('red_packet_id');
                $table->unsignedBigInteger('tenant_id');
                $table->string('telegram_user_id', 32);
                $table->decimal('amount', 20, 4);
                $table->dateTime('claimed_at');
                $table->unique(['red_packet_id', 'telegram_user_id'], 'uq_packet_user');
                $table->foreign('red_packet_id')->references('id')->on('red_packets');
                $table->foreign('tenant_id')->references('id')->on('tenants');
            });
        }

        if (!Schema::hasTable('ledger_entries')) {
            Schema::create('ledger_entries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('wallet_id');
                $table->string('entry_type', 48);
                $table->decimal('available_delta', 20, 4);
                $table->decimal('frozen_delta', 20, 4);
                $table->string('reference_type', 32);
                $table->unsignedBigInteger('reference_id');
                $table->string('idempotency_key', 160);
                $table->dateTime('created_at');
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_ledger_idempotency');
                $table->index(['wallet_id', 'created_at'], 'idx_ledger_wallet');
                $table->foreign('wallet_id')->references('id')->on('user_wallets');
                $table->foreign('tenant_id')->references('id')->on('tenants');
            });
        }

        if (!Schema::hasTable('telegram_updates')) {
            Schema::create('telegram_updates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('bot_id');
                $table->unsignedBigInteger('update_id');
                $table->string('status', 24)->default('received');
                $table->unsignedInteger('attempts')->default(0);
                $table->dateTime('processed_at')->nullable();
                $table->string('last_error', 1000)->nullable();
                $table->dateTime('received_at');
                $table->dateTime('updated_at');
                $table->unique(['bot_id', 'update_id'], 'uq_bot_update');
                $table->foreign('bot_id')->references('id')->on('telegram_bots');
            });
        }

        if (!Schema::hasTable('telegram_outbox')) {
            Schema::create('telegram_outbox', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('bot_id');
                $table->string('idempotency_key', 160);
                $table->string('method', 40);
                $table->json('payload');
                $table->string('status', 24)->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->dateTime('available_at');
                $table->dateTime('sent_at')->nullable();
                $table->string('last_error', 1000)->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
                $table->unique(['bot_id', 'idempotency_key'], 'uq_outbox_idempotency');
                $table->index(['status', 'available_at', 'id'], 'idx_outbox_pending');
                $table->foreign('bot_id')->references('id')->on('telegram_bots');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_outbox');
        Schema::dropIfExists('telegram_updates');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('red_packet_claims');
        Schema::dropIfExists('red_packets');
        Schema::dropIfExists('user_wallets');
        Schema::dropIfExists('telegram_groups');
    }
};
