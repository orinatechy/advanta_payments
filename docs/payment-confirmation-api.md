# Payment Confirmation Endpoint

## Endpoint

```http
POST /api/v1/payments/confirmation
Content-Type: application/json
```

This endpoint is publicly accessible. It does not require administrator authentication, OTP, HTTP Basic Authentication, API keys, bearer tokens, an HMAC signature, a shared secret, or IP allowlisting.

**Security limitation:** the endpoint currently does not verify the origin or authenticity of incoming payment notifications. Any client able to reach the endpoint can submit a payload. The application still validates each payload, requires a previously registered shortcode, enforces transaction uniqueness, and rejects conflicting duplicates. It never creates unknown shortcodes or overwrites stored payments. Deployments should account for this origin-verification limitation.

## Example request

```bash
curl -X POST 'https://<host>/api/v1/payments/confirmation' \
  -H 'Content-Type: application/json' \
  --data-binary '{
    "TransactionType": "Customer Merchant Payment",
    "TransID": "UKPC731OR6",
    "TransTime": "20261125082228",
    "TransAmount": "108.00",
    "BusinessShortCode": "1399517",
    "BillRefNumber": "",
    "InvoiceNumber": "",
    "OrgAccountBalance": "494926.11",
    "ThirdPartyTransID": "",
    "MSISDN": "067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237",
    "FirstName": "Paul"
  }'
```

No authentication headers are required. The body is limited by `PAYMENT_CONFIRMATION_MAX_BODY_BYTES` (default 16384 bytes). The payment timestamp is interpreted in `PAYMENT_PROVIDER_TIMEZONE` (default `Africa/Nairobi`) and stored as UTC. Payment amounts are stored as exact decimal values.

## Successful acknowledgement

After the payment has been persisted, the endpoint returns HTTP 200:

```json
{
  "ResultCode": 0,
  "ResultDesc": "Accepted"
}
```

An identical duplicate is an idempotent success and does not create another row. Depending on acknowledgement configuration, its description may be `Duplicate accepted`.

Invalid payloads and unknown shortcodes are rejected. Unknown shortcodes are not created automatically. A conflicting notification with the same shortcode and transaction ID is rejected without modifying the original transaction. Database failures return an unavailable response rather than a success acknowledgement.

## Related configuration

```dotenv
PAYMENT_CONFIRMATION_MAX_BODY_BYTES=16384
PAYMENT_PROVIDER_TIMEZONE=Africa/Nairobi
PAYMENT_ACK_CODE_FIELD=ResultCode
PAYMENT_ACK_MESSAGE_FIELD=ResultDesc
PAYMENT_ACK_SUCCESS_CODE=0
PAYMENT_ACK_FAILURE_CODE=1
PAYMENT_ACK_SUCCESS_STATUS=200
PAYMENT_ACK_SUCCESS_MESSAGE=Accepted
```
