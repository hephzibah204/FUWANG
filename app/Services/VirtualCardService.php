<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VirtualCardService
{
    protected string $secretKey;
    protected string $baseUrl;

    public function __construct()
    {
        $this->secretKey = (string) config('services.flutterwave.secret', '');
        $this->baseUrl = 'https://api.flutterwave.com/v3';
    }

    /**
     * Create a virtual card. HTTP 200 alone is not success (P1-27):
     * the response body must say success and carry an active card in
     * the requested currency holding at least the funded amount.
     *
     * @return array{ok: bool, message: string, data?: array, ambiguous?: bool}
     */
    public function createCard(User $user, string $currency, float $amount, string $billingName): array
    {
        if (empty($this->secretKey)) {
            if (app()->environment(['local', 'testing'])) {
                Log::warning('Virtual card secret key is not set. Falling back to simulated card creation for local/testing.');
                return $this->simulateCardCreation($currency, $amount, $billingName);
            }

            Log::error('Virtual card secret key is not set. Card creation blocked.');
            return ['ok' => false, 'message' => 'Virtual cards are not available right now. Please try again later.'];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/virtual-cards", [
                    'currency' => strtoupper($currency),
                    'amount' => $amount,
                    'billing_name' => $billingName,
                    'billing_address' => '123 Main Street',
                    'billing_city' => 'Lagos',
                    'billing_state' => 'LA',
                    'billing_postal_code' => '100001',
                    'billing_country' => 'NG',
                    'callback_url' => url('/webhook/flutterwave/card'),
                ]);

            $body = $response->json();
            $data = is_array($body) ? ($body['data'] ?? null) : null;

            if (!$response->successful() || !is_array($body) || ($body['status'] ?? null) !== 'success' || !is_array($data)) {
                Log::error('Virtual card creation was not confirmed', [
                    'http_status' => $response->status(),
                    'body_status' => is_array($body) ? ($body['status'] ?? null) : null,
                ]);
                return [
                    'ok' => false,
                    // A card id in a failed body means a card may exist.
                    'ambiguous' => is_array($data) && !empty($data['id']),
                    'message' => 'We could not create your virtual card. Please try again.',
                ];
            }

            $verified = $this->verifyCardData($data, strtoupper($currency), $amount);
            if ($verified === null) {
                Log::error('Virtual card creation returned an unverifiable card', [
                    'has_id' => !empty($data['id']),
                    'currency' => $data['currency'] ?? null,
                    'is_active' => $data['is_active'] ?? null,
                    'amount' => $data['amount'] ?? null,
                ]);
                return [
                    'ok' => false,
                    'ambiguous' => !empty($data['id']),
                    'message' => 'We could not confirm your virtual card is active with the funded balance.',
                ];
            }

            return [
                'ok' => true,
                'message' => 'Virtual card created successfully.',
                'data' => $verified,
            ];
        } catch (\Exception $e) {
            Log::error('Virtual card creation exception', ['error' => $e->getMessage()]);
            return [
                'ok' => false,
                // The request may have reached the provider.
                'ambiguous' => true,
                'message' => 'We could not confirm your virtual card was created.',
            ];
        }
    }

    /**
     * Fund an existing virtual card, then read the card back and
     * confirm it is active, in the expected currency, and holding at
     * least the expected balance before reporting success (P1-27).
     */
    public function fundCard(string $cardId, float $amount, ?float $expectedBalance = null, ?string $currency = null): array
    {
        if (trim($cardId) === '') {
            return ['ok' => false, 'message' => 'This card cannot be funded right now. Please contact support.'];
        }

        if (empty($this->secretKey)) {
            if (app()->environment(['local', 'testing'])) {
                return ['ok' => true, 'message' => 'Simulated funding successful.', 'new_balance' => $expectedBalance ?? $amount];
            }

            return ['ok' => false, 'message' => 'Virtual cards are not available right now. Please try again later.'];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/virtual-cards/{$cardId}/fund", [
                    'amount' => $amount,
                    'debit_currency' => 'NGN',
                ]);

            $body = $response->json();
            if (!$response->successful() || !is_array($body) || ($body['status'] ?? null) !== 'success') {
                Log::error('Virtual card funding was not confirmed', [
                    'http_status' => $response->status(),
                    'body_status' => is_array($body) ? ($body['status'] ?? null) : null,
                ]);
                return ['ok' => false, 'message' => 'We could not fund your virtual card. Please try again.'];
            }
        } catch (\Exception $e) {
            Log::error('Virtual card funding exception', ['error' => $e->getMessage()]);
            return [
                'ok' => false,
                'ambiguous' => true,
                'message' => 'We could not confirm your virtual card was funded.',
            ];
        }

        // The funding call said success. Prove it by reading the card.
        $check = $this->getCard($cardId);
        $data = $check['data'] ?? null;
        if (!($check['ok'] ?? false) || !is_array($data)) {
            return [
                'ok' => false,
                'ambiguous' => true,
                'message' => 'We could not confirm your virtual card balance after funding.',
            ];
        }

        $verified = $this->verifyCardData($data, $currency ? strtoupper($currency) : null, $expectedBalance, false);
        if ($verified === null) {
            Log::error('Virtual card balance did not verify after funding', [
                'currency' => $data['currency'] ?? null,
                'is_active' => $data['is_active'] ?? null,
                'amount' => $data['amount'] ?? null,
                'expected_balance' => $expectedBalance,
            ]);
            return [
                'ok' => false,
                'ambiguous' => true,
                'message' => 'We could not confirm your virtual card balance after funding.',
            ];
        }

        return [
            'ok' => true,
            'message' => 'Card funded successfully.',
            'new_balance' => $verified['balance'],
            'currency' => $verified['currency'],
        ];
    }

    /**
     * Fetch card details. Body status must say success too.
     */
    public function getCard(string $cardId): array
    {
        if (empty($this->secretKey)) {
            return ['ok' => false, 'message' => 'Virtual cards are not available right now.'];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(30)
                ->get("{$this->baseUrl}/virtual-cards/{$cardId}");

            $body = $response->json();
            if ($response->successful() && is_array($body) && ($body['status'] ?? null) === 'success' && is_array($body['data'] ?? null)) {
                return ['ok' => true, 'data' => $body['data']];
            }

            return ['ok' => false, 'message' => 'Could not fetch card details.'];
        } catch (\Exception $e) {
            Log::error('Virtual card fetch exception', ['error' => $e->getMessage()]);
            return ['ok' => false, 'message' => 'Could not fetch card details.'];
        }
    }

    /**
     * A card counts only when it has an id, number and expiry, is
     * active, is in the expected currency, and holds at least the
     * expected balance. Returns the normalised card or null.
     */
    private function verifyCardData(array $data, ?string $expectedCurrency, ?float $minimumBalance, bool $requireDetails = true): ?array
    {
        $active = $data['is_active'] ?? null;
        $isActive = $active === true || $active === 1 || $active === '1' || $active === 'true';
        $cardCurrency = isset($data['currency']) ? strtoupper((string) $data['currency']) : '';
        $balance = $data['amount'] ?? null;

        if (empty($data['id']) || !$isActive || ($requireDetails && (empty($data['card_pan']) || empty($data['expiration'])))) {
            return null;
        }
        if ($expectedCurrency !== null && $cardCurrency !== $expectedCurrency) {
            return null;
        }
        if (!is_numeric($balance)) {
            return null;
        }
        if ($minimumBalance !== null && (float) $balance < $minimumBalance - 0.01) {
            return null;
        }

        return [
            'card_id' => (string) $data['id'],
            'card_number' => isset($data['card_pan']) ? (string) $data['card_pan'] : null,
            'cvv' => isset($data['cvv']) ? (string) $data['cvv'] : null,
            'expiry' => isset($data['expiration']) ? (string) $data['expiration'] : null,
            'balance' => (float) $balance,
            'currency' => $cardCurrency,
            'status' => 'active',
        ];
    }

    /**
     * Fallback mock for local dev if no secret key is provided.
     */
    private function simulateCardCreation(string $currency, float $amount, string $billingName): array
    {
        $cardNumber = '4' . random_int(100, 999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999);
        $cvv = str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);

        return [
            'ok' => true,
            'message' => 'Simulated card created.',
            'data' => [
                'card_id' => 'sim_' . bin2hex(random_bytes(6)),
                'card_number' => $cardNumber,
                'cvv' => $cvv,
                'expiry' => now()->addYears(2)->format('m/y'),
                'balance' => $amount,
                'currency' => strtoupper($currency),
                'status' => 'active',
            ],
        ];
    }
}
