<?php

namespace App\Services;

use App\Models\CustomApi;
use Illuminate\Support\Facades\Http;

class SmsService
{
    public function send(CustomApi $provider, string $phone, string $message, ?string $senderId = null): array
    {
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $config = is_array($provider->config) ? $provider->config : [];

        $payload = is_array($config['payload'] ?? null) ? $config['payload'] : [];
        $toKey = $config['to_key'] ?? 'to';
        $msgKey = $config['message_key'] ?? 'message';
        $senderKey = $config['sender_key'] ?? 'from';

        $payload[$toKey] = $phone;
        $payload[$msgKey] = $message;
        if ($senderId && $senderKey) {
            $payload[$senderKey] = $senderId;
        }
        if (!empty($provider->api_key) && !empty($config['api_key_key'] ?? null)) {
            $payload[$config['api_key_key']] = $provider->api_key;
        }
        if (!empty($provider->secret_key) && !empty($config['secret_key_key'] ?? null)) {
            $payload[$config['secret_key_key']] = $provider->secret_key;
        }

        $timeout = (int) ($provider->timeout_seconds ?? 60);
        $http = Http::timeout($timeout);
        if (!empty($headers)) {
            $http = $http->withHeaders($headers);
        }

        $resp = $http->post($provider->endpoint, $payload);

        // HTTP 200 alone is not proof the message was accepted:
        // gateways routinely answer 200 with an error body
        // (insufficient balance, invalid sender, rejected number).
        // Success must be read from the body (P1-33).
        $verdict = self::parseAcceptance($resp->status(), $resp->body(), $resp->json(), $config);

        return [
            'ok' => $verdict['ok'],
            'status_code' => $resp->status(),
            'body' => $resp->body(),
            'json' => $resp->json(),
            'error' => $verdict['error'],
        ];
    }

    /**
     * Decide from the response body whether the gateway accepted
     * the message. Operators can pin a provider's exact success
     * shape in its config: success_key (dot path into the JSON
     * body) plus success_values (accepted values at that path).
     *
     * @return array{ok: bool, error: ?string}
     */
    public static function parseAcceptance(int $httpStatus, ?string $body, mixed $json, array $config = []): array
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return ['ok' => false, 'error' => "Gateway answered HTTP {$httpStatus}."];
        }

        $body = trim((string) $body);
        if ($body === '') {
            return ['ok' => false, 'error' => 'Gateway returned an empty response; acceptance is not proven.'];
        }

        // Operator-pinned success shape wins over every heuristic.
        $successKey = trim((string) ($config['success_key'] ?? ''));
        if ($successKey !== '' && is_array($json)) {
            $value = data_get($json, $successKey);
            $accepted = array_map(
                fn ($v) => strtolower(trim((string) $v)),
                is_array($config['success_values'] ?? null) ? $config['success_values'] : ['success', 'successful', 'ok', 'sent', 'queued', 'accepted', 'true', '1', '0', '200', '1000']
            );
            $actual = is_bool($value) ? ($value ? 'true' : 'false') : strtolower(trim((string) $value));
            return in_array($actual, $accepted, true)
                ? ['ok' => true, 'error' => null]
                : ['ok' => false, 'error' => 'Gateway response did not confirm acceptance.'];
        }

        if (is_array($json) && $json !== []) {
            return self::parseJsonAcceptance($json);
        }

        return self::parseTextAcceptance($body);
    }

    private static function parseJsonAcceptance(array $json): array
    {
        // An explicit error field is a refusal, whatever else the
        // body carries. Empty, false, 0 and "0" mean no error.
        foreach (['error', 'errors', 'error_message', 'errorMessage'] as $key) {
            if (!array_key_exists($key, $json)) {
                continue;
            }
            $error = $json[$key];
            $hasError = is_array($error)
                ? $error !== []
                : !in_array($error, [null, false, 0, '0', ''], true);
            if ($hasError) {
                return ['ok' => false, 'error' => self::bodyMessage($json) ?? 'Gateway reported an error.'];
            }
        }

        foreach (['success', 'ok', 'sent', 'accepted'] as $key) {
            if (array_key_exists($key, $json) && is_bool($json[$key])) {
                return $json[$key]
                    ? ['ok' => true, 'error' => null]
                    : ['ok' => false, 'error' => self::bodyMessage($json) ?? 'Gateway reported failure.'];
            }
        }

        $successWords = ['success', 'successful', 'sent', 'queued', 'accepted', 'delivered', 'ok', 'completed', 'submitted'];
        $failureWords = ['failed', 'failure', 'error', 'rejected', 'invalid', 'insufficient', 'denied', 'unauthorized', 'forbidden', 'not sent', 'undelivered'];

        foreach (['status', 'state', 'result', 'response', 'message_status'] as $key) {
            $value = $json[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $word = strtolower(trim($value));
            if (in_array($word, $successWords, true)) {
                return ['ok' => true, 'error' => null];
            }
            if (in_array($word, $failureWords, true) || preg_match('/\b(failed|rejected|insufficient|invalid|denied)\b/', $word)) {
                return ['ok' => false, 'error' => self::bodyMessage($json) ?? 'Gateway reported failure.'];
            }
        }

        foreach (['code', 'response_code', 'status_code', 'error_code'] as $key) {
            $value = $json[$key] ?? null;
            if (!is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $code = strtolower(trim((string) $value));
            if (in_array($code, ['0', '00', '200', '201', '202', '1000', 'ok', 'success'], true)) {
                return ['ok' => true, 'error' => null];
            }
            return ['ok' => false, 'error' => self::bodyMessage($json) ?? "Gateway returned code {$code}."];
        }

        // A gateway-issued message reference with no error signal
        // is acceptance proof.
        foreach (['message_id', 'messageId', 'sms_id', 'reference', 'reference_id', 'id'] as $key) {
            $value = $json[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $message = strtolower((string) (self::bodyMessage($json) ?? ''));
                if (preg_match('/\b(failed|rejected|insufficient|invalid|denied|error)\b/', $message)) {
                    return ['ok' => false, 'error' => self::bodyMessage($json)];
                }
                return ['ok' => true, 'error' => null];
            }
        }

        $message = self::bodyMessage($json);
        if ($message !== null) {
            return self::parseTextAcceptance($message);
        }

        return ['ok' => false, 'error' => 'Gateway response did not confirm acceptance.'];
    }

    private static function parseTextAcceptance(string $body): array
    {
        $lower = strtolower(trim($body));

        // Bare numeric codes some gateways answer with.
        if (preg_match('/^\d+$/', $lower)) {
            return in_array($lower, ['0', '00', '200', '201', '202', '1000'], true)
                ? ['ok' => true, 'error' => null]
                : ['ok' => false, 'error' => "Gateway returned code {$lower}."];
        }

        if (preg_match('/\b(error|failed|failure|rejected|invalid|insufficient|denied|unauthorized|forbidden|not sent|undelivered)\b/', $lower)) {
            return ['ok' => false, 'error' => 'Gateway reported failure.'];
        }

        if (preg_match('/\b(success|successful|sent|queued|accepted|delivered|submitted|ok)\b/', $lower)) {
            return ['ok' => true, 'error' => null];
        }

        return ['ok' => false, 'error' => 'Gateway response did not confirm acceptance.'];
    }

    private static function bodyMessage(array $json): ?string
    {
        foreach (['message', 'detail', 'description', 'error_message', 'errorMessage', 'error'] as $key) {
            $value = $json[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        return trim($item);
                    }
                }
            }
        }
        return null;
    }
}

