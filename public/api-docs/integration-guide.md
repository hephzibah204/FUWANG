# Fuwa Developer API Documentation & Integration Guide

Version 1.2.0. Base URL: `https://fuwa.ng/api/v1`

## Quickstart
1. Apply for API access in the portal and accept the data-processing terms.
2. Create a test key (`nx_test_`) and run the NIN sample. No wallet debit.
3. Fund your wallet and create a live key (`nx_`). Keys are shown once; store server-side only.
4. Send consent and reason with every verification, plus an `Idempotency-Key` header.
5. Reconcile with `GET /charges` and register a webhook for async results.

## Authentication
Send `Authorization: Bearer nx_<YOUR_TOKEN>` on every request, from your backend only. Live keys start `nx_`, test keys `nx_test_`. Keys can be scoped, IP-allowlisted, rotated with a 24-hour grace period, and revoked instantly with `DELETE /auth/token`. Until access is approved, calls return `403 api_access_denied`. Billable calls need wallet balance; low balance returns `402 fund_not_sufficient` and never suspends the key.

## Consent and statutory reason
Every verification POST must carry `consent: {obtained: true, method, timestamp}` and a statutory `reason`. Without them: `422 consent_required` before any debit, test keys included. Methods: in_person, online_checkbox, signed_form, otp, ussd, voice_recording, written. Reasons: financialProducts, accountOpening, kycVerification, creditAssessment, fraudPrevention, regulatoryCompliance, employmentScreening, tenantScreening, insuranceUnderwriting, ageVerification. Personal data is erased after 90 days or sooner via `DELETE /verifications/{id}`.

## Test keys
`nx_test_` keys return deterministic live-shaped results, no debit, no balance gate. All-zero identifiers: 404 not_found. All-nines: 202 waiting_for_review. `51515151515`: 502 provider_error. Anything else valid: 200 verified sample.

## Idempotency
Send a unique `Idempotency-Key` on every billable POST. Same key and payload replays the original result without a second debit; same key with a different payload returns `409 idempotency_conflict`. Honoured 48 hours. Retry only 429, 502, 503 with backoff and the same key.

## Errors
One envelope: `{status: false, message, error: {code, message, request_id}}`. Code against `error.code`.

| HTTP | Code | Meaning |
|---|---|---|
| 400 | `bad_request` | The request body is malformed. |
| 401 | `unauthenticated` | Key missing, invalid, expired or revoked. |
| 402 | `fund_not_sufficient` | Wallet balance below the minimum or the price. Fund and retry; the key is not suspended. |
| 403 | `api_access_denied / insufficient_scope / ip_not_allowed` | Access not approved yet, key scope too narrow, or caller IP not on the allowlist. |
| 404 | `not_found` | No record, or a result that is not yours. |
| 409 | `duplicate_in_progress / idempotency_conflict` | Same job already running, or an Idempotency-Key reused with a different payload. |
| 422 | `validation_failed / consent_required` | Field validation failed, or consent and reason missing. Nothing was debited. |
| 429 | `rate_limited / spend_cap_exceeded` | Slow down and honour Retry-After, or the key daily spend cap is reached. |
| 502 | `provider_error` | The check could not be completed. Any debit is refunded in full. |
| 503 | `service_unavailable` | Temporarily unavailable. Retry with backoff. |

## Rate limits and spend caps
Default 60 requests/minute per key, with `X-RateLimit-*` headers and `Retry-After` on 429. Per-key daily spend cap defaults to ₦50,000; over it returns `429 spend_cap_exceeded` before debit. Refunds restore cap room.

## Pricing
NIN ₦80, share code ₦80, selfie ₦150, phone ₦100, BVN basic ₦100, BVN premium ₦500, validation ₦500, IPE clearance ₦700, CAC ₦300, TIN ₦200, driver licence ₦200, voter card ₦150. VTU at developer discount or fee. Your portal shows your exact rates, including any custom pricing. Money in responses is integer kobo. Failed checks are refunded in full.

## Endpoint reference

### Account

#### Account and Balance — `GET /me`
Your account profile and live wallet balance. Free, works at any balance. Use it as a health check after creating a key.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/me" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/me');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/me', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/me',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": {
        "id": 42,
        "name": "Ada Developer",
        "email": "ada@example.com",
        "balance_kobo": 228980,
        "currency": "NGN",
        "api_access_status": "approved"
    }
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Revoke Current Key — `DELETE /auth/token`
Revokes the exact key used for this call, immediately. Other keys keep working. Use it when a key may have leaked.

**Curl**
```bash
curl -X DELETE "https://fuwa.ng/api/v1/auth/token" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/auth/token');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'DELETE',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/auth/token', {
  method: 'DELETE',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'DELETE',
    'https://fuwa.ng/api/v1/auth/token',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Token revoked."
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

### Identity Verification

#### NIN Verification — `POST /verifications/nin`
Verifies a NIN and returns the full record with photo, plus a premium slip download. Mode phone looks up the identity linked to a phone number and never returns a NIN. Failed checks are refunded in full.
mode is nin or phone. There is no name or date-of-birth reverse lookup.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/nin" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "number": "12345678901",
    "mode": "nin",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/nin');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'number' => '12345678901',
  'mode' => 'nin',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/nin', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "number": "12345678901",
    "mode": "nin",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/nin',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "number": "12345678901",
    "mode": "nin",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "NIN verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 8000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "nin": "12345678901",
        "photo": "<base64 jpeg>"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No record found for the supplied NIN.",
    "error": {
        "code": "not_found",
        "message": "No record found for the supplied NIN.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### BVN Verification — `POST /verifications/bvn`
Verifies a BVN. Basic returns names, date of birth and phone. Premium returns the full record with photo, address and enrolment details.
type is basic or premium. Premium is charged at the BVN Premium rate in the pricing table.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/bvn" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "number": "12345678901",
    "type": "basic",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/bvn');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'number' => '12345678901',
  'type' => 'basic',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/bvn', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "number": "12345678901",
    "type": "basic",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/bvn',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "number": "12345678901",
    "type": "basic",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "BVN verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 10000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "bvn": "12345678901"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No record found for the supplied BVN.",
    "error": {
        "code": "not_found",
        "message": "No record found for the supplied BVN.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### NIN Validation — `POST /verifications/validation`
Submits an NIN record for validation or correction review. Asynchronous: submit returns 202, then poll with mode status or listen for the validation webhook.
mode status with the same number checks progress and is never charged again.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/validation" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "number": "12345678901",
    "validation_reason": "Incorrect name spelling",
    "mode": "submit",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/validation');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'number' => '12345678901',
  'validation_reason' => 'Incorrect name spelling',
  'mode' => 'submit',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/validation', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "number": "12345678901",
    "validation_reason": "Incorrect name spelling",
    "mode": "submit",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/validation',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "number": "12345678901",
    "validation_reason": "Incorrect name spelling",
    "mode": "submit",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Validation submitted.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "reference_id": "VAL-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 50000,
    "currency": "NGN",
    "balance_after_kobo": 178980,
    "data": {
        "nin": "12345678901",
        "status": "waiting_for_review"
    }
}
```

**Error 422**
```json
{
    "status": false,
    "message": "Consent and a statutory reason are required.",
    "error": {
        "code": "consent_required",
        "message": "Consent and a statutory reason are required.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### IPE Clearance — `POST /verifications/clearance`
Submits a tracking ID for IPE clearance. Only a cleared result returns a new tracking ID. Asynchronous: submit returns 202, then poll with mode status or listen for the clearance webhook.
/verifications/ipe is an alias accepting the identical payload.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/clearance" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "tracking_id": "1234567890123456",
    "mode": "submit",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/clearance');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'tracking_id' => '1234567890123456',
  'mode' => 'submit',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/clearance', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "tracking_id": "1234567890123456",
    "mode": "submit",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/clearance',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "tracking_id": "1234567890123456",
    "mode": "submit",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "IPE clearance submitted.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "reference_id": "CLR-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 70000,
    "currency": "NGN",
    "balance_after_kobo": 158980,
    "data": {
        "tracking_id": "1234567890123456",
        "status": "waiting_for_review"
    }
}
```

**Error 409**
```json
{
    "status": false,
    "message": "A clearance for this tracking ID is already in progress.",
    "error": {
        "code": "duplicate_in_progress",
        "message": "A clearance for this tracking ID is already in progress.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### CAC Business Verification — `POST /verifications/cac`
Verifies a registered business by RC number: company name, type, status, address and registration date.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/cac" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "rc_number": "RC1234567",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/cac');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'rc_number' => 'RC1234567',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/cac', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "rc_number": "RC1234567",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/cac',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "rc_number": "RC1234567",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Business verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 30000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "company_name": "Example Ltd",
        "rc_number": "RC1234567",
        "status": "active",
        "registration_date": "2019-05-01"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No business found for the supplied RC number.",
    "error": {
        "code": "not_found",
        "message": "No business found for the supplied RC number.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### TIN Verification — `POST /verifications/tin`
Verifies a Tax Identification Number and returns the registered taxpayer name.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/tin" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "number": "12345678-0001",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/tin');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'number' => '12345678-0001',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/tin', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "number": "12345678-0001",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/tin',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "number": "12345678-0001",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "TIN verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 20000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "tin": "12345678-0001",
        "name": "Example Ltd"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No record found for the supplied TIN.",
    "error": {
        "code": "not_found",
        "message": "No record found for the supplied TIN.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Driver's Licence Verification — `POST /verifications/drivers-licence`
Verifies a driver's licence number: holder names, date of birth, class, expiry and photo.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/drivers-licence" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "license_number": "ABC123456789",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/drivers-licence');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'license_number' => 'ABC123456789',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/drivers-licence', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "license_number": "ABC123456789",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/drivers-licence',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "license_number": "ABC123456789",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Licence verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 20000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "license_number": "ABC123456789",
        "class": "B",
        "expiry_date": "2028-01-31"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No record found for the supplied licence number.",
    "error": {
        "code": "not_found",
        "message": "No record found for the supplied licence number.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Voter's Card Verification — `POST /verifications/voters-card`
Verifies a voter's card by VIN: holder names, date of birth, polling unit, LGA and state.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/voters-card" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "vin": "1234567890123456789",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/voters-card');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'vin' => '1234567890123456789',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/voters-card', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "vin": "1234567890123456789",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/voters-card',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "vin": "1234567890123456789",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Voter card verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 15000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "vin": "1234567890123456789",
        "polling_unit": "PU 001",
        "state": "Lagos"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No record found for the supplied VIN.",
    "error": {
        "code": "not_found",
        "message": "No record found for the supplied VIN.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Phone Identity Lookup — `POST /verifications/phone`
Identifies the person linked to a phone number: names and date of birth. It never returns a NIN or BVN.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/phone" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "phone": "08012345678",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/phone');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'phone' => '08012345678',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/phone', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "phone": "08012345678",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/phone',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "phone": "08012345678",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Phone verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 10000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "phone": "08012345678"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No identity found for the supplied phone number.",
    "error": {
        "code": "not_found",
        "message": "No identity found for the supplied phone number.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### NIN by Share Code — `POST /verifications/share-code`
Full NIN record using the 6-character share code the subject generates, with premium slip. The share code itself is the subject consent.
Share codes expire quickly. Ask the subject to generate a fresh code if this returns not_found.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/share-code" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "share_code": "ABC123",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/share-code');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'share_code' => 'ABC123',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/share-code', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "share_code": "ABC123",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/share-code',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "share_code": "ABC123",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "NIN verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 8000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "nin": "12345678901",
        "photo": "<base64 jpeg>"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Share code is invalid or expired.",
    "error": {
        "code": "not_found",
        "message": "Share code is invalid or expired.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Selfie NIN Verification — `POST /verifications/selfie`
Matches a live selfie against the NIN record photo. Both the NIN and the selfie are required; the selfie acts as consent.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/verifications/selfie" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "nin": "12345678901",
    "selfie": "<base64 image>",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/selfie');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'nin' => '12345678901',
  'selfie' => '<base64 image>',
  'consent' => 
  array (
    'obtained' => true,
    'method' => 'online_checkbox',
    'timestamp' => '2026-12-23T10:15:00Z',
  ),
  'reason' => 'kycVerification',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/selfie', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "nin": "12345678901",
    "selfie": "<base64 image>",
    "consent": {
        "obtained": true,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/verifications/selfie',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "nin": "12345678901",
    "selfie": "<base64 image>",
    "consent": {
        "obtained": True,
        "method": "online_checkbox",
        "timestamp": "2026-12-23T10:15:00Z"
    },
    "reason": "kycVerification"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "NIN verified.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 15000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "nin": "12345678901",
        "face_match": true,
        "confidence": 0.97
    }
}
```

**Error 422**
```json
{
    "status": false,
    "message": "The selfie does not match the record photo.",
    "error": {
        "code": "face_mismatch",
        "message": "The selfie does not match the record photo.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

### Results and Reconciliation

#### List Verifications — `GET /verifications?limit=20`
Your verification results, newest first, cursor paginated. Pass starting_after with the last id to fetch the next page.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/verifications?limit=20" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications?limit=20');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications?limit=20', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/verifications?limit=20',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
            "reference_id": "VRF-9F81A2B3C4D5E6F7",
            "service": "nin",
            "status": "successful",
            "amount_charged_kobo": 8000,
            "created_at": "2026-12-23T10:15:00Z"
        }
    ],
    "has_more": true,
    "next_cursor": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f"
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Get One Verification — `GET /verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f`
One of your results by its opaque id. This is the documented polling path for asynchronous jobs. Another account result and a missing result both return 404.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Verification retrieved.",
    "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "result_id": 123,
    "reference_id": "VRF-9F81A2B3C4D5E6F7",
    "amount_charged_kobo": 8000,
    "currency": "NGN",
    "balance_after_kobo": 220980,
    "data": {
        "firstname": "Ada",
        "lastname": "Developer",
        "date_of_birth": "1992-08-14",
        "gender": "f",
        "phone": "08012345678",
        "nin": "12345678901"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Verification not found.",
    "error": {
        "code": "not_found",
        "message": "Verification not found.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Erase One Verification — `DELETE /verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f`
Erases the personal data of one of your results now instead of at the 90-day retention limit. Reference, status and charge are kept for reconciliation.

**Curl**
```bash
curl -X DELETE "https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'DELETE',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', {
  method: 'DELETE',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'DELETE',
    'https://fuwa.ng/api/v1/verifications/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Verification personal data erased."
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Verification not found.",
    "error": {
        "code": "not_found",
        "message": "Verification not found.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### NIN Slip PDF — `GET /verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip`
Downloads the premium NIN slip PDF for a successful NIN, share-code or selfie result. The response is a PDF file, not JSON.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/verifications/nin/slip/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f/premium_slip',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
application/pdf binary
```

**Error 404**
```json
{
    "status": false,
    "message": "Slip not available for this result.",
    "error": {
        "code": "not_found",
        "message": "Slip not available for this result.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Verification Report PDF — `GET /verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f`
Downloads the full verification report PDF for one of your results. The response is a PDF file, not JSON.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/verifications/report/vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
application/pdf binary
```

**Error 404**
```json
{
    "status": false,
    "message": "Report not available for this result.",
    "error": {
        "code": "not_found",
        "message": "Report not available for this result.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### List Charges — `GET /charges?limit=20`
Your charge ledger, newest first, cursor paginated. Every debit and refund with the balance after it. This is your reconciliation record.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/charges?limit=20" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/charges?limit=20');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/charges?limit=20', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/charges?limit=20',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "id": "chg_01JXYZ",
            "reference_id": "VRF-9F81A2B3C4D5E6F7",
            "service": "nin",
            "amount_kobo": -8000,
            "balance_after_kobo": 220980,
            "created_at": "2026-12-23T10:15:00Z"
        }
    ],
    "has_more": false,
    "next_cursor": null
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Request Logs — `GET /request-logs?limit=20`
Your API request log: endpoint, status, latency and correlation id per call, cursor paginated. Quote the correlation id when you contact support.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/request-logs?limit=20" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/request-logs?limit=20');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/request-logs?limit=20', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/request-logs?limit=20',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "method": "POST",
            "path": "/api/v1/verifications/nin",
            "status": 200,
            "latency_ms": 842,
            "correlation_id": "req_01JXYZABCDEF",
            "created_at": "2026-12-23T10:15:00Z"
        }
    ],
    "has_more": true,
    "next_cursor": "12345"
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

### Webhooks

#### Register Webhook — `POST /webhooks`
Registers an HTTPS endpoint for events. The signing secret is shown once in this response; store it server-side.
Events: clearance.completed, clearance.failed, validation.completed, validation.failed, wallet.refunded, wallet.low_balance. Use * for all.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/webhooks" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "url": "https://example.com/fuwa/webhook",
    "events": [
        "clearance.completed",
        "validation.completed",
        "wallet.refunded",
        "wallet.low_balance"
    ]
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/webhooks');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'url' => 'https://example.com/fuwa/webhook',
  'events' => 
  array (
    0 => 'clearance.completed',
    1 => 'validation.completed',
    2 => 'wallet.refunded',
    3 => 'wallet.low_balance',
  ),
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/webhooks', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "url": "https://example.com/fuwa/webhook",
    "events": [
        "clearance.completed",
        "validation.completed",
        "wallet.refunded",
        "wallet.low_balance"
    ]
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/webhooks',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "url": "https://example.com/fuwa/webhook",
    "events": [
        "clearance.completed",
        "validation.completed",
        "wallet.refunded",
        "wallet.low_balance"
    ]
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": {
        "id": 7,
        "url": "https://example.com/fuwa/webhook",
        "events": [
            "clearance.completed",
            "validation.completed",
            "wallet.refunded",
            "wallet.low_balance"
        ],
        "secret": "whsec_<shown once>"
    }
}
```

**Error 422**
```json
{
    "status": false,
    "message": "The url field must be a valid URL.",
    "error": {
        "code": "validation_failed",
        "message": "The url field must be a valid URL.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### List Webhooks — `GET /webhooks`
Your registered webhook endpoints. Secrets are never returned again.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/webhooks" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/webhooks');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/webhooks', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/webhooks',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "id": 7,
            "url": "https://example.com/fuwa/webhook",
            "events": [
                "*"
            ],
            "created_at": "2026-12-23T10:15:00Z"
        }
    ]
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Send Test Webhook — `POST /webhooks/test`
Sends a signed test event to your endpoints so you can prove signature verification before going live.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/webhooks/test" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "event": "clearance.completed"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/webhooks/test');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'event' => 'clearance.completed',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/webhooks/test', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "event": "clearance.completed"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/webhooks/test',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "event": "clearance.completed"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Test event queued."
}
```

**Error 404**
```json
{
    "status": false,
    "message": "No webhook endpoint registered.",
    "error": {
        "code": "not_found",
        "message": "No webhook endpoint registered.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Delete Webhook — `DELETE /webhooks/7`
Deletes one of your webhook endpoints. Deliveries to it stop immediately.

**Curl**
```bash
curl -X DELETE "https://fuwa.ng/api/v1/webhooks/7" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/webhooks/7');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'DELETE',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/webhooks/7', {
  method: 'DELETE',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'DELETE',
    'https://fuwa.ng/api/v1/webhooks/7',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Webhook deleted."
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Webhook not found.",
    "error": {
        "code": "not_found",
        "message": "Webhook not found.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

### Legal Documents

#### Legal Catalogue — `GET /legal/catalog`
Every legal document type you can order, with its current price.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/legal/catalog" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/legal/catalog');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/legal/catalog', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/legal/catalog',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "document_type": "affidavit",
            "name": "Affidavit",
            "price_kobo": 500000
        }
    ]
}
```

**Error 401**
```json
{
    "status": false,
    "message": "Invalid or revoked API key.",
    "error": {
        "code": "unauthenticated",
        "message": "Invalid or revoked API key.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### One Legal Document — `GET /legal/catalog/affidavit`
One legal document type: what it is, what details it needs and its price.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/legal/catalog/affidavit" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/legal/catalog/affidavit');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/legal/catalog/affidavit', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/legal/catalog/affidavit',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": {
        "document_type": "affidavit",
        "name": "Affidavit",
        "price_kobo": 500000,
        "required_fields": [
            "full_name",
            "purpose"
        ]
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Document type not found.",
    "error": {
        "code": "not_found",
        "message": "Document type not found.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Legal Pricing — `GET /legal/pricing/affidavit`
Current price for one legal document type, in kobo.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/legal/pricing/affidavit" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/legal/pricing/affidavit');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/legal/pricing/affidavit', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/legal/pricing/affidavit',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": {
        "document_type": "affidavit",
        "price_kobo": 500000,
        "currency": "NGN"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Document type not found.",
    "error": {
        "code": "not_found",
        "message": "Document type not found.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

### VTU and Bills

#### VTU Catalogue — `GET /vtu/catalog/vtu_data`
Product codes and prices for vtu_data, vtu_cable_tv, vtu_electricity or vtu_epin. Use the returned code as plan_id or variation_code when buying.

**Curl**
```bash
curl -X GET "https://fuwa.ng/api/v1/vtu/catalog/vtu_data" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json"
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/catalog/vtu_data');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
    ],
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/catalog/vtu_data', {
  method: 'GET',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
  },
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'GET',
    'https://fuwa.ng/api/v1/vtu/catalog/vtu_data',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
    },
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "data": [
        {
            "code": "101",
            "name": "1GB 30 days",
            "network": "MTN",
            "price": 500
        }
    ]
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Unknown service type.",
    "error": {
        "code": "not_found",
        "message": "Unknown service type.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Buy Airtime — `POST /vtu/airtime`
Buys airtime from your wallet at your developer discount. Minimum ₦50. request_id makes the purchase idempotent.
network is MTN, GLO, AIRTEL or 9MOBILE.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/airtime" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "network": "MTN",
    "amount": 100,
    "phone": "08012345678",
    "request_id": "order-1001"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/airtime');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'network' => 'MTN',
  'amount' => 100,
  'phone' => '08012345678',
  'request_id' => 'order-1001',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/airtime', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "network": "MTN",
    "amount": 100,
    "phone": "08012345678",
    "request_id": "order-1001"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/airtime',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "network": "MTN",
    "amount": 100,
    "phone": "08012345678",
    "request_id": "order-1001"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Airtime purchase successful.",
    "reference": "VTU-20261223-0001",
    "amount_charged_kobo": 9800,
    "currency": "NGN",
    "balance_after_kobo": 219180
}
```

**Error 402**
```json
{
    "status": false,
    "message": "Insufficient wallet balance.",
    "error": {
        "code": "fund_not_sufficient",
        "message": "Insufficient wallet balance.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Buy Data — `POST /vtu/data`
Buys a data plan from the catalogue. plan_id and amount must match a catalogue entry.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/data" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "network": "MTN",
    "plan_id": "101",
    "amount": 500,
    "phone": "08012345678",
    "request_id": "order-1002"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/data');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'network' => 'MTN',
  'plan_id' => '101',
  'amount' => 500,
  'phone' => '08012345678',
  'request_id' => 'order-1002',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/data', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "network": "MTN",
    "plan_id": "101",
    "amount": 500,
    "phone": "08012345678",
    "request_id": "order-1002"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/data',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "network": "MTN",
    "plan_id": "101",
    "amount": 500,
    "phone": "08012345678",
    "request_id": "order-1002"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Data purchase successful.",
    "reference": "VTU-20261223-0002",
    "amount_charged_kobo": 49000,
    "currency": "NGN",
    "balance_after_kobo": 170180
}
```

**Error 422**
```json
{
    "status": false,
    "message": "The selected plan is not available for this network.",
    "error": {
        "code": "validation_failed",
        "message": "The selected plan is not available for this network.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Validate Cable Customer — `POST /vtu/cable/validate`
Verifies a smart card before payment and returns a validation_token, valid 15 minutes, that the cable purchase must include.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/cable/validate" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "serviceID": "dstv",
    "smart_card_number": "1212121212"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/cable/validate');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'serviceID' => 'dstv',
  'smart_card_number' => '1212121212',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/cable/validate', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "serviceID": "dstv",
    "smart_card_number": "1212121212"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/cable/validate',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "serviceID": "dstv",
    "smart_card_number": "1212121212"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Customer verified.",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "customer": {
        "name": "Ada Developer"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Smart card number not recognised.",
    "error": {
        "code": "not_found",
        "message": "Smart card number not recognised.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Pay Cable TV — `POST /vtu/cable`
Pays a cable subscription. Validate first, then send the validation_token with the purchase.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/cable" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "serviceID": "dstv",
    "variation_code": "padi",
    "smart_card_number": "1212121212",
    "amount": 5100,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1003"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/cable');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'serviceID' => 'dstv',
  'variation_code' => 'padi',
  'smart_card_number' => '1212121212',
  'amount' => 5100,
  'phone' => '08012345678',
  'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f',
  'request_id' => 'order-1003',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/cable', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "serviceID": "dstv",
    "variation_code": "padi",
    "smart_card_number": "1212121212",
    "amount": 5100,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1003"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/cable',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "serviceID": "dstv",
    "variation_code": "padi",
    "smart_card_number": "1212121212",
    "amount": 5100,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1003"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Cable subscription successful.",
    "reference": "VTU-20261223-0003",
    "amount_charged_kobo": 515000,
    "currency": "NGN",
    "balance_after_kobo": 120180
}
```

**Error 422**
```json
{
    "status": false,
    "message": "Validate the customer again and retry.",
    "error": {
        "code": "validation_token_expired",
        "message": "Validate the customer again and retry.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Validate Electricity Customer — `POST /vtu/electricity/validate`
Verifies a meter before payment and returns a validation_token, valid 15 minutes, that the electricity purchase must include.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/electricity/validate" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/electricity/validate');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'serviceID' => 'ikeja-electric',
  'variation_code' => 'prepaid',
  'meter_number' => '04512345678',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/electricity/validate', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/electricity/validate',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Customer verified.",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "customer": {
        "name": "Ada Developer"
    }
}
```

**Error 404**
```json
{
    "status": false,
    "message": "Meter number not recognised.",
    "error": {
        "code": "not_found",
        "message": "Meter number not recognised.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

#### Pay Electricity — `POST /vtu/electricity`
Pays an electricity bill. Validate first, then send the validation_token with the purchase. Prepaid meters return a token in the response.

**Curl**
```bash
curl -X POST "https://fuwa.ng/api/v1/vtu/electricity" \
  -H "Authorization: Bearer nx_<YOUR_TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-1001" \
  -d '{
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678",
    "amount": 2000,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1004"
}'
```

**Php**
```php
<?php
$ch = curl_init('https://fuwa.ng/api/v1/vtu/electricity');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('FUWA_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',
        'Idempotency-Key: order-1001',
    ],
    CURLOPT_POSTFIELDS => json_encode(array (
  'serviceID' => 'ikeja-electric',
  'variation_code' => 'prepaid',
  'meter_number' => '04512345678',
  'amount' => 2000,
  'phone' => '08012345678',
  'validation_token' => '9f81a2b3c4d5e6f708192a3b4c5d6e7f',
  'request_id' => 'order-1004',
)),
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$data = json_decode($response, true);

```

**Node**
```javascript
const response = await fetch('https://fuwa.ng/api/v1/vtu/electricity', {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${process.env.FUWA_API_KEY}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': 'order-1001',
  },
  body: JSON.stringify({
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678",
    "amount": 2000,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1004"
}),
});
const data = await response.json();

```

**Python**
```python
import os, requests

response = requests.request(
    'POST',
    'https://fuwa.ng/api/v1/vtu/electricity',
    headers={
        'Authorization': f"Bearer {os.environ['FUWA_API_KEY']}",
        'Accept': 'application/json',
        'Idempotency-Key': 'order-1001',
    },
    json={
    "serviceID": "ikeja-electric",
    "variation_code": "prepaid",
    "meter_number": "04512345678",
    "amount": 2000,
    "phone": "08012345678",
    "validation_token": "9f81a2b3c4d5e6f708192a3b4c5d6e7f",
    "request_id": "order-1004"
},
)
data = response.json()

```

**Success response**
```json
{
    "status": true,
    "message": "Electricity purchase successful.",
    "reference": "VTU-20261223-0004",
    "token": "1234-5678-9012-3456-7890",
    "amount_charged_kobo": 205000,
    "currency": "NGN",
    "balance_after_kobo": 95180
}
```

**Error 402**
```json
{
    "status": false,
    "message": "Insufficient wallet balance.",
    "error": {
        "code": "fund_not_sufficient",
        "message": "Insufficient wallet balance.",
        "request_id": "req_01JXYZABCDEF"
    }
}
```

## Webhooks
Events: clearance.completed, clearance.failed, validation.completed, validation.failed, wallet.refunded, wallet.low_balance. Signed `X-Fuwa-Signature: t=<unix>,v1=HMAC_SHA256(secret, t + "." + raw_body)`, retried 5 times with backoff. Verify against the exact raw body and return 2xx fast.

**Php verification**
```php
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
```

**Node verification**
```javascript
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
```

**Python verification**
```python
import hashlib, hmac

# raw_body must be the exact request body bytes.
parts = dict(p.split('=', 1) for p in request.headers['X-Fuwa-Signature'].split(','))
expected = hmac.new(secret.encode(), parts['t'].encode() + b'.' + raw_body, hashlib.sha256).hexdigest()
if not hmac.compare_digest(expected, parts['v1']):
    abort(401)
event = request.get_json()
```

## Reconciliation
Every billable response states `amount_charged_kobo` and `balance_after_kobo`. `GET /charges` is the ledger of record. `GET /verifications` lists results, `GET /request-logs` shows status, latency and correlation id, `GET /me` returns live `balance_kobo`. Lists are cursor paginated: `limit`, `starting_after`, `has_more`, `next_cursor`.

## Changelog and versioning
Versioned in the URL (`/api/v1`). Breaking changes get a new version; removals inside v1 carry at least 90 days sunset notice.

### v1.2.0 — 2026-12-23
- Consent and statutory reason are required on every verification call; calls without them are rejected 422 before any debit.
- Verification personal data is erased after 90 days; DELETE /verifications/{id} erases sooner.
- Per-key daily spend caps and abuse velocity protection.

### v1.1.0 — 2026-12-23
- Reconciliation: GET /verifications, GET /charges and GET /request-logs with cursor pagination.
- Every billable response carries amount_charged_kobo, currency and balance_after_kobo; GET /me returns balance_kobo.
- Opaque vrf_ result ids; missing and not-yours both return 404.
- Key rotation with 24-hour grace, scoped keys and IP allowlists.

### v1.0.0 — 2026-12-22
- Signed webhooks, nx_test_ test keys with deterministic sandbox results, single error envelope.
- Identity endpoints: CAC, TIN, driver licence, voter card, phone, share code and selfie join NIN, BVN, validation and IPE clearance.
- Developer NIN price set to ₦80.

## Support
Contact the platform team with your use case, the `request_id` of the failing call and your key prefix. Never send the full key.
