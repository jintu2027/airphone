<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class StripePaymentService
{
    public function createCheckoutSession(object $order): array
    {
        if (!empty($order->checkout_url)) {
            return ['session_id' => $order->provider_reference, 'checkout_url' => $order->checkout_url, 'reused' => true];
        }

        $secret = (string) config('stripe.secret_key');
        $successUrl = (string) config('stripe.success_url');
        $cancelUrl = (string) config('stripe.cancel_url');
        if ($secret === '' || !str_starts_with($successUrl, 'https://') || !str_starts_with($cancelUrl, 'https://')) {
            throw new RuntimeException('Stripe is not configured with a secret key and HTTPS return URLs.');
        }

        $amountCents = (int) bcmul((string) $order->amount, '100', 0);
        try {
            $response = Http::withToken($secret)
                ->withHeaders(['Idempotency-Key' => (string) $order->order_number])
                ->asForm()
                ->timeout(15)
                ->post('https://api.stripe.com/v1/checkout/sessions', [
                    'mode' => 'payment',
                    'success_url' => $successUrl,
                    'cancel_url' => $cancelUrl,
                    'client_reference_id' => (string) $order->order_number,
                    'line_items' => [[
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => strtolower((string) $order->currency),
                            'unit_amount' => $amountCents,
                            'product_data' => ['name' => 'Airphone SaaS service balance top-up'],
                        ],
                    ]],
                    'metadata' => [
                        'payment_order_id' => (string) $order->id,
                        'tenant_id' => (string) $order->tenant_id,
                        'order_number' => (string) $order->order_number,
                    ],
                ]);
        } catch (Throwable $exception) {
            // Stripe idempotency lets a later retry safely recover an ambiguous create.
            throw new RuntimeException('Stripe checkout outcome is unknown; retry with the same Idempotency-Key.', 0, $exception);
        }

        if (!$response->successful() || !is_string($response->json('url')) || !is_string($response->json('id'))) {
            if ($response->clientError()) {
                DB::table('payment_orders')->where('id', $order->id)->where('status', 'pending')->update([
                    'status' => 'failed',
                    'updated_at' => now(),
                ]);
            }
            throw new RuntimeException('Stripe did not create a valid Checkout Session.');
        }

        DB::table('payment_orders')->where('id', $order->id)->where('status', 'pending')->update([
            'provider_reference' => (string) $response->json('id'),
            'checkout_url' => (string) $response->json('url'),
            'updated_at' => now(),
        ]);

        return [
            'session_id' => (string) $response->json('id'),
            'checkout_url' => (string) $response->json('url'),
            'reused' => false,
        ];
    }

    public function verifyWebhookSignature(string $payload, string $signatureHeader): bool
    {
        $secret = (string) config('stripe.webhook_secret');
        if ($secret === '' || $signatureHeader === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }
        $tolerance = max(60, (int) config('stripe.webhook_tolerance_seconds', 300));
        if (abs(time() - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public function recordFailedWebhook(string $payload, Throwable $exception): void
    {
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return;
        }

        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? '');
        if ($eventId === '' || $eventType === '') {
            return;
        }

        $payloadHash = hash('sha256', $payload);
        $lastError = mb_substr($exception->getMessage(), 0, 2000);
        DB::table('payment_webhook_events')->insertOrIgnore([
            'provider' => 'stripe',
            'provider_event_id' => $eventId,
            'event_type' => $eventType,
            'status' => 'failed',
            'payload_hash' => $payloadHash,
            'received_at' => now(),
            'processed_at' => null,
            'last_error' => $lastError,
        ]);

        DB::table('payment_webhook_events')
            ->where('provider', 'stripe')
            ->where('provider_event_id', $eventId)
            ->where('payload_hash', $payloadHash)
            ->where('status', '<>', 'processed')
            ->update([
                'status' => 'failed',
                'last_error' => $lastError,
            ]);
    }

    public function processWebhook(string $payload): void
    {
        $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? '');
        if ($eventId === '' || $eventType === '') {
            throw new RuntimeException('Stripe event is missing its ID or type.');
        }

        DB::transaction(function () use ($event, $eventId, $eventType, $payload): void {
            DB::table('payment_webhook_events')->insertOrIgnore([
                'provider' => 'stripe',
                'provider_event_id' => $eventId,
                'event_type' => $eventType,
                'status' => 'received',
                'payload_hash' => hash('sha256', $payload),
                'received_at' => now(),
            ]);

            $eventRow = DB::table('payment_webhook_events')
                ->where('provider', 'stripe')
                ->where('provider_event_id', $eventId)
                ->lockForUpdate()
                ->first();
            if (!$eventRow) {
                throw new RuntimeException('Unable to persist Stripe webhook event.');
            }
            if (!hash_equals((string) $eventRow->payload_hash, hash('sha256', $payload))) {
                throw new RuntimeException('Stripe event ID was replayed with a different payload.');
            }
            if ($eventRow->status === 'processed') {
                return;
            }

            $session = $event['data']['object'] ?? [];
            $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];
            $orderId = (int) ($metadata['payment_order_id'] ?? 0);
            $tenantId = (int) ($metadata['tenant_id'] ?? 0);

            if (in_array($eventType, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
                if (($session['payment_status'] ?? '') === 'paid') {
                    $order = DB::table('payment_orders')
                        ->where('id', $orderId)
                        ->where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->first();
                    if (!$order || $order->provider !== 'stripe') {
                        throw new RuntimeException('Stripe Checkout Session references an unknown payment order.');
                    }
                    if (!empty($order->provider_reference) && $order->provider_reference !== (string) ($session['id'] ?? '')) {
                        throw new RuntimeException('Stripe Checkout Session ID does not match the payment order.');
                    }

                    $expectedCents = (int) bcmul((string) $order->amount, '100', 0);
                    if (($session['mode'] ?? '') !== 'payment'
                        || (string) ($metadata['order_number'] ?? '') !== (string) $order->order_number
                        || (string) ($session['client_reference_id'] ?? '') !== (string) $order->order_number
                        || strtolower((string) ($session['currency'] ?? '')) !== strtolower((string) $order->currency)
                        || (int) ($session['amount_total'] ?? -1) !== $expectedCents) {
                        throw new RuntimeException('Stripe Checkout Session amount or currency does not match the payment order.');
                    }

                    if ($order->status === 'pending') {
                        app(TenantServiceCreditService::class)->credit(
                            (int) $order->tenant_id,
                            (string) $order->amount,
                            'payment-order:'.$order->id,
                            'topup',
                            'Stripe top-up '.$order->order_number,
                            'payment_order',
                            (string) $order->id,
                        );
                        DB::table('payment_orders')->where('id', $order->id)->update([
                            'status' => 'paid',
                            'provider_reference' => (string) ($session['id'] ?? $order->provider_reference),
                            'paid_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } elseif ($order->status !== 'paid') {
                        throw new RuntimeException('Payment order is not payable in its current state.');
                    }
                }
            } elseif ($eventType === 'checkout.session.expired' || $eventType === 'checkout.session.async_payment_failed') {
                if ($orderId > 0 && $tenantId > 0) {
                    DB::table('payment_orders')
                        ->where('id', $orderId)
                        ->where('tenant_id', $tenantId)
                        ->where('provider', 'stripe')
                        ->where('status', 'pending')
                        ->update([
                            'status' => $eventType === 'checkout.session.expired' ? 'cancelled' : 'failed',
                            'updated_at' => now(),
                        ]);
                }
            } elseif (in_array($eventType, ['charge.refunded', 'refund.created', 'refund.updated'], true)) {
                // Never silently mark a refund as reconciled: an automatic wallet debit
                // needs a separate refund ledger policy and must handle already-spent credits.
                throw new RuntimeException('Stripe refund event requires manual financial reconciliation; automatic wallet reversal is not enabled.');
            }

            DB::table('payment_webhook_events')->where('id', $eventRow->id)->update([
                'status' => 'processed',
                'processed_at' => now(),
                'last_error' => null,
            ]);
        }, 3);
    }
}
