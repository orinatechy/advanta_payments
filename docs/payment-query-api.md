# Payment Query API

## Authentication

Use the username and generated password for an active shortcode with HTTP Basic Authentication over HTTPS. For example, the username may be `adv_1399517`. Replace both values below with credentials stored by your integration; do not put credentials in a URL, query string, or request body.

```bash
curl --get 'https://<host>/api/v1/payments' \
  --user '<shortcode-username>:<shortcode-password>' \
  --data-urlencode 'date=2026-06-03'
```

The API checks the current password hash on each request. Regenerating a shortcode password invalidates the old password immediately. Deactivated shortcodes cannot query payments. Authentication is independent of administrator sessions and email OTP. Production requests must use HTTPS. The separate payment confirmation endpoint is public and does not verify the origin or authenticity of notifications.

Invalid or missing credentials return HTTP 401 with a generic message. Failed authentication attempts have a separate configurable per-IP and username-fingerprint limit. Authenticated requests are limited per shortcode.

## Endpoint and filters

```http
GET /api/v1/payments
```

At least one supported filter is required. The only accepted query parameters are `date`, `mobile`, `per_page`, and `cursor`. Other parameters, including shortcode identifiers and payment IDs, are rejected.

### Date

`date` must be a real calendar date in `YYYY-MM-DD` format. It is interpreted in `PAYMENT_QUERY_TIMEZONE`, defaulting to `Africa/Nairobi`, and queries `TransTime` with an inclusive UTC start and exclusive UTC end. For example, `2026-06-03` in Nairobi means UTC boundaries `2026-06-02 21:00:00` inclusive through `2026-06-03 21:00:00` exclusive. `TransTime` is the payment time; `created_at` is not used to filter payments.

```bash
curl --get 'https://<host>/api/v1/payments' \
  --user '<shortcode-username>:<shortcode-password>' \
  --data-urlencode 'date=2026-06-03'
```

### Kenyan mobile number

The API accepts these formats and normalizes valid numbers to the international digits-only form for equivalent exact matches against stored plaintext formats:

- `0712345678`
- `0112345678`
- `254712345678`
- `254112345678`
- `+254712345678`
- `+254112345678`

It checks the normalized international value, its plus-prefixed equivalent, and its local `07` or `01` equivalent. It does not use partial or wildcard matching.

```bash
curl --get 'https://<host>/api/v1/payments' \
  --user '<shortcode-username>:<shortcode-password>' \
  --data-urlencode 'mobile=0712345678'
```

### Hashed or opaque stored MSISDN

An opaque identifier consisting of exactly 64 hexadecimal characters can be supplied as `mobile` for an exact case-sensitive match:

```bash
curl --get 'https://<host>/api/v1/payments' \
  --user '<shortcode-username>:<shortcode-password>' \
  --data-urlencode 'mobile=067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237'
```

The API treats that value as an opaque identifier. It does not assume an algorithm or reverse it. A plaintext mobile number cannot reliably match a hashed MSISDN record. If the provider later confirms its hashing algorithm, normalization, and any secret, a separate configurable transformation service can be added.

### Combined filters

`date` and `mobile` may be supplied together. Both conditions apply (AND).

```bash
curl --get 'https://<host>/api/v1/payments' \
  --user '<shortcode-username>:<shortcode-password>' \
  --data-urlencode 'date=2026-06-03' \
  --data-urlencode 'mobile=254712345678'
```

## Pagination

The query orders by `TransTime ASC, id ASC` and uses cursor pagination. `per_page` defaults to `PAYMENT_QUERY_DEFAULT_PAGE_SIZE` (100) and is capped by `PAYMENT_QUERY_MAX_PAGE_SIZE` (500). Supply `pagination.next_cursor` as the `cursor` parameter to retrieve the next page. The encrypted cursor is integrity protected and bound to the authenticated shortcode, date and normalized mobile filter, and ordering. Tampered or mismatched cursors return HTTP 422.

Pagination is not a guaranteed change feed. A delayed callback with an older `TransTime` may fall before a cursor already consumed; integrations should re-query relevant payment dates to account for delayed notifications.

## Response

Successful results return provider field names, decimal monetary strings, original nullable and empty values, and `TransTime` formatted as `YYYY-MM-DD HH:mm:ss` in `PAYMENT_PROVIDER_TIMEZONE` (default `Africa/Nairobi`). Internal IDs, shortcode credentials, and administrator data are omitted.

```json
{
  "success": true,
  "data": [
    {
      "TransactionType": "Customer Merchant Payment",
      "TransID": "UKPC731OR6",
      "TransTime": "2026-11-25 08:22:28",
      "TransAmount": "108.00",
      "BusinessShortCode": "1399517",
      "BillRefNumber": "",
      "InvoiceNumber": "",
      "OrgAccountBalance": "494926.11",
      "ThirdPartyTransID": "",
      "MSISDN": "067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237",
      "FirstName": "Paul"
    }
  ],
  "pagination": {
    "per_page": 100,
    "has_more": false,
    "next_cursor": null
  }
}
```

No matches return HTTP 200 with an empty `data` array and `has_more: false`.

## Errors and limits

- **401** — missing, invalid, or deactivated shortcode credentials. The message does not reveal whether a username exists.
- **422** — missing filters, malformed date/mobile/page size, unsupported parameters, or invalid/mismatched cursor.
- **429** — failed-authentication or authenticated-query limit exceeded.
- **426** — an insecure request in production; use HTTPS.
- **503** — a query could not be completed. Database errors and stack traces are not returned.

Responses use `Cache-Control: no-store`. Configure reverse proxies, web servers, and observability tools not to record the `mobile` query parameter; GET query strings can otherwise appear in access logs. The application does not log query filters, mobile values, credentials, or payment result rows.

## Configuration

```dotenv
PAYMENT_QUERY_TIMEZONE=Africa/Nairobi
PAYMENT_QUERY_RATE_LIMIT=120
PAYMENT_QUERY_DEFAULT_PAGE_SIZE=100
PAYMENT_QUERY_MAX_PAGE_SIZE=500
PAYMENT_QUERY_AUTH_FAILURE_LIMIT=10
PAYMENT_QUERY_AUTH_FAILURE_DECAY_SECONDS=60
PAYMENT_PROVIDER_TIMEZONE=Africa/Nairobi
```

The query timezone controls the meaning of the `date` input. The existing provider timezone controls response `TransTime` formatting.
