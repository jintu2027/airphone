<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StripeTopupTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_topup_creates_idempotent_stripe_checkout_without_crediting_before_payment(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Stripe Checkout Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '0.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adminId = DB::table('admin_users')->insertGetId([
            'name' => 'Platform Admin',
            'email' => 'stripe-checkout-admin@example.test',
            'password' => Hash::make('a-long-test-password'),
            'is_super_admin' => true,
            'is_active' => true,
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs(AdminUser::query()->findOrFail($adminId));
        config([
            'stripe.secret_key' => 'sk_test_example',
            'stripe.success_url' => 'https://example.test/billing?payment=success',
            'stripe.cancel_url' => 'https://example.test/billing?payment=cancelled',
        ]);
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_1001',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_1001',
            ], 200),
        ]);

        $headers = ['Idempotency-Key' => 'topup-checkout-1001'];
        $payload = ['tenant_id' => $tenantId, 'amount' => '20.00'];
        $first = $this->postJson('/api/admin/billing/topups', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.com/c/pay/cs_test_1001');

        $this->postJson('/api/admin/billing/topups', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.reused', true);

        Http::assertSentCount(1);
        $this->assertDatabaseHas('payment_orders', [
            'tenant_id' => $tenantId,
            'order_number' => $first->json('data.order_number'),
            'status' => 'pending',
            'provider_reference' => 'cs_test_1001',
        ]);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->value('balance'), '0.0000', 4));
        $this->assertDatabaseCount('tenant_service_ledger_entries', 0);
    }

    public function test_signed_stripe_webhook_credits_once_and_duplicate_event_is_idempotent(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Stripe Webhook Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '0.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderNumber = '01JGF000000000000000000001';
        $orderId = DB::table('payment_orders')->insertGetId([
            'tenant_id' => $tenantId,
            'order_number' => $orderNumber,
            'amount' => '15.00',
            'currency' => 'USD',
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_2001',
            'status' => 'pending',
            'idempotency_key' => 'topup-webhook-2001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config(['stripe.webhook_secret' => 'whsec_test_secret']);

        $payload = json_encode([
            'id' => 'evt_test_2001',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_2001',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'currency' => 'usd',
                'amount_total' => 1500,
                'client_reference_id' => $orderNumber,
                'metadata' => [
                    'payment_order_id' => (string) $orderId,
                    'tenant_id' => (string) $tenantId,
                    'order_number' => $orderNumber,
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_secret');
        $headers = [
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ];

        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], $headers, $payload)
            ->assertOk()
            ->assertJsonPath('received', true);
        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], $headers, $payload)
            ->assertOk();

        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->value('balance'), '15.0000', 4));
        $this->assertDatabaseHas('payment_orders', ['id' => $orderId, 'status' => 'paid']);
        $this->assertDatabaseHas('payment_webhook_events', ['provider_event_id' => 'evt_test_2001', 'status' => 'processed']);
        $this->assertDatabaseCount('tenant_service_ledger_entries', 1);
    }

    public function test_distinct_stripe_events_for_the_same_paid_order_credit_the_wallet_only_once(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Stripe Duplicate Event Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        DB::table('tenant_service_wallets')->insert([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '0.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderNumber = '01JGF000000000000000000002';
        $orderId = DB::table('payment_orders')->insertGetId([
            'tenant_id' => $tenantId,
            'order_number' => $orderNumber,
            'amount' => '25.00',
            'currency' => 'USD',
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_2002',
            'status' => 'pending',
            'idempotency_key' => 'topup-webhook-2002',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config(['stripe.webhook_secret' => 'whsec_test_secret']);

        foreach (['evt_test_2002a', 'evt_test_2002b'] as $eventId) {
            $payload = json_encode([
                'id' => $eventId,
                'type' => 'checkout.session.completed',
                'data' => ['object' => [
                    'id' => 'cs_test_2002',
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'currency' => 'usd',
                    'amount_total' => 2500,
                    'client_reference_id' => $orderNumber,
                    'metadata' => [
                        'payment_order_id' => (string) $orderId,
                        'tenant_id' => (string) $tenantId,
                        'order_number' => $orderNumber,
                    ],
                ]],
            ], JSON_THROW_ON_ERROR);
            $timestamp = time();
            $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_secret');

            $this->call('POST', '/api/payments/stripe/webhook', [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
                'CONTENT_TYPE' => 'application/json',
            ], $payload)->assertOk();
        }

        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->value('balance'), '25.0000', 4));
        $this->assertDatabaseHas('payment_orders', ['id' => $orderId, 'status' => 'paid']);
        $this->assertDatabaseCount('tenant_service_ledger_entries', 1);
        $this->assertDatabaseCount('payment_webhook_events', 2);
    }

    public function test_stripe_webhook_rejects_an_invalid_signature(): void
    {
        config(['stripe.webhook_secret' => 'whsec_test_secret']);
        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=invalid',
            'CONTENT_TYPE' => 'application/json',
        ], '{"id":"evt_invalid","type":"checkout.session.completed"}')
            ->assertBadRequest();
    }
    public function test_failed_signed_webhook_is_persisted_after_payment_transaction_rolls_back(): void
    {
        config(['stripe.webhook_secret' => 'whsec_reconciliation_test']);
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Failed Webhook Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $orderId = DB::table('payment_orders')->insertGetId([
            'tenant_id' => $tenantId,
            'order_number' => 'order-reconciliation-failure',
            'idempotency_key' => 'test-order-reconciliation-failure',
            'amount' => '15.0000',
            'currency' => 'USD',
            'provider' => 'stripe',
            'status' => 'pending',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $event = [
            'id' => 'evt_reconciliation_failure',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_reconciliation_failure',
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'currency' => 'usd',
                    'amount_total' => 1600,
                    'client_reference_id' => 'order-reconciliation-failure',
                    'metadata' => [
                        'payment_order_id' => (string) $orderId,
                        'tenant_id' => (string) $tenantId,
                        'order_number' => 'order-reconciliation-failure',
                    ],
                ],
            ],
        ];
        $payload = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_reconciliation_test');

        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $payload)->assertStatus(500);

        $this->assertDatabaseHas('payment_webhook_events', [
            'provider' => 'stripe',
            'provider_event_id' => 'evt_reconciliation_failure',
            'status' => 'failed',
        ]);
        $this->assertNotEmpty(DB::table('payment_webhook_events')
            ->where('provider_event_id', 'evt_reconciliation_failure')
            ->value('last_error'));
        $this->assertDatabaseHas('payment_orders', [
            'id' => $orderId,
            'status' => 'pending',
        ]);
    }




    public function test_refund_webhook_is_held_for_manual_reconciliation_without_silently_changing_wallet(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Stripe Refund Review Tenant',
            'status' => 'active',
            'created_at' => now(),
        ]);
        $walletId = DB::table('tenant_service_wallets')->insertGetId([
            'tenant_id' => $tenantId,
            'currency' => 'USD',
            'balance' => '10.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderId = DB::table('payment_orders')->insertGetId([
            'tenant_id' => $tenantId,
            'order_number' => '01JGF000000000000000000003',
            'amount' => '10.0000',
            'currency' => 'USD',
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_refund_1',
            'status' => 'paid',
            'idempotency_key' => 'topup-refund-review-1',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_service_ledger_entries')->insert([
            'tenant_id' => $tenantId,
            'wallet_id' => $walletId,
            'entry_type' => 'topup',
            'amount_delta' => '10.0000',
            'balance_after' => '10.0000',
            'reference_type' => 'payment_order',
            'reference_id' => (string) $orderId,
            'idempotency_key' => 'payment-order:'.$orderId,
            'description' => 'Original verified top-up',
            'created_at' => now(),
        ]);
        config(['stripe.webhook_secret' => 'whsec_refund_review']);

        $payload = json_encode([
            'id' => 'evt_refund_review_1',
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'id' => 'ch_test_refund_1',
                'amount' => 1000,
                'amount_refunded' => 1000,
                'currency' => 'usd',
                'payment_intent' => 'pi_test_refund_1',
            ]],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_refund_review');

        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(500);

        $this->assertDatabaseHas('payment_webhook_events', [
            'provider' => 'stripe',
            'provider_event_id' => 'evt_refund_review_1',
            'status' => 'failed',
        ]);
        $this->assertSame(0, bccomp((string) DB::table('tenant_service_wallets')->where('tenant_id', $tenantId)->value('balance'), '10.0000', 4));
        $this->assertDatabaseHas('payment_orders', ['id' => $orderId, 'status' => 'paid']);
        $this->assertDatabaseCount('tenant_service_ledger_entries', 1);
    }

    public function test_stripe_webhook_rejects_a_valid_signature_outside_the_timestamp_tolerance(): void
    {
        config([
            'stripe.webhook_secret' => 'whsec_test_secret',
            'stripe.webhook_tolerance_seconds' => 300,
        ]);

        $payload = json_encode([
            'id' => 'evt_stale_signature',
            'type' => 'checkout.session.completed',
            'data' => ['object' => []],
        ], JSON_THROW_ON_ERROR);
        $staleTimestamp = time() - 600;
        $signature = hash_hmac('sha256', $staleTimestamp.'.'.$payload, 'whsec_test_secret');

        $this->call('POST', '/api/payments/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$staleTimestamp.',v1='.$signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertBadRequest();

        $this->assertDatabaseMissing('payment_webhook_events', [
            'provider_event_id' => 'evt_stale_signature',
        ]);
    }

}
