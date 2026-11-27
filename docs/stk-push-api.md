# M-Pesa STK Push initiation API

This endpoint initiates a customer prompt using the M-Pesa credentials stored on the authenticated shortcode. Callback processing, provider-side verification and payment reconciliation are documented in the Phase 5C and Phase 5D sections below. An accepted response means the provider accepted the initiation request; it does not mean the customer paid.

## Endpoint and authentication

```http
POST /api/v1/payments/stk-push
Authorization: Basic base64(shortcode_username:shortcode_password)
Idempotency-Key: checkout-2026-000001
Content-Type: application/json
Accept: application/json
```

The shortcode Basic Auth username and password are the existing credentials shown when a shortcode is created. The shortcode must be active, and STK Push must be enabled with complete M-Pesa configuration. Inactive shortcodes are rejected by the shared API authentication middleware.

The existing `PAYMENT_QUERY_REQUIRE_HTTPS` setting also protects this endpoint in production. Requests should use the public HTTPS URL. A reverse proxy must pass the original HTTPS scheme in a way recognized by the application; the API returns JSON and does not issue an absolute or relative browser redirect.

## Request body

```json
{
    "phone_number": "+254712345678",
    "amount": 100,
    "account_reference": "INV-100"
}
```

Phone numbers may use Kenyan `07…`, `01…`, `254…`, or `+254…` form and are sent to M-Pesa in `254…` form. Amount is an integer from 1 through 150000. Account reference is 1–12 letters, digits, underscores, or hyphens. The configured shortcode determines environment, transaction type and PartyB; PartyB falls back to the shortcode value.

Send a new, unique idempotency key per logical checkout. Keys are scoped to the authenticated shortcode. Reusing a key with the same request returns the stored attempt and never sends another provider request. Reusing it with a different request returns `409 Conflict`. A provider timeout or server error is stored as `unknown`, since the provider may have accepted the request before the connection failed. Check provider/customer status before creating a new logical checkout; do not retry an unknown attempt with another key blindly.

## Responses

Accepted initiation (`202`):

```json
{
    "success": true,
    "message": "STK Push request accepted by M-Pesa.",
    "data": {
        "attempt_id": 1,
        "status": "accepted",
        "merchant_request_id": "…",
        "checkout_request_id": "…",
        "provider_response": { "ResponseCode": "0" },
        "replayed": false
    }
}
```

Possible initiation states include `initiating`, `accepted`, `rejected`, `failed`, and `unknown`; callback, verification and reconciliation states are described below. Other errors include `401` invalid shortcode credentials, `403` ineligible shortcode, `409` idempotency conflict, `422` invalid input/configuration, `426` non-HTTPS production request when HTTPS enforcement is enabled, and `502` provider rejection or OAuth failure. Responses use `Cache-Control: no-store, private` and never include M-Pesa credentials or access tokens.

## Provider configuration and limitations

Production uses `https://api.safaricom.co.ke`; sandbox uses `https://sandbox.safaricom.co.ke`. OAuth tokens are cached separately by shortcode, environment and credential fingerprint. Provider requests have configurable `MPESA_STK_CONNECT_TIMEOUT` and `MPESA_STK_TIMEOUT` values (defaults 3 and 15 seconds). The STK request callback URL is derived from `APP_URL` as `/api/v1/payments/stk-push/callback`.

The callback route and provider verification are documented below. An accepted initiation response is not payment confirmation. No live provider calls are made by the automated tests.

## Callback endpoint

Phase 5C provides the public endpoint:

```http
POST /api/v1/payments/stk-push/callback
Content-Type: application/json
```

It does not use shortcode Basic Auth, administrator authentication, or CSRF middleware. Callback bodies are limited by `MPESA_STK_CALLBACK_MAX_BODY_BYTES` (default 32768). A valid callback is acknowledged with HTTP 200 and `{"ResultCode":0,"ResultDesc":"Accepted"}` only after it is durably stored. Invalid payloads receive HTTP 422; a storage failure returns HTTP 503 so the provider can retry.

Callbacks are matched by `CheckoutRequestID`; a stored `MerchantRequestID` must also match. The callback cannot select or create a shortcode. A callback with no matching attempt is retained in `stk_push_callback_receipts` as `unmatched`. It is automatically rechecked when an initiation response saves its checkout ID. Operators can run `php artisan payments:reconcile-stk-push-callbacks` to retry matching. If an ambiguous initiation has no persisted provider IDs, an operator can review the evidence and explicitly attach a receipt with `php artisan payments:reconcile-stk-push-callbacks --receipt-id=ID --attempt-id=ID`; this records a manual association and does not verify the payment or settle it.

Successful results are stored as `success_callback_unverified` only when the receipt, amount, phone number and Nairobi-local transaction date are present and consistent with the request. Missing or mismatched data, a merchant ID mismatch, or a receipt collision is stored for investigation. A nonzero provider result is stored as `callback_failed`, including its original result code and description. Identical callbacks are acknowledged as duplicates; conflicting callbacks are retained separately and move the attempt to `callback_investigation` without overwriting its first result.

The callback route is public and does not independently authenticate Safaricom. A structurally valid successful callback is not proof of settlement. Callback data does not create a `payment_transactions` row unless provider-side verification and the Phase 5D reconciliation checks also pass.

# Phase 5D: provider verification and reconciliation

The application queries Daraja server-to-server at the configured shortcode environment's `/mpesa/stkpushquery/v1/query` endpoint. It uses that shortcode's encrypted Passkey and the existing per-shortcode OAuth token cache. No additional M-Pesa credential environment variables are required.

Query `ResponseCode` describes acceptance of the query request. It is not payment confirmation. Only a successful HTTP response with `ResponseCode` equal to `0` and a numeric payment `ResultCode` establishes a provider checkout outcome. The raw query result code and description are stored separately from the callback result code and description.

Provider-confirmed success is reconciled into the existing `payment_transactions` table only when there is also complete, consistent payment evidence: a valid callback receipt, amount, mobile number and Nairobi provider transaction time; matching request amount and phone; matching checkout and merchant identifiers where present; and no conflicting callback evidence. Query success does not authenticate callback metadata itself. If details are absent, the attempt remains verified but awaits reconciliation. Provider query failure or exhausted retries is not recorded as a payment failure.

`BusinessShortCode` in a reconciled collection is the receiving PartyB snapshot (the configured override, or the shortcode fallback). The original shortcode business identifier and account reference remain on the attempt. Optional values unavailable from M-Pesa remain `NULL`; the integration does not synthesize names, balances, invoice numbers or third-party transaction IDs. `TransID` is the provider receipt, and `TransTime` is converted from Africa/Nairobi to UTC.

The scheduled command is `php artisan payments:reconcile-stk-push`. It processes a bounded batch (default 50, hard maximum 250), queries attempts with a known CheckoutRequestID, retries temporary failures with exponential backoff, reconciles verified attempts with newly available callback evidence, and skips attempts without provider IDs. Defaults can be adjusted using `MPESA_STK_RECONCILIATION_BATCH_SIZE`, `MPESA_STK_VERIFICATION_MAX_ATTEMPTS`, `MPESA_STK_VERIFICATION_RETRY_BASE_SECONDS`, `MPESA_STK_VERIFICATION_RETRY_MAX_SECONDS`, and `MPESA_STK_VERIFICATION_LEASE_SECONDS`.

The application scheduler runs STK verification and unmatched callback recovery every five minutes with overlap prevention and single-server locking. Production must run Laravel's scheduler once per minute, for example:

```cron
* * * * * cd /var/www/payments && php artisan schedule:run >> /dev/null 2>&1
```

For multiple application instances, all scheduler nodes must share a cache store with atomic locks. The locks prevent duplicate scheduled runs; database row locks and the existing `(shortcode_id, TransID)` unique key provide transaction-level duplicate protection.

Remaining verification limitation: Daraja checkout query confirms the checkout outcome but does not independently attest to the callback's receipt, amount, phone or transaction date. Reconciliation cross-checks those callback values against the request and provider query outcome, but stronger independent transaction detail verification or manual investigation may still be required for anomalous evidence.

# Phase 5E: customer STK Push status query

Query an existing attempt using the `CheckoutRequestID` (`checkout_request_id`) returned by the initiation API. Do not use the initiation response's internal `attempt_id`. The identifier is scoped to the authenticated shortcode.

```http
GET /api/v1/payments/stk-push/{request_id}
Authorization: Basic base64(shortcode_username:shortcode_password)
Accept: application/json
```

The shortcode must be active. Its STK Push feature may be disabled after initiation; active shortcodes can still query their historical attempts. The endpoint uses the existing HTTPS enforcement and per-shortcode payment-query rate limit (default 120 requests per minute), returns `Cache-Control: no-store, private`, and performs no Daraja request or payment mutation.

## cURL example

```bash
curl --fail-with-body --user 'SHORTCODE_USERNAME:SHORTCODE_PASSWORD' \
  --header 'Accept: application/json' \
  'https://payments.example.com/api/v1/payments/stk-push/ws_CO_EXAMPLE123'
```

## PHP example

```php
<?php

$curl = curl_init('https://payments.example.com/api/v1/payments/stk-push/ws_CO_EXAMPLE123');
curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD => 'SHORTCODE_USERNAME:SHORTCODE_PASSWORD',
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_HTTPHEADER => ['Accept: application/json'],
]);

$response = curl_exec($curl);
if ($response === false) {
    throw new RuntimeException(curl_error($curl));
}

$statusCode = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);
$paymentStatus = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
```

## Response fields and examples

Every successful lookup (`200`) returns the same fields. Monetary amounts are decimal strings. Timestamps use ISO 8601 with the `+03:00` Africa/Nairobi offset. Unavailable values are `null`. `result_source` and `result_verified` clarify whether a result is an independently provider-confirmed checkout outcome or an unverified callback result.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "PROCESSING",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": null,
    "transaction_date": null,
    "result_code": null,
    "result_description": null,
    "result_source": null,
    "result_verified": false,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:00:00+03:00"
}
```

**Processing:** the provider accepted initiation and no callback outcome is recorded yet.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "PROCESSING",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": null,
    "transaction_date": null,
    "result_code": null,
    "result_description": null,
    "result_source": null,
    "result_verified": false,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:00:00+03:00"
}
```

**Verification:** a success callback was received but has not been provider-verified, or checkout success is confirmed while reconciliation details are still incomplete. The provider result code and description are preserved, and `result_verified` distinguishes the source.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "VERIFYING",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": "UKPC731OR6",
    "transaction_date": "2026-11-27T08:01:30+03:00",
    "result_code": "0",
    "result_description": "The service request is processed successfully.",
    "result_source": "callback_unverified",
    "result_verified": false,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:02:00+03:00"
}
```

**Successful payment:** only a provider-confirmed success reconciled to its matching `payment_transactions` record returns `SUCCESS`.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "SUCCESS",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": "UKPC731OR6",
    "transaction_date": "2026-11-27T08:01:30+03:00",
    "result_code": "0",
    "result_description": "Checkout completed successfully.",
    "result_source": "provider_verified",
    "result_verified": true,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:03:00+03:00"
}
```

**Failed:** a provider-confirmed non-cancellation failure.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "FAILED",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": null,
    "transaction_date": null,
    "result_code": "1",
    "result_description": "The transaction failed.",
    "result_source": "provider_verified",
    "result_verified": true,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:03:00+03:00"
}
```

**Cancelled:** only a provider-confirmed customer cancellation (currently Daraja result code `1032`) returns `CANCELLED`.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "CANCELLED",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": null,
    "transaction_date": null,
    "result_code": "1032",
    "result_description": "Request cancelled by user",
    "result_source": "provider_verified",
    "result_verified": true,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:03:00+03:00"
}
```

**Unknown outcome:** an ambiguous initiation, exhausted verification retries, or unresolved conflicting evidence.

```json
{
    "request_id": "ws_CO_EXAMPLE123",
    "status": "UNKNOWN",
    "amount": "125.00",
    "mobile": "254712345678",
    "account_reference": "INV-100",
    "receipt_number": null,
    "transaction_date": null,
    "result_code": null,
    "result_description": null,
    "result_source": null,
    "result_verified": false,
    "created_at": "2026-11-27T11:00:00+03:00",
    "updated_at": "2026-11-27T11:03:00+03:00"
}
```

## Customer-facing status mapping

Mapping precedence is: unresolved investigation or exhausted/ambiguous outcome → `UNKNOWN`; valid verified and reconciled payment link → `SUCCESS`; provider-confirmed failure → `CANCELLED` for result code `1032`, otherwise `FAILED`; callback pending verification, query in progress/temporary failure, or verified success awaiting details → `VERIFYING`; accepted/initiating attempt without callback evidence → `PROCESSING`.

| Internal attempt / verification / reconciliation state                                                                       | Customer status                                |
| ---------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| `initiating`, `accepted` with no callback result and verification `pending`                                                  | `PROCESSING`                                   |
| `success_callback_unverified`, `callback_failed`, or any callback result awaiting independent query                          | `VERIFYING`                                    |
| verification `querying` or `temporary_failure`                                                                               | `VERIFYING`                                    |
| verification `confirmed_success` with reconciliation `awaiting_details` or incomplete transaction details                    | `VERIFYING`                                    |
| verification `confirmed_success`, reconciliation `reconciled`, internal status `reconciled`, and matching linked payment row | `SUCCESS`                                      |
| verification `confirmed_failure` with result code `1032`                                                                     | `CANCELLED`                                    |
| verification `confirmed_failure` with another result code                                                                    | `FAILED`                                       |
| verification `exhausted` or `investigation`; reconciliation `investigation`; attempt `unknown` or `callback_investigation`   | `UNKNOWN`                                      |
| verified success without a complete/matching payment link and without an investigation state                                 | `VERIFYING`                                    |
| initiation states `rejected` or `failed` without a queryable checkout identifier                                             | `UNKNOWN` if a request identifier is available |

Callback result codes/descriptions remain marked `callback_unverified` until provider verification succeeds. The endpoint does not expose internal IDs, raw provider payloads, callback contents, credentials, tokens, or investigation notes.

Poll every 5–10 seconds while the status is `PROCESSING` or `VERIFYING`, then slow polling for longer waits. Respect HTTP 429 and its `Retry-After` header. Customer polling only reads persisted state; the scheduled `payments:reconcile-stk-push` command queries Daraja and updates attempts independently. An accepted initiation response means only that the provider accepted the request, not that payment succeeded.

## HTTP errors

| HTTP status | Meaning                                                                                          |
| ----------- | ------------------------------------------------------------------------------------------------ |
| `401`       | Missing/invalid shortcode Basic Auth credentials, or inactive shortcode                          |
| `404`       | Request identifier does not exist for this shortcode (also used for another shortcode's request) |
| `426`       | HTTPS is required by production configuration                                                    |
| `429`       | Per-shortcode payment API rate limit exceeded; honor `Retry-After`                               |
