<?php

namespace App\Services\Payments;

use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class PaymentQueryCursorCodec
{
    private const ORDERING = 'TransTime:asc,id:asc';

    public function encode(Cursor $cursor, int $shortcodeId, ?string $date, ?string $mobile): string
    {
        $payload = [
            'cursor' => $cursor->encode(),
            'shortcode_id' => $shortcodeId,
            'filter_hash' => $this->filterHash($shortcodeId, $date, $mobile),
            'ordering' => self::ORDERING,
        ];

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function decode(?string $token, int $shortcodeId, ?string $date, ?string $mobile): ?Cursor
    {
        if ($token === null) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($payload)
            || ($payload['shortcode_id'] ?? null) !== $shortcodeId
            || ($payload['filter_hash'] ?? null) !== $this->filterHash($shortcodeId, $date, $mobile)
            || ($payload['ordering'] ?? null) !== self::ORDERING
            || ! is_string($payload['cursor'] ?? null)) {
            return null;
        }

        $cursor = Cursor::fromEncoded($payload['cursor']);

        if ($cursor === null || ! $cursor->pointsToNextItems()) {
            return null;
        }

        try {
            $paymentTime = $cursor->parameter('TransTime');
            $id = $cursor->parameter('id');
        } catch (Throwable) {
            return null;
        }

        $id = (string) $id;

        if (! is_string($paymentTime)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $paymentTime) !== 1
            || ! ctype_digit($id)
            || (int) $id < 1) {
            return null;
        }

        return $cursor;
    }

    private function filterHash(int $shortcodeId, ?string $date, ?string $mobile): string
    {
        return hash('sha256', json_encode([
            'shortcode_id' => $shortcodeId,
            'date' => $date,
            'mobile' => $mobile,
            'ordering' => self::ORDERING,
        ], JSON_THROW_ON_ERROR));
    }
}
