<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Webhook;

/** Checks that a webhook is from Paddle: "ts=1700000000;h1=abc...". */
final class Signature
{
    /** An older message is refused. A repeated one is also stopped by its event ID. */
    private const MAX_AGE = 300;

    public static function isValid(string $header, string $body, string $secret, ?int $now = null): bool
    {
        if ($header === '' || $secret === '') {
            return false;
        }

        $time       = '';
        $signatures = [];

        foreach (explode(';', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 'ts') {
                $time = $value;
            } elseif ($name === 'h1') {
                // While a secret is being changed, Paddle signs with both.
                $signatures[] = $value;
            }
        }

        if (!ctype_digit($time) || abs(($now ?? time()) - (int) $time) > self::MAX_AGE) {
            return false;
        }

        $expected = hash_hmac('sha256', $time . ':' . $body, $secret);
        $valid    = false;

        foreach ($signatures as $signature) {
            $valid = hash_equals($expected, $signature) || $valid;
        }

        return $valid;
    }
}
