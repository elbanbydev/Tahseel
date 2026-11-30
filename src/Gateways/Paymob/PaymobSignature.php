<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paymob;

use Tahseel\Exceptions\InvalidSignatureException;

/**
 * Paymob does not sign the raw body. It signs a fixed, ordered concatenation
 * of 20 transaction fields with HMAC-SHA512, hex encoded, and sends the result
 * as the `hmac` query parameter of the callback URL.
 *
 * Field order, spelling (including Paymob's own "error_occured") and value
 * formatting follow Paymob's HMAC Transaction Callback documentation.
 *
 * @see https://developers.paymob.com/paymob-docs/developers/webhook-callbacks-and-hmac/hmac/hmac-transaction-callback
 */
final class PaymobSignature
{
    /**
     * @var list<string>
     */
    public const FIELDS = [
        'amount_cents',
        'created_at',
        'currency',
        'error_occured',
        'has_parent_transaction',
        'id',
        'integration_id',
        'is_3d_secure',
        'is_auth',
        'is_capture',
        'is_refunded',
        'is_standalone_payment',
        'is_voided',
        'order.id',
        'owner',
        'pending',
        'source_data.pan',
        'source_data.sub_type',
        'source_data.type',
        'success',
    ];

    /**
     * The exact string Paymob signs.
     *
     * @param  array<string, mixed>  $transaction
     */
    public static function payload(array $transaction, bool $requireAllFields = true): string
    {
        $parts = [];

        foreach (self::FIELDS as $field) {
            $value = self::value($transaction, $field);

            if ($value === null) {
                if ($requireAllFields) {
                    throw InvalidSignatureException::incomplete('paymob', $field);
                }

                $parts[] = '';

                continue;
            }

            $parts[] = $value;
        }

        return implode('', $parts);
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    public static function compute(array $transaction, string $secret): string
    {
        return hash_hmac('sha512', self::payload($transaction), $secret);
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    public static function verify(array $transaction, ?string $hmac, string $secret): bool
    {
        if ($hmac === null || $hmac === '') {
            return false;
        }

        try {
            $expected = self::compute($transaction, $secret);
        } catch (InvalidSignatureException) {
            return false;
        }

        return hash_equals($expected, strtolower($hmac));
    }

    /**
     * Read a dot-path field and render it the way Paymob does: booleans as
     * "true"/"false", everything else as its plain string form.
     *
     * @param  array<string, mixed>  $transaction
     */
    private static function value(array $transaction, string $path): ?string
    {
        $current = $transaction;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        if ($current === null) {
            return '';
        }

        if (is_bool($current)) {
            return $current ? 'true' : 'false';
        }

        if (is_scalar($current)) {
            return (string) $current;
        }

        return json_encode($current) ?: '';
    }
}
