<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('status', 24)->default('active');
            $table->timestamps();
        });

        Schema::create('service_plan_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('service_plans')->cascadeOnDelete();
            $table->string('meter_code', 80);
            $table->string('unit_name', 40);
            $table->decimal('unit_price', 20, 8);
            $table->decimal('billing_unit', 20, 6)->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['plan_id', 'meter_code']);
        });

        Schema::create('tenant_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('service_plans');
            $table->string('status', 24)->default('active');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'ends_at']);
        });

        Schema::create('tenant_service_wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->char('currency', 3)->default('USD');
            $table->decimal('balance', 20, 4)->default(0);
            $table->string('status', 24)->default('active');
            $table->timestamps();
        });

        Schema::create('tenant_service_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('wallet_id')->constrained('tenant_service_wallets')->cascadeOnDelete();
            $table->string('entry_type', 32);
            $table->decimal('amount_delta', 20, 4);
            $table->decimal('balance_after', 20, 4);
            $table->string('reference_type', 40)->nullable();
            $table->string('reference_id', 100)->nullable();
            $table->string('idempotency_key', 160);
            $table->string('description', 500)->nullable();
            $table->dateTime('created_at');
            $table->unique(['tenant_id', 'idempotency_key'], 'uq_service_ledger_idempotency');
            $table->index(['wallet_id', 'created_at']);
        });

        Schema::create('service_usage_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('wallet_id')->constrained('tenant_service_wallets')->cascadeOnDelete();
            $table->foreignId('plan_rate_id')->nullable()->constrained('service_plan_rates')->nullOnDelete();
            $table->string('meter_code', 80);
            $table->decimal('quantity', 20, 6);
            $table->decimal('unit_price', 20, 8)->nullable();
            $table->decimal('billing_unit', 20, 6)->nullable();
            $table->decimal('amount', 20, 4)->default(0);
            $table->string('status', 32)->default('unpriced');
            $table->string('source_type', 40)->nullable();
            $table->string('source_id', 100)->nullable();
            $table->string('idempotency_key', 160);
            $table->json('metadata')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('charged_at')->nullable();
            $table->unique(['tenant_id', 'idempotency_key'], 'uq_service_usage_idempotency');
            $table->index(['tenant_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('payment_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('order_number', 40)->unique();
            $table->decimal('amount', 20, 4);
            $table->char('currency', 3);
            $table->string('provider', 40);
            $table->string('provider_reference', 160)->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('idempotency_key', 160);
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key'], 'uq_payment_order_idempotency');
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 40);
            $table->string('provider_event_id', 160);
            $table->string('event_type', 80);
            $table->string('status', 24)->default('received');
            $table->string('payload_hash', 64);
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unique(['provider', 'provider_event_id'], 'uq_payment_provider_event');
        });

        $planId = DB::table('service_plans')->insertGetId([
            'code' => 'pay-as-you-go',
            'name' => '按量计费',
            'description' => '预付服务余额，按已配置的用量费率扣费；费率未配置时仅记录用量，不自动扣款。',
            'currency' => 'USD',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (DB::table('tenants')->select('id')->get() as $tenant) {
            DB::table('tenant_service_wallets')->insert([
                'tenant_id' => $tenant->id,
                'currency' => 'USD',
                'balance' => '0.0000',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tenant_subscriptions')->insert([
                'tenant_id' => $tenant->id,
                'plan_id' => $planId,
                'status' => 'active',
                'starts_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_orders');
        Schema::dropIfExists('service_usage_events');
        Schema::dropIfExists('tenant_service_ledger_entries');
        Schema::dropIfExists('tenant_service_wallets');
        Schema::dropIfExists('tenant_subscriptions');
        Schema::dropIfExists('service_plan_rates');
        Schema::dropIfExists('service_plans');
    }
};
