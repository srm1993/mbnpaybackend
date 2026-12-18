<?php

namespace App\Services\Security;

/**
 * Signature scheme shared by inbound merchant requests and outbound MBNPAY webhooks:
 *   string_to_sign = "{timestamp}.{raw_body}"
 *   signature      = lowercase_hex(HMAC_SHA256(secret, string_to_sign))
 * Webhooks send it as "sha256={signature}".
 */
final class RequestSigner
{
    public static function sign(string $secret, string $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }

    public static function verify(string $secret, string $timestamp, string $rawBody, string $signature): bool
    {
        $signature = preg_replace('/^sha256=/', '', trim($signature));
        return hash_equals(self::sign($secret, $timestamp, $rawBody), strtolower($signature));
    }

    public static function timestampFresh(string $timestamp, int $tolerance, ?int $now = null): bool
    {
        if (! ctype_digit($timestamp)) {
            return false;
        }
        $now ??= time();
        return abs($now - (int) $timestamp) <= $tolerance;
    }
}
