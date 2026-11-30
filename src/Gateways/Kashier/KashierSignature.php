<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Kashier;

use Tahseel\Exceptions\InvalidSignatureException;

/**
 * Kashier signs webhooks with HMAC-SHA256, keyed with the Payment API Key.
 *
 * The signed string is not the raw body. Kashier sends a `signatureKeys` array
 * listing which keys of `data` it signed; the string is those keys sorted
 * alphabetically, joined as key=value with &, and each value URL-encoded
 * (RFC 3986) while the keys stay plain. The digest is compared with the
 * `x-kashier-signature` request header.
 *
 * @see https://developers.kashier.io/docs/webhooks
 */
final class KashierSignature
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function payload(array $data): string
    {
        $keys = $data['signatureKeys'] ?? null;

        if (! is_array($keys) || $keys === []) {
            throw new InvalidSignatureException('The [kashier] webhook payload lists no signatureKeys.');
        }

        $keys = array_values(array_filter($keys, 'is_string'));
        sort($keys, SORT_STRING);

        $parts = [];

        foreach ($keys as $key) {
            $parts[] = $key.'='.rawurlencode(self::stringify($data[$key] ?? null));
        }

        return implode('&', $parts);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function compute(array $data, string $paymentApiKey): string
    {
        return hash_hmac('sha256', self::payload($data), $paymentApiKey);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function verifyWebhook(array $data, ?string $signature, string $paymentApiKey): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }

        try {
            $expected = self::compute($data, $paymentApiKey);
        } catch (InvalidSignatureException) {
            return false;
        }

        return hash_equals($expected, strtolower($signature));
    }

    /**
     * The redirect back to your site is signed too, over every query parameter
     * except `signature` and `mode`, in the order they arrived. Unlike the
     * webhook, the values are NOT URL-encoded: a real sandbox redirect signed
     * `maskedCard=450875******1019` with the asterisks as they are.
     *
     * @param  array<string, mixed>  $query
     */
    public static function redirectPayload(array $query): string
    {
        $parts = [];

        foreach ($query as $key => $value) {
            if ($key === 'signature' || $key === 'mode') {
                continue;
            }

            $parts[] = $key.'='.self::stringify($value);
        }

        return implode('&', $parts);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function verifyRedirect(array $query, ?string $signature, string $paymentApiKey): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', self::redirectPayload($query), $paymentApiKey);

        return hash_equals($expected, strtolower($signature));
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value) ?: '';
    }
}
