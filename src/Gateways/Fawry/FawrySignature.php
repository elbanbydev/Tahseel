<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Fawry;

use Tahseel\Exceptions\InvalidSignatureException;

/**
 * Fawry signs with plain SHA-256, not HMAC: it concatenates bare field values
 * in a fixed order, appends the merchant's secure key, and hex-digests the lot.
 *
 * Two recipes matter here:
 *
 * - the charge request, "merchantCode + merchantRefNum + customerProfileId
 *   (if exists) + paymentMethod + amount (two decimals) + secureKey";
 * - the Server To Server Notification V2, "fawryRefNumber + merchantRefNumber +
 *   paymentAmount + orderAmount + orderStatus + paymentMethod +
 *   paymentRefrenceNumber (empty on order creation) + secureKey".
 *
 * @see https://developer.fawrystaging.com/docs/sdks/payment-notifications/server-notification-v2
 */
final class FawrySignature
{
    /**
     * The signature of a charge request.
     */
    public static function charge(
        string $merchantCode,
        string $merchantRefNum,
        ?string $customerProfileId,
        string $paymentMethod,
        string $amount,
        string $secureKey,
    ): string {
        return self::sha256(
            $merchantCode,
            $merchantRefNum,
            $customerProfileId ?? '',
            $paymentMethod,
            $amount,
            $secureKey,
        );
    }

    /**
     * The `messageSignature` of a Notification V2 payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function notification(array $payload, string $secureKey): string
    {
        return self::sha256(
            self::field($payload, 'fawryRefNumber'),
            self::field($payload, 'merchantRefNumber'),
            self::amount($payload['paymentAmount'] ?? null),
            self::amount($payload['orderAmount'] ?? null),
            self::field($payload, 'orderStatus'),
            self::field($payload, 'paymentMethod'),
            self::field($payload, 'paymentRefrenceNumber'),
            $secureKey,
        );
    }

    /**
     * The signature of a refund request: merchantCode + referenceNumber +
     * refundAmount (two decimals) + reason + secureKey.
     */
    public static function refund(
        string $merchantCode,
        string $referenceNumber,
        string $refundAmount,
        ?string $reason,
        string $secureKey,
    ): string {
        return self::sha256($merchantCode, $referenceNumber, $refundAmount, $reason ?? '', $secureKey);
    }

    /**
     * The signature of a cancel-unpaid-order request. Fawry orders this one
     * differently: orderRefNo first, then merchantAccount, then the language.
     */
    public static function cancel(string $orderRefNo, string $merchantAccount, string $lang, string $secureKey): string
    {
        return self::sha256($orderRefNo, $merchantAccount, $lang, $secureKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function verifyNotification(array $payload, string $secureKey): bool
    {
        $signature = $payload['messageSignature'] ?? null;

        if (! is_string($signature) || $signature === '') {
            return false;
        }

        return hash_equals(self::notification($payload, $secureKey), strtolower($signature));
    }

    /**
     * A two-decimal amount string, the only form Fawry hashes and accepts.
     */
    public static function amount(mixed $value): string
    {
        if (is_int($value)) {
            return number_format($value, 2, '.', '');
        }

        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || preg_match('/^-?\d+(\.\d+)?$/', $trimmed) !== 1) {
                throw new InvalidSignatureException(sprintf('Fawry signed a non-numeric amount [%s].', $trimmed));
            }

            return number_format((float) $trimmed, 2, '.', '');
        }

        throw new InvalidSignatureException('Fawry signed an amount that is not a number.');
    }

    public static function sha256(string ...$parts): string
    {
        return hash('sha256', implode('', $parts));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function field(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value) ?: '';
    }
}
