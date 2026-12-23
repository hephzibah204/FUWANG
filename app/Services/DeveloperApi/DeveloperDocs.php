<?php

namespace App\Services\DeveloperApi;

/**
 * Single source for the rich developer documentation.
 *
 * Every developer endpoint is defined once here with its request,
 * success response and error example. The docs page and the markdown
 * integration guide both render from these definitions, and the code
 * samples (curl, PHP, Node, Python) are generated from the same
 * payload, so the four languages can never drift apart.
 *
 * No supplier is ever named here: developers see Fuwa only.
 */
class DeveloperDocs
{
    public const VERSION = '1.2.0';

    public static function consent(): array
    {
        return [
            'obtained' => true,
            'method' => 'online_checkbox',
            'timestamp' => '2026-12-23T10:15:00Z',
        ];
    }

    private static function identity(array $fields): array
    {
        return array_merge($fields, [
            'consent' => self::consent(),
            'reason' => 'kycVerification',
        ]);
    }

    private static function ok(string $message, array $data, int $chargedKobo = 8000): array
    {
        return [
            'status' => true,
            'message' => $message,
            'id' => 'vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
            'result_id' => 123,
            'reference_id' => 'VRF-9F81A2B3C4D5E6F7',
            'amount_charged_kobo' => $chargedKobo,
            'currency' => 'NGN',
            'balance_after_kobo' => 220980,
            'data' => $data,
        ];
    }

    private static function err(string $code, string $message): array
    {
        return [
            'status' => false,
            'message' => $message,
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => 'req_01JXYZABCDEF',
            ],
        ];
    }

    /** @return array<int,array> Endpoint definitions grouped in display order. */
    public static function endpoints(): array
    {
        $person = [
            'firstname' => 'Ada', 'lastname' => 'Developer',
            'date_of_birth' => '1992-08-14', 'gender' => 'f',
            'phone' => '08012345678',
        ];

        return [
            // ---- Account ----
            ['group' => 'Account', 'name' => 'Account and Balance', 'method' => 'GET', 'path' => '/me',
                'summary' => 'Your account profile and live wallet balance. Free, works at any balance. Use it as a health check after creating a key.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => ['id' => 42, 'name' => 'Ada Developer', 'email' => 'ada@example.com', 'balance_kobo' => 228980, 'currency' => 'NGN', 'api_access_status' => 'approved']],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],
            ['group' => 'Account', 'name' => 'Revoke Current Key', 'method' => 'DELETE', 'path' => '/auth/token',
                'summary' => 'Revokes the exact key used for this call, immediately. Other keys keep working. Use it when a key may have leaked.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'message' => 'Token revoked.'],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],

            // ---- Identity ----
            ['group' => 'Identity Verification', 'name' => 'NIN Verification', 'method' => 'POST', 'path' => '/verifications/nin',
                'summary' => 'Verifies a NIN and returns the full record with photo, plus a premium slip download. Mode phone looks up the identity linked to a phone number and never returns a NIN. Failed checks are refunded in full.',
                'price_key' => 'developer_api_nin_price',
                'request' => self::identity(['number' => '12345678901', 'mode' => 'nin']),
                'response' => self::ok('NIN verified.', array_merge($person, ['nin' => '12345678901', 'photo' => '<base64 jpeg>'])),
                'error' => [404, self::err('not_found', 'No record found for the supplied NIN.')],
                'notes' => 'mode is nin or phone. There is no name or date-of-birth reverse lookup.'],
            ['group' => 'Identity Verification', 'name' => 'BVN Verification', 'method' => 'POST', 'path' => '/verifications/bvn',
                'summary' => 'Verifies a BVN. Basic returns names, date of birth and phone. Premium returns the full record with photo, address and enrolment details.',
                'price_key' => 'developer_api_bvn_basic_price',
                'request' => self::identity(['number' => '12345678901', 'type' => 'basic']),
                'response' => self::ok('BVN verified.', array_merge($person, ['bvn' => '12345678901']), 10000),
                'error' => [404, self::err('not_found', 'No record found for the supplied BVN.')],
                'notes' => 'type is basic or premium. Premium is charged at the BVN Premium rate in the pricing table.'],
            ['group' => 'Identity Verification', 'name' => 'NIN Validation', 'method' => 'POST', 'path' => '/verifications/validation',
                'summary' => 'Submits an NIN record for validation or correction review. Asynchronous: submit returns 202, then poll with mode status or listen for the validation webhook.',
                'price_key' => 'developer_api_nin_validation_price',
                'request' => self::identity(['number' => '12345678901', 'validation_reason' => 'Incorrect name spelling', 'mode' => 'submit']),
                'response' => ['status' => true, 'message' => 'Validation submitted.', 'id' => 'vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'reference_id' => 'VAL-9F81A2B3C4D5E6F7', 'amount_charged_kobo' => 50000, 'currency' => 'NGN', 'balance_after_kobo' => 178980, 'data' => ['nin' => '12345678901', 'status' => 'waiting_for_review']],
                'error' => [422, self::err('consent_required', 'Consent and a statutory reason are required.')],
                'notes' => 'mode status with the same number checks progress and is never charged again.'],
            ['group' => 'Identity Verification', 'name' => 'IPE Clearance', 'method' => 'POST', 'path' => '/verifications/clearance',
                'summary' => 'Submits a tracking ID for IPE clearance. Only a cleared result returns a new tracking ID. Asynchronous: submit returns 202, then poll with mode status or listen for the clearance webhook.',
                'price_key' => 'developer_api_ipe_clearance_price',
                'request' => self::identity(['tracking_id' => '1234567890123456', 'mode' => 'submit']),
                'response' => ['status' => true, 'message' => 'IPE clearance submitted.', 'id' => 'vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'reference_id' => 'CLR-9F81A2B3C4D5E6F7', 'amount_charged_kobo' => 70000, 'currency' => 'NGN', 'balance_after_kobo' => 158980, 'data' => ['tracking_id' => '1234567890123456', 'status' => 'waiting_for_review']],
                'error' => [409, self::err('duplicate_in_progress', 'A clearance for this tracking ID is already in progress.')],
                'notes' => '/verifications/ipe is an alias accepting the identical payload.'],
            ['group' => 'Identity Verification', 'name' => 'CAC Business Verification', 'method' => 'POST', 'path' => '/verifications/cac',
                'summary' => 'Verifies a registered business by RC number: company name, type, status, address and registration date.',
                'price_key' => 'developer_api_cac_price',
                'request' => self::identity(['rc_number' => 'RC1234567']),
                'response' => self::ok('Business verified.', ['company_name' => 'Example Ltd', 'rc_number' => 'RC1234567', 'status' => 'active', 'registration_date' => '2019-05-01'], 30000),
                'error' => [404, self::err('not_found', 'No business found for the supplied RC number.')]],
            ['group' => 'Identity Verification', 'name' => 'TIN Verification', 'method' => 'POST', 'path' => '/verifications/tin',
                'summary' => 'Verifies a Tax Identification Number and returns the registered taxpayer name.',
                'price_key' => 'developer_api_tin_price',
                'request' => self::identity(['number' => '12345678-0001']),
                'response' => self::ok('TIN verified.', ['tin' => '12345678-0001', 'name' => 'Example Ltd'], 20000),
                'error' => [404, self::err('not_found', 'No record found for the supplied TIN.')]],
            ['group' => 'Identity Verification', 'name' => "Driver's Licence Verification", 'method' => 'POST', 'path' => '/verifications/drivers-licence',
                'summary' => "Verifies a driver's licence number: holder names, date of birth, class, expiry and photo.",
                'price_key' => 'developer_api_drivers_license_price',
                'request' => self::identity(['license_number' => 'ABC123456789']),
                'response' => self::ok('Licence verified.', array_merge($person, ['license_number' => 'ABC123456789', 'class' => 'B', 'expiry_date' => '2028-01-31']), 20000),
                'error' => [404, self::err('not_found', 'No record found for the supplied licence number.')]],
            ['group' => 'Identity Verification', 'name' => "Voter's Card Verification", 'method' => 'POST', 'path' => '/verifications/voters-card',
                'summary' => "Verifies a voter's card by VIN: holder names, date of birth, polling unit, LGA and state.",
                'price_key' => 'developer_api_voters_card_price',
                'request' => self::identity(['vin' => '1234567890123456789']),
                'response' => self::ok('Voter card verified.', array_merge($person, ['vin' => '1234567890123456789', 'polling_unit' => 'PU 001', 'state' => 'Lagos']), 15000),
                'error' => [404, self::err('not_found', 'No record found for the supplied VIN.')]],
            ['group' => 'Identity Verification', 'name' => 'Phone Identity Lookup', 'method' => 'POST', 'path' => '/verifications/phone',
                'summary' => 'Identifies the person linked to a phone number: names and date of birth. It never returns a NIN or BVN.',
                'price_key' => 'developer_api_phone_price',
                'request' => self::identity(['phone' => '08012345678']),
                'response' => self::ok('Phone verified.', ['firstname' => 'Ada', 'lastname' => 'Developer', 'date_of_birth' => '1992-08-14', 'phone' => '08012345678'], 10000),
                'error' => [404, self::err('not_found', 'No identity found for the supplied phone number.')]],
            ['group' => 'Identity Verification', 'name' => 'NIN by Share Code', 'method' => 'POST', 'path' => '/verifications/share-code',
                'summary' => 'Full NIN record using the 6-character share code the subject generates, with premium slip. The share code itself is the subject consent.',
                'price_key' => 'developer_api_share_code_price',
                'request' => self::identity(['share_code' => 'ABC123']),
                'response' => self::ok('NIN verified.', array_merge($person, ['nin' => '12345678901', 'photo' => '<base64 jpeg>'])),
                'error' => [404, self::err('not_found', 'Share code is invalid or expired.')],
                'notes' => 'Share codes expire quickly. Ask the subject to generate a fresh code if this returns not_found.'],
            ['group' => 'Identity Verification', 'name' => 'Selfie NIN Verification', 'method' => 'POST', 'path' => '/verifications/selfie',
                'summary' => 'Matches a live selfie against the NIN record photo. Both the NIN and the selfie are required; the selfie acts as consent.',
                'price_key' => 'developer_api_selfie_price',
                'request' => self::identity(['nin' => '12345678901', 'selfie' => '<base64 image>']),
                'response' => self::ok('NIN verified.', array_merge($person, ['nin' => '12345678901', 'face_match' => true, 'confidence' => 0.97]), 15000),
                'error' => [422, self::err('face_mismatch', 'The selfie does not match the record photo.')]],

            // ---- Results and reconciliation ----
            ['group' => 'Results and Reconciliation', 'name' => 'List Verifications', 'method' => 'GET', 'path' => '/verifications?limit=20',
                'summary' => 'Your verification results, newest first, cursor paginated. Pass starting_after with the last id to fetch the next page.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['id' => 'vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'reference_id' => 'VRF-9F81A2B3C4D5E6F7', 'service' => 'nin', 'status' => 'successful', 'amount_charged_kobo' => 8000, 'created_at' => '2026-12-23T10:15:00Z']], 'has_more' => true, 'next_cursor' => 'vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f'],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'Get One Verification', 'method' => 'GET', 'path' => '/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
                'summary' => 'One of your results by its opaque id. This is the documented polling path for asynchronous jobs. Another account result and a missing result both return 404.',
                'price' => 'Free', 'request' => null,
                'response' => self::ok('Verification retrieved.', array_merge($person, ['nin' => '12345678901'])),
                'error' => [404, self::err('not_found', 'Verification not found.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'Erase One Verification', 'method' => 'DELETE', 'path' => '/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
                'summary' => 'Erases the personal data of one of your results now instead of at the 90-day retention limit. Reference, status and charge are kept for reconciliation.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'message' => 'Verification personal data erased.'],
                'error' => [404, self::err('not_found', 'Verification not found.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'NIN Slip PDF', 'method' => 'GET', 'path' => '/verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip',
                'summary' => 'Downloads the premium NIN slip PDF for a successful NIN, share-code or selfie result. The response is a PDF file, not JSON.',
                'price' => 'Free', 'request' => null,
                'response' => ['_raw' => 'application/pdf binary'],
                'error' => [404, self::err('not_found', 'Slip not available for this result.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'Verification Report PDF', 'method' => 'GET', 'path' => '/verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
                'summary' => 'Downloads the full verification report PDF for one of your results. The response is a PDF file, not JSON.',
                'price' => 'Free', 'request' => null,
                'response' => ['_raw' => 'application/pdf binary'],
                'error' => [404, self::err('not_found', 'Report not available for this result.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'List Charges', 'method' => 'GET', 'path' => '/charges?limit=20',
                'summary' => 'Your charge ledger, newest first, cursor paginated. Every debit and refund with the balance after it. This is your reconciliation record.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['id' => 'chg_01JXYZ', 'reference_id' => 'VRF-9F81A2B3C4D5E6F7', 'service' => 'nin', 'amount_kobo' => -8000, 'balance_after_kobo' => 220980, 'created_at' => '2026-12-23T10:15:00Z']], 'has_more' => false, 'next_cursor' => null],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],
            ['group' => 'Results and Reconciliation', 'name' => 'Request Logs', 'method' => 'GET', 'path' => '/request-logs?limit=20',
                'summary' => 'Your API request log: endpoint, status, latency and correlation id per call, cursor paginated. Quote the correlation id when you contact support.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['method' => 'POST', 'path' => '/api/v1/verifications/nin', 'status' => 200, 'latency_ms' => 842, 'correlation_id' => 'req_01JXYZABCDEF', 'created_at' => '2026-12-23T10:15:00Z']], 'has_more' => true, 'next_cursor' => '12345'],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],

            // ---- Webhooks ----
            ['group' => 'Webhooks', 'name' => 'Register Webhook', 'method' => 'POST', 'path' => '/webhooks',
                'summary' => 'Registers an HTTPS endpoint for events. The signing secret is shown once in this response; store it server-side.',
                'price' => 'Free',
                'request' => ['url' => 'https://example.com/fuwa/webhook', 'events' => ['clearance.completed', 'validation.completed', 'wallet.refunded', 'wallet.low_balance']],
                'response' => ['status' => true, 'data' => ['id' => 7, 'url' => 'https://example.com/fuwa/webhook', 'events' => ['clearance.completed', 'validation.completed', 'wallet.refunded', 'wallet.low_balance'], 'secret' => 'whsec_<shown once>']],
                'error' => [422, self::err('validation_failed', 'The url field must be a valid URL.')],
                'notes' => 'Events: clearance.completed, clearance.failed, validation.completed, validation.failed, wallet.refunded, wallet.low_balance. Use * for all.'],
            ['group' => 'Webhooks', 'name' => 'List Webhooks', 'method' => 'GET', 'path' => '/webhooks',
                'summary' => 'Your registered webhook endpoints. Secrets are never returned again.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['id' => 7, 'url' => 'https://example.com/fuwa/webhook', 'events' => ['*'], 'created_at' => '2026-12-23T10:15:00Z']]],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],
            ['group' => 'Webhooks', 'name' => 'Send Test Webhook', 'method' => 'POST', 'path' => '/webhooks/test',
                'summary' => 'Sends a signed test event to your endpoints so you can prove signature verification before going live.',
                'price' => 'Free', 'request' => ['event' => 'clearance.completed'],
                'response' => ['status' => true, 'message' => 'Test event queued.'],
                'error' => [404, self::err('not_found', 'No webhook endpoint registered.')]],
            ['group' => 'Webhooks', 'name' => 'Delete Webhook', 'method' => 'DELETE', 'path' => '/webhooks/7',
                'summary' => 'Deletes one of your webhook endpoints. Deliveries to it stop immediately.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'message' => 'Webhook deleted.'],
                'error' => [404, self::err('not_found', 'Webhook not found.')]],

            // ---- Legal ----
            ['group' => 'Legal Documents', 'name' => 'Legal Catalogue', 'method' => 'GET', 'path' => '/legal/catalog',
                'summary' => 'Every legal document type you can order, with its current price.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['document_type' => 'affidavit', 'name' => 'Affidavit', 'price_kobo' => 500000]]],
                'error' => [401, self::err('unauthenticated', 'Invalid or revoked API key.')]],
            ['group' => 'Legal Documents', 'name' => 'One Legal Document', 'method' => 'GET', 'path' => '/legal/catalog/affidavit',
                'summary' => 'One legal document type: what it is, what details it needs and its price.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => ['document_type' => 'affidavit', 'name' => 'Affidavit', 'price_kobo' => 500000, 'required_fields' => ['full_name', 'purpose']]],
                'error' => [404, self::err('not_found', 'Document type not found.')]],
            ['group' => 'Legal Documents', 'name' => 'Legal Pricing', 'method' => 'GET', 'path' => '/legal/pricing/affidavit',
                'summary' => 'Current price for one legal document type, in kobo.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => ['document_type' => 'affidavit', 'price_kobo' => 500000, 'currency' => 'NGN']],
                'error' => [404, self::err('not_found', 'Document type not found.')]],

            // ---- VTU ----
            ['group' => 'VTU and Bills', 'name' => 'VTU Catalogue', 'method' => 'GET', 'path' => '/vtu/catalog/vtu_data',
                'summary' => 'Product codes and prices for vtu_data, vtu_cable_tv, vtu_electricity or vtu_epin. Use the returned code as plan_id or variation_code when buying.',
                'price' => 'Free', 'request' => null,
                'response' => ['status' => true, 'data' => [['code' => '101', 'name' => '1GB 30 days', 'network' => 'MTN', 'price' => 500]]],
                'error' => [404, self::err('not_found', 'Unknown service type.')]],
            ['group' => 'VTU and Bills', 'name' => 'Buy Airtime', 'method' => 'POST', 'path' => '/vtu/airtime',
                'summary' => 'Buys airtime from your wallet at your developer discount. Minimum ₦50. request_id makes the purchase idempotent.',
                'price' => 'Face value less discount',
                'request' => ['network' => 'MTN', 'amount' => 100, 'phone' => '08012345678', 'request_id' => 'order-1001'],
                'response' => ['status' => true, 'message' => 'Airtime purchase successful.', 'reference' => 'VTU-20261223-0001', 'amount_charged_kobo' => 9800, 'currency' => 'NGN', 'balance_after_kobo' => 219180],
                'error' => [402, self::err('fund_not_sufficient', 'Insufficient wallet balance.')],
                'notes' => 'network is MTN, GLO, AIRTEL or 9MOBILE.'],
            ['group' => 'VTU and Bills', 'name' => 'Buy Data', 'method' => 'POST', 'path' => '/vtu/data',
                'summary' => 'Buys a data plan from the catalogue. plan_id and amount must match a catalogue entry.',
                'price' => 'Face value less discount',
                'request' => ['network' => 'MTN', 'plan_id' => '101', 'amount' => 500, 'phone' => '08012345678', 'request_id' => 'order-1002'],
                'response' => ['status' => true, 'message' => 'Data purchase successful.', 'reference' => 'VTU-20261223-0002', 'amount_charged_kobo' => 49000, 'currency' => 'NGN', 'balance_after_kobo' => 170180],
                'error' => [422, self::err('validation_failed', 'The selected plan is not available for this network.')]],
            ['group' => 'VTU and Bills', 'name' => 'Validate Cable Customer', 'method' => 'POST', 'path' => '/vtu/cable/validate',
                'summary' => 'Verifies a smart card before payment and returns a validation_token, valid 15 minutes, that the cable purchase must include.',
                'price' => 'Free',
                'request' => ['serviceID' => 'dstv', 'smart_card_number' => '1212121212'],
                'response' => ['status' => true, 'message' => 'Customer verified.', 'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'customer' => ['name' => 'Ada Developer']],
                'error' => [404, self::err('not_found', 'Smart card number not recognised.')]],
            ['group' => 'VTU and Bills', 'name' => 'Pay Cable TV', 'method' => 'POST', 'path' => '/vtu/cable',
                'summary' => 'Pays a cable subscription. Validate first, then send the validation_token with the purchase.',
                'price' => 'Face value plus fee',
                'request' => ['serviceID' => 'dstv', 'variation_code' => 'padi', 'smart_card_number' => '1212121212', 'amount' => 5100, 'phone' => '08012345678', 'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'request_id' => 'order-1003'],
                'response' => ['status' => true, 'message' => 'Cable subscription successful.', 'reference' => 'VTU-20261223-0003', 'amount_charged_kobo' => 515000, 'currency' => 'NGN', 'balance_after_kobo' => 120180],
                'error' => [422, self::err('validation_token_expired', 'Validate the customer again and retry.')]],
            ['group' => 'VTU and Bills', 'name' => 'Validate Electricity Customer', 'method' => 'POST', 'path' => '/vtu/electricity/validate',
                'summary' => 'Verifies a meter before payment and returns a validation_token, valid 15 minutes, that the electricity purchase must include.',
                'price' => 'Free',
                'request' => ['serviceID' => 'ikeja-electric', 'variation_code' => 'prepaid', 'meter_number' => '04512345678'],
                'response' => ['status' => true, 'message' => 'Customer verified.', 'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'customer' => ['name' => 'Ada Developer']],
                'error' => [404, self::err('not_found', 'Meter number not recognised.')]],
            ['group' => 'VTU and Bills', 'name' => 'Pay Electricity', 'method' => 'POST', 'path' => '/vtu/electricity',
                'summary' => 'Pays an electricity bill. Validate first, then send the validation_token with the purchase. Prepaid meters return a token in the response.',
                'price' => 'Face value plus fee',
                'request' => ['serviceID' => 'ikeja-electric', 'variation_code' => 'prepaid', 'meter_number' => '04512345678', 'amount' => 2000, 'phone' => '08012345678', 'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f', 'request_id' => 'order-1004'],
                'response' => ['status' => true, 'message' => 'Electricity purchase successful.', 'reference' => 'VTU-20261223-0004', 'token' => '1234-5678-9012-3456-7890', 'amount_charged_kobo' => 205000, 'currency' => 'NGN', 'balance_after_kobo' => 95180],
                'error' => [402, self::err('fund_not_sufficient', 'Insufficient wallet balance.')]],
        ];
    }

    public static function grouped(): array
    {
        $groups = [];
        foreach (self::endpoints() as $endpoint) {
            $groups[$endpoint['group']][] = $endpoint;
        }

        return $groups;
    }

    public static function changelog(): array
    {
        return [
            ['version' => '1.2.0', 'date' => '2026-12-23', 'items' => [
                'Consent and statutory reason are required on every verification call; calls without them are rejected 422 before any debit.',
                'Verification personal data is erased after 90 days; DELETE /verifications/{id} erases sooner.',
                'Per-key daily spend caps and abuse velocity protection.',
            ]],
            ['version' => '1.1.0', 'date' => '2026-12-23', 'items' => [
                'Reconciliation: GET /verifications, GET /charges and GET /request-logs with cursor pagination.',
                'Every billable response carries amount_charged_kobo, currency and balance_after_kobo; GET /me returns balance_kobo.',
                'Opaque vrf_ result ids; missing and not-yours both return 404.',
                'Key rotation with 24-hour grace, scoped keys and IP allowlists.',
            ]],
            ['version' => '1.0.0', 'date' => '2026-12-22', 'items' => [
                'Signed webhooks, nx_test_ test keys with deterministic sandbox results, single error envelope.',
                'Identity endpoints: CAC, TIN, driver licence, voter card, phone, share code and selfie join NIN, BVN, validation and IPE clearance.',
                'Developer NIN price set to ₦80.',
            ]],
        ];
    }

    public static function errorTable(): array
    {
        return [
            [400, 'bad_request', 'The request body is malformed.'],
            [401, 'unauthenticated', 'Key missing, invalid, expired or revoked.'],
            [402, 'fund_not_sufficient', 'Wallet balance below the minimum or the price. Fund and retry; the key is not suspended.'],
            [403, 'api_access_denied / insufficient_scope / ip_not_allowed', 'Access not approved yet, key scope too narrow, or caller IP not on the allowlist.'],
            [404, 'not_found', 'No record, or a result that is not yours.'],
            [409, 'duplicate_in_progress / idempotency_conflict', 'Same job already running, or an Idempotency-Key reused with a different payload.'],
            [422, 'validation_failed / consent_required', 'Field validation failed, or consent and reason missing. Nothing was debited.'],
            [429, 'rate_limited / spend_cap_exceeded', 'Slow down and honour Retry-After, or the key daily spend cap is reached.'],
            [502, 'provider_error', 'The check could not be completed. Any debit is refunded in full.'],
            [503, 'service_unavailable', 'Temporarily unavailable. Retry with backoff.'],
        ];
    }

    // ---- Code sample generators ----

    public static function samples(array $endpoint, string $baseUrl): array
    {
        return [
            'curl' => self::curl($endpoint, $baseUrl),
            'php' => self::php($endpoint, $baseUrl),
            'node' => self::node($endpoint, $baseUrl),
            'python' => self::python($endpoint, $baseUrl),
        ];
    }

    private static function jsonBody(array $endpoint): ?string
    {
        if ($endpoint['request'] === null) {
            return null;
        }

        return json_encode($endpoint['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private static function curl(array $e, string $base): string
    {
        $lines = ['curl -X ' . $e['method'] . ' "' . $base . $e['path'] . '" \\',
            '  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \\',
            '  -H "Accept: application/json"'];
        if ($e['method'] === 'POST') {
            $lines[2] .= ' \\';
            $lines[] = '  -H "Content-Type: application/json" \\';
            $lines[] = '  -H "Idempotency-Key: order-1001" \\';
            $lines[] = "  -d '" . self::jsonBody($e) . "'";
        }

        return implode("\n", $lines);
    }

    private static function php(array $e, string $base): string
    {
        $body = self::jsonBody($e);
        $code = "<?php\n\$ch = curl_init('{$base}{$e['path']}');\ncurl_setopt_array(\$ch, [\n"
            . "    CURLOPT_RETURNTRANSFER => true,\n"
            . "    CURLOPT_CUSTOMREQUEST => '{$e['method']}',\n"
            . "    CURLOPT_HTTPHEADER => [\n"
            . "        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),\n"
            . "        'Accept: application/json',\n";
        if ($body !== null) {
            $code .= "        'Content-Type: application/json',\n        'Idempotency-Key: order-1001',\n    ],\n"
                . "    CURLOPT_POSTFIELDS => json_encode(" . var_export($e['request'], true) . "),\n";
        } else {
            $code .= "    ],\n";
        }
        $code .= "]);\n\$response = curl_exec(\$ch);\n\$status = curl_getinfo(\$ch, CURLINFO_RESPONSE_CODE);\n"
            . "curl_close(\$ch);\n\$data = json_decode(\$response, true);\n";

        return $code;
    }

    private static function node(array $e, string $base): string
    {
        $body = self::jsonBody($e);
        $code = "const response = await fetch('{$base}{$e['path']}', {\n  method: '{$e['method']}',\n  headers: {\n"
            . "    Authorization: `Bearer \${process.env.FUWA_API_KEY}`,\n    Accept: 'application/json',\n";
        if ($body !== null) {
            $code .= "    'Content-Type': 'application/json',\n    'Idempotency-Key': 'order-1001',\n  },\n  body: JSON.stringify("
                . json_encode($e['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "),\n";
        } else {
            $code .= "  },\n";
        }
        $code .= "});\nconst data = await response.json();\n";

        return $code;
    }

    private static function python(array $e, string $base): string
    {
        $body = self::jsonBody($e);
        $code = "import os, requests\n\nresponse = requests.request(\n    '{$e['method']}',\n    '{$base}{$e['path']}',\n"
            . "    headers={\n        'Authorization': f\"Bearer {os.environ['FUWA_API_KEY']}\",\n        'Accept': 'application/json',\n";
        if ($body !== null) {
            $py = str_replace(['true', 'false', 'null'], ['True', 'False', 'None'], $body);
            $code .= "        'Idempotency-Key': 'order-1001',\n    },\n    json={$py},\n";
        } else {
            $code .= "    },\n";
        }
        $code .= ")\ndata = response.json()\n";

        return $code;
    }

    /** Signature verification samples for webhook receivers. */
    public static function webhookVerifySamples(): array
    {
        return [
            'php' => <<<'PHP'
<?php
// $rawBody is the exact request body, $secret your whsec_ secret.
$header = $_SERVER['HTTP_X_FUWA_SIGNATURE'] ?? '';
parse_str(str_replace(',', '&', $header), $parts);
$expected = hash_hmac('sha256', $parts['t'] . '.' . $rawBody, $secret);
if (!hash_equals($expected, $parts['v1'] ?? '')) {
    http_response_code(401);
    exit;
}
$event = json_decode($rawBody, true);
PHP,
            'node' => <<<'JS'
import crypto from 'node:crypto';

// rawBody must be the exact request body string.
const [tPart, vPart] = req.headers['x-fuwa-signature'].split(',');
const t = tPart.split('=')[1];
const expected = crypto.createHmac('sha256', secret)
  .update(`${t}.${rawBody}`).digest('hex');
if (!crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(vPart.split('=')[1]))) {
  return res.status(401).end();
}
const event = JSON.parse(rawBody);
JS,
            'python' => <<<'PY'
import hashlib, hmac

# raw_body must be the exact request body bytes.
parts = dict(p.split('=', 1) for p in request.headers['X-Fuwa-Signature'].split(','))
expected = hmac.new(secret.encode(), parts['t'].encode() + b'.' + raw_body, hashlib.sha256).hexdigest()
if not hmac.compare_digest(expected, parts['v1']):
    abort(401)
event = request.get_json()
PY,
        ];
    }
}
