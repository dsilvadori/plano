<?php

namespace App\Http\Controllers;

use App\Models\WebhookEndpoint;
use App\Services\PurchaseWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recebe os webhooks das URLs criadas no admin (Operação > Integrações): /webhooks/in/{token}.
 */
class IntegrationWebhookController extends Controller
{
    public function __invoke(Request $request, PurchaseWebhookProcessor $processor, string $token): JsonResponse
    {
        $endpoint = WebhookEndpoint::where('token', $token)->first();

        if ($endpoint === null || ! hash_equals($endpoint->token, $token)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if (! $endpoint->is_active) {
            return response()->json(['message' => 'Integração desativada'], 410);
        }

        $endpoint->forceFill(['last_received_at' => now()])->saveQuietly();

        $payload = $request->all();
        $event = $processor->process($endpoint->slug, $payload, $endpoint->driverInstance()->toPurchaseEvent($payload), $endpoint);

        return response()->json([
            'status' => $event->status,
            'event_id' => $event->event_id,
        ]);
    }
}
