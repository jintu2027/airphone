<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StripePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use Throwable;

final class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $payload = $request->getContent();
        if (!$stripe->verifyWebhookSignature($payload, (string) $request->header('Stripe-Signature', ''))) {
            return response()->json(['message' => 'Invalid Stripe webhook signature.'], 400);
        }

        try {
            $stripe->processWebhook($payload);
        } catch (JsonException) {
            return response()->json(['message' => 'Invalid Stripe event payload.'], 400);
        } catch (Throwable $exception) {
            report($exception);
            try {
                $stripe->recordFailedWebhook($payload, $exception);
            } catch (Throwable $recordingException) {
                report($recordingException);
            }

            return response()->json(['message' => 'Stripe event processing failed.'], 500);
        }

        return response()->json(['received' => true]);
    }
}
