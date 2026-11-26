<?php

return [
    'provider_timezone' => env('PAYMENT_PROVIDER_TIMEZONE', 'Africa/Nairobi'),

    'query' => [
        'require_https' => (bool) env('PAYMENT_QUERY_REQUIRE_HTTPS', true),
        'timezone' => env('PAYMENT_QUERY_TIMEZONE', 'Africa/Nairobi'),
        'rate_limit' => (int) env('PAYMENT_QUERY_RATE_LIMIT', 120),
        'default_page_size' => (int) env('PAYMENT_QUERY_DEFAULT_PAGE_SIZE', 100),
        'max_page_size' => (int) env('PAYMENT_QUERY_MAX_PAGE_SIZE', 500),
        'auth_failure_limit' => (int) env('PAYMENT_QUERY_AUTH_FAILURE_LIMIT', 10),
        'auth_failure_decay_seconds' => (int) env('PAYMENT_QUERY_AUTH_FAILURE_DECAY_SECONDS', 60),
    ],

    'confirmation' => [
        'max_body_bytes' => (int) env('PAYMENT_CONFIRMATION_MAX_BODY_BYTES', 16384),
    ],

    'acknowledgement' => [
        'code_field' => env('PAYMENT_ACK_CODE_FIELD', 'ResultCode'),
        'message_field' => env('PAYMENT_ACK_MESSAGE_FIELD', 'ResultDesc'),
        'success_code' => env('PAYMENT_ACK_SUCCESS_CODE', 0),
        'failure_code' => env('PAYMENT_ACK_FAILURE_CODE', 1),
        'success_status' => (int) env('PAYMENT_ACK_SUCCESS_STATUS', 200),
        'success_message' => env('PAYMENT_ACK_SUCCESS_MESSAGE', 'Accepted'),
        'duplicate_message' => env('PAYMENT_ACK_DUPLICATE_MESSAGE', 'Duplicate accepted'),
        'messages' => [
            'payload_too_large' => 'Payload too large.',
            'invalid_payload' => 'Invalid payment notification.',
            'unknown_shortcode' => 'Unknown shortcode.',
            'conflicting_duplicate' => 'Conflicting duplicate transaction.',
            'unavailable' => 'Unable to process payment notification.',
        ],
    ],
];
