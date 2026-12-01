<?php

namespace App\Services\Kirimdev;

/**
 * Checks X-Kirim-Signature. Documented at https://docs.kirimdev.com/webhooks/signing/ :
 *
 *   X-Kirim-Signature: t=<unix seconds>,v1=<hex>[,v1=<hex>...]
 *   v1 = hex(HMAC-SHA256("{t}.{raw body}", secret))
 *
 * More than one v1 appears while a secret is rotated; any match passes.
 */
class WebhookSignature
{
    /** @param  list<string>  $secrets */
    public static function valid(string $rawBody, ?string $header, array $secrets, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        $secrets = array_values(array_filter(array_map('trim', $secrets), fn ($s) => $s !== ''));

        if ($header === null || $header === '' || $secrets === []) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        if ($toleranceSeconds > 0 && abs(($now ?? time()) - $timestamp) > $toleranceSeconds) {
            return false;
        }

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

            foreach ($signatures as $received) {
                if (hash_equals($expected, $received)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Builds a header the way kirimdev does. Used by tests and by anyone replaying a payload by hand. */
    public static function sign(string $rawBody, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }
}
