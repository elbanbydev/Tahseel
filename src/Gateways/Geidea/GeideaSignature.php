<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Geidea;

use Tahseel\Exceptions\InvalidSignatureException;

/**
 * Geidea signs with HMAC-SHA256, base64 encoded, over bare concatenated values.
 * Its documentation says "hash the concatenated string by the API password";
 * the sample code on the same page shows hash_hmac('sha256', $data, $password),
 * which is what this class implements.
 *
 * Two recipes matter here:
 *
 * - the create session request, "publicKey + amount (two decimals) + currency +
 *   merchantReferenceId + timestamp";
 * - the callback, "publicKey + orderAmount + orderCurrency + orderId + status +
 *   merchantReferenceId + timeStamp".
 *
 * @see https://docs.geidea.net/docs/geidea-checkout-v2
 * @see https://docs.geidea.net/docs/sample-callback-responses
 */
final class GeideaSignature
{
    /**
     * The signature of a create session request.
     */
    public static function session(
        string $publicKey,
        string $amount,
        string $currency,
        string $merchantReferenceId,
        string $timestamp,
        string $apiPassword,
    ): string {
        return self::hmac($publicKey.$amount.$currency.$merchantReferenceId.$timestamp, $apiPassword);
    }

    /**
     * The signature of a refund request. Geidea orders this one differently
     * from a create session: timestamp first, then the public key, the refund
     * amount and the order id.
     */
    public static function refund(
        string $timestamp,
        string $publicKey,
        string $refundAmount,
        string $orderId,
        string $apiPassword,
    ): string {
        return self::hmac($timestamp.$publicKey.$refundAmount.$orderId, $apiPassword);
    }

    /**
     * The signature of a callback, computed over the `order` object it carries.
     *
     * @param  array<string, mixed>  $order
     */
    public static function callback(array $order, string $apiPassword, ?string $fallbackPublicKey = null): string
    {
        $publicKey = self::text($order['merchantPublicKey'] ?? null) ?? $fallbackPublicKey ?? '';

        // Geidea's callbacks carry the signed time as `timeStamp`. Some payloads
        // only show `createdDate`, so it is used when `timeStamp` is missing; a
        // wrong pick fails the comparison, it never accepts a forged payload.
        $timestamp = self::text($order['timeStamp'] ?? null) ?? self::text($order['createdDate'] ?? null) ?? '';

        return self::hmac(
            $publicKey
            .self::amount($order['amount'] ?? null)
            .self::text($order['currency'] ?? null)
            .self::text($order['orderId'] ?? null)
            .self::text($order['status'] ?? null)
            .self::text($order['merchantReferenceId'] ?? null)
            .$timestamp,
            $apiPassword,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function verifyCallback(array $payload, string $apiPassword, ?string $fallbackPublicKey = null): bool
    {
        $order = $payload['order'] ?? null;
        $signature = $payload['signature'] ?? null;

        if (! is_array($order) || ! is_string($signature) || $signature === '') {
            return false;
        }

        return hash_equals(self::callback($order, $apiPassword, $fallbackPublicKey), $signature);
    }

    /**
     * A two-decimal amount string, the only form Geidea hashes.
     */
    public static function amount(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || preg_match('/^-?\d+(\.\d+)?$/', $trimmed) !== 1) {
                throw new InvalidSignatureException(sprintf('Geidea signed a non-numeric amount [%s].', $trimmed));
            }

            return number_format((float) $trimmed, 2, '.', '');
        }

        throw new InvalidSignatureException('Geidea signed an amount that is not a number.');
    }

    public static function hmac(string $data, string $apiPassword): string
    {
        return base64_encode(hash_hmac('sha256', $data, $apiPassword, true));
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
