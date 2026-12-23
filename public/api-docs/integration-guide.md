# Developer API Documentation & Integration Guide

Welcome to the Fuwa.NG Developer API. This guide covers authentication, wallet billing, the endpoint reference and working code examples.

**Base URL:** `https://fuwa.ng/api/v1`

## 1. Authentication

The API uses **Bearer API keys**. You apply for API access from your dashboard (regular users: Developer Portal; enrollment agents: Agency Dashboard, Developer API). Once your application is approved, generate a key. Keys look like `nx_...` and are shown only once, at creation. Store yours server-side and never expose it in browser or mobile code.

Until your access is approved, authenticated calls return `403` with `error: api_access_denied` and an `access_status` field (`none`, `pending` or `rejected`).

### 1.1 Using the token

Pass the token on every request:

`Authorization: Bearer <redacted>`

You can revoke the current token at any time with `DELETE /api/v1/auth/token`, and list your account with `GET /api/v1/me`. These housekeeping calls work at any wallet balance.

### 1.2 Wallet balance enforcement

Billable calls are charged to your Fuwa wallet. For billable (POST) calls, your wallet must hold at least the minimum balance (default ₦100, shown in your developer dashboard). If it does not, the API returns HTTP `402 Payment Required`:

```json
{
  "status": false,
  "message": "Insufficient wallet balance. Please fund your account to continue using the API.",
  "error": "fund_not_sufficient",
  "minimum": 100
}
```

Your key is **not** suspended or revoked when this happens. Fund your wallet and retry. Read calls (GET) and token housekeeping (DELETE) are never blocked by balance.

If a billable call fails after your wallet is debited (for example, a provider error), the debit is refunded automatically.

## 2. Endpoint Reference

### 2.1 Account
- **GET /api/v1/me**: Your account profile.
- **DELETE /api/v1/auth/token**: Revoke the token used for the call.

### 2.2 Identity Verification
- **POST /api/v1/verifications/nin**: Verify a NIN. Body: `number` and `mode` (`nin`, `phone`, or `demographic`; demographic mode also takes `firstname`, `lastname`, `dob`, `gender`).
- **POST /api/v1/verifications/bvn**: Verify a BVN. Body: `number` and `type` (`basic` or `premium`).
- **POST /api/v1/verifications/validation**: Submit or check an NIN validation. Body: `number`, optional `validation_reason`, `mode` (`submit` or `status`).
- **POST /api/v1/verifications/clearance**: Submit or check an IPE clearance. Body: `tracking_id`, `mode` (`submit` or `status`). `/api/v1/verifications/ipe` is an alias.
- **GET /api/v1/verifications/{id}**: Fetch one of your earlier verification results.
- **GET /api/v1/verifications/nin/slip/{id}/{type}**: Download the NIN slip PDF for a result.
- **GET /api/v1/verifications/report/{id}**: Download the verification report PDF for a result.

### 2.3 VTU & Bill Payments

Every purchase call must carry a unique idempotency reference: either an `Idempotency-Key` header or a `request_id` field in the body. Repeating a purchase with the same reference will not double-charge you.

- **GET /api/v1/vtu/catalog/{serviceType}**: Product codes and prices for `vtu_data`, `vtu_cable_tv`, `vtu_electricity` or `vtu_epin`. Use the returned `code` values as `plan_id` or `variation_code` when buying.
- **POST /api/v1/vtu/airtime**: Body: `network` (`MTN`, `GLO`, `AIRTEL` or `9MOBILE`), `amount` (min ₦50), `phone` (11 digits).
- **POST /api/v1/vtu/data**: Body: `network`, `plan_id` (from the catalogue), `amount`, `phone`.
- **POST /api/v1/vtu/cable/validate**: Body: `serviceID`, `smart_card_number`. Returns a `validation_token` valid for 15 minutes.
- **POST /api/v1/vtu/cable**: Body: `serviceID`, `variation_code` (from the catalogue), `smart_card_number`, `amount` (min ₦100), `phone`, and the `validation_token` from the validate call.
- **POST /api/v1/vtu/electricity/validate**: Body: `serviceID`, `variation_code` (meter type, e.g. `prepaid`), `meter_number`. Returns a `validation_token` valid for 15 minutes.
- **POST /api/v1/vtu/electricity**: Body: `serviceID`, `variation_code`, `meter_number`, `amount` (min ₦500), `phone`, and the `validation_token` from the validate call.

### 2.4 Legal Documents Catalogue
- **GET /api/v1/legal/catalog**: All legal document types and prices.
- **GET /api/v1/legal/catalog/{documentType}**: One document type.
- **GET /api/v1/legal/pricing/{documentType}**: Price for one document type.

Identity services also include CAC (`POST /api/v1/verifications/cac`, `rc_number`), TIN (`/verifications/tin`, `number`), driver's licence (`/verifications/drivers-licence`, `license_number`), voter's card (`/verifications/voters-card`, `vin`), phone lookup (`/verifications/phone`, `phone`), NIN by share code (`/verifications/share-code`, `share_code`) and selfie NIN (`/verifications/selfie`, `nin` + base64 `selfie`).

For full request and response schemas, use the OpenAPI 3.0 specification at `/api-docs/openapi.yaml`, the documentation page in your dashboard, or the downloadable Postman collection.

## 3. Code Examples

### Python (using `requests`)
```python
import requests

url = "https://fuwa.ng/api/v1/vtu/airtime"
headers = {
    "Authorization": "Bearer YOUR_API_TOKEN",
    "Content-Type": "application/json"
}
payload = {
    "network": "MTN",
    "amount": 1000,
    "phone": "08012345678",
    "request_id": "order-1001"
}

response = requests.post(url, json=payload, headers=headers)
print(response.json())
```

### Node.js (using `axios`)
```javascript
const axios = require('axios');

async function buyAirtime() {
  try {
    const response = await axios.post('https://fuwa.ng/api/v1/vtu/airtime', {
      network: 'MTN',
      amount: 1000,
      phone: '08012345678',
      request_id: 'order-1001'
    }, {
      headers: {
        'Authorization': 'Bearer YOUR_API_TOKEN'
      }
    });
    console.log(response.data);
  } catch (error) {
    if (error.response && error.response.status === 402) {
      console.error("Error: fund_not_sufficient - fund your wallet and retry");
    }
  }
}
buyAirtime();
```

### PHP (using `cURL`)
```php
<?php
$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => "https://fuwa.ng/api/v1/vtu/airtime",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode([
        "network" => "MTN",
        "amount" => 1000,
        "phone" => "08012345678",
        "request_id" => "order-1001"
    ]),
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer YOUR_API_TOKEN",
        "Content-Type: application/json"
    ],
]);

$response = curl_exec($ch);
curl_close($ch);
echo $response;
```

## 4. SDKs

There are no official SDK packages yet. Integrate with plain HTTPS requests from any language, and use the OpenAPI specification or the Postman collection from your developer dashboard to generate a client in your toolchain if you want one.

## 5. Best Practices & Error Handling

1. **Rate limiting**: 60 requests per minute per token by default. Responses carry `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` headers. Exceeding the limit returns `429 Too Many Requests`.
2. **Idempotency**: Always send a unique `request_id` (or `Idempotency-Key` header) on purchase calls, and reuse the same reference when retrying a timed-out request.
3. **HTTPS**: Send all traffic over HTTPS.
4. **HTTP status codes**:
   - `200 OK`: Success
   - `401 Unauthorized`: Missing, invalid, revoked or expired token
   - `402 Payment Required`: Wallet below the minimum for a billable call (`fund_not_sufficient`)
   - `403 Forbidden`: API access not approved (`api_access_denied`), an endpoint is disabled, or the record belongs to another account
   - `404 Not Found`: Unknown record or document type
   - `422 Unprocessable Entity`: Validation failed; the response lists the offending fields
   - `429 Too Many Requests`: Rate limit exceeded, or the same verification is already in progress
   - `503 Service Unavailable`: No active provider for the requested verification

## 6. Reconciliation, money and IDs

Every billable response carries `amount_charged_kobo` (integer kobo),
`currency: "NGN"` and `balance_after_kobo`. `GET /me` returns
`balance_kobo`. List endpoints use cursor pagination:
`GET /verifications?limit=20`, `GET /charges`, `GET /request-logs`;
pass `starting_after=<next_cursor>` while `has_more` is true.

Verification handles are opaque: use the `id` (`vrf_...`) returned on
creation and `GET /verifications/{id}` to poll. A record that is not
yours returns the same `404` as one that does not exist.

```bash
curl -H "Authorization: Bearer $FUWA_KEY" \
  "https://fuwa.ng/api/v1/charges?limit=20"
# {"status":true,"data":[{"id":"NINAPI-...","currency":"NGN",
#  "amount_charged_kobo":8000,"balance_after_kobo":228980}],"has_more":false}
```

## 7. Retries and idempotency

Send `Idempotency-Key: <uuid>` on every billable POST. On timeout or
`502`/`503`, retry with the **same** key and payload after exponential
backoff (1s, 2s, 4s, jitter); the original result replays with no
second debit. Same key with a different payload returns `409`. Never
retry `4xx` validation/auth errors without fixing the request. Respect
`Retry-After` on `429`.

## 8. Versioning policy and changelog

The API is versioned in the URL (`/api/v1`). Additive changes (new
fields/endpoints) ship in place. Breaking changes get a new version;
removals are announced at least 90 days ahead with `Deprecation` and
`Sunset` response headers. Responses carry `X-API-Version`.

Changelog:
- 1.1.0 (2026-12-23): reconciliation lists, integer-kobo charge fields,
  opaque `vrf_` IDs, signed webhooks, `nx_test_` test keys, scoped keys
  with IP allowlist and rotation grace, request log endpoint.
- 1.0.0: initial developer API.

## 9. Consent, retention and abuse limits (1.2.0)

Every identity/verification POST (`nin`, `bvn`, `cac`, `tin`,
`drivers-licence`, `voters-card`, `phone`, `share-code`, `selfie`,
`clearance`/`ipe` and `validation` submissions) must carry your
attestation that the data subject consented, plus a statutory reason.
Status polls (`mode: "status"`) are exempt. Without it the call is
rejected `422 consent_required` before any debit — test keys enforce
the same shape.

```json
{
  "number": "12345678901",
  "mode": "nin",
  "reason": "kycVerification",
  "consent": {
    "obtained": true,
    "method": "online_checkbox",
    "timestamp": "2026-12-23T09:30:00+01:00"
  }
}
```

`reason` is one of `financialProducts`, `accountOpening`,
`kycVerification`, `creditAssessment`, `fraudPrevention`,
`regulatoryCompliance`, `employmentScreening`, `tenantScreening`,
`insuranceUnderwriting`, `ageVerification`. `consent.method` is one of
`in_person`, `online_checkbox`, `signed_form`, `otp`, `ussd`,
`voice_recording`, `written`. The attestation is passed to the
verification provider and logged on the result and your request log.
Applying for API access requires accepting the Developer Terms and
Data Processing Agreement; acceptance is stored with its version.

Retention: verification personal data (payload, photo, identifier) is
erased automatically 90 days after creation; reference, status and
charge are kept for reconciliation. Erase sooner, owner-only, with
`DELETE /verifications/{id}` (another account's record returns `404`).

Abuse limits: each key has a daily spend cap (default ₦50,000/day;
set your own per key in the developer portal, `0` = unlimited).
Exceeding it returns `429 spend_cap_exceeded` before any debit and
resets at midnight. Repeated cap breaches, or the same identifier
being queried at extreme velocity across developers, suspends the
key (`403 token_suspended`) pending support review.

Changelog:
- 1.2.0 (2026-12-23): consent attestation + statutory reason required
  on verification POSTs, DPA/terms acceptance at application, 90-day
  retention with owner erasure endpoint, per-key daily spend cap,
  velocity detection and token suspension.
