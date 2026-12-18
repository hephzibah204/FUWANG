<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomApi;
use App\Models\NinAuthWebhookEvent;
use App\Services\NinAuth\NinAuthClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * NINAuth webhook receiver.
 *
 * The documented flow publishes no webhook signature, so a webhook
 * body is never trusted as a verification result. The raw event is
 * stored, and when it carries a verification/session id and the
 * provider is configured, the verification-report is fetched from
 * the provider and stored beside it for reconciliation. No
 * verification record is created, completed or refunded here.
 */
class NinAuthWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $verificationId = $this->extractId($payload);
        $eventType = $this->extractEventType($payload);

        $event = null;
        if (Schema::hasTable('ninauth_webhook_events')) {
            $event = NinAuthWebhookEvent::create([
                'event_type' => $eventType,
                'verification_id' => $verificationId,
                'payload' => $payload,
                'headers' => $this->safeHeaders($request),
                'status' => 'received_unverified',
            ]);
        }

        if ($verificationId !== null && NinAuthClient::isConfigured($this->provider())) {
            $this->fetchReport($event, $verificationId, $eventType);
        }

        return response()->json(['status' => true, 'message' => 'Received.']);
    }

    private function fetchReport(?NinAuthWebhookEvent $event, string $verificationId, ?string $eventType): void
    {
        try {
            $client = new NinAuthClient($this->provider());
            $report = str_contains(strtolower((string) $eventType), 'qr')
                ? $client->onlineQrReport($verificationId)
                : $client->inPersonReport($verificationId);

            if ($event) {
                $event->update([
                    'status' => !empty($report['ok']) ? 'report_fetched' : 'report_fetch_failed',
                    'report_payload' => is_array($report['data'] ?? null) ? $report['data'] : [],
                    'report_fetched_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('NINAuth webhook report fetch failed', ['error' => $e->getMessage()]);
            $event?->update(['status' => 'report_fetch_failed']);
        }
    }

    private function provider(): ?CustomApi
    {
        $rows = CustomApi::where('provider_identifier', NinAuthClient::PROVIDER_IDENTIFIER)->get();

        return $rows->first(fn (CustomApi $row) => NinAuthClient::isConfigured($row)) ?? $rows->first();
    }

    private function extractId(array $payload): ?string
    {
        foreach (['verificationId', 'verification_id', 'sessionId', 'session_id', 'referenceId', 'reference_id', 'reference', 'id'] as $key) {
            $value = $payload[$key] ?? ($payload['data'][$key] ?? null);
            if (!empty($value) && is_scalar($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    private function extractEventType(array $payload): ?string
    {
        foreach (['event', 'eventType', 'event_type', 'type'] as $key) {
            $value = $payload[$key] ?? ($payload['data'][$key] ?? null);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /** Store routing headers only; never credentials a caller sends. */
    private function safeHeaders(Request $request): array
    {
        $headers = [];
        foreach (['content-type', 'user-agent', 'x-request-id', 'x-event-type'] as $name) {
            $value = $request->header($name);
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
