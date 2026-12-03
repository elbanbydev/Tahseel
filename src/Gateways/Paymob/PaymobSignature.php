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
     * Verify the `hmac` on the GET redirect Paymob sends the customer back with.
     *
     * The redirect query is flat: `order` is the order id, and nested fields
     * arrive as `source_data.pan` (or `source_data_pan` once PHP has parsed the
     * query string). Both spellings are accepted.
     *
     * @param  array<string, mixed>  $query
     */
    public static function verifyRedirect(array $query, string $secret): bool
    {
        $hmac = $query['hmac'] ?? null;
        unset($query['hmac']);

        $transaction = [];

        foreach ($query as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $transaction[(string) $key] = (string) $value;
        }

        foreach (['data', 'source_data'] as $group) {
            foreach (['message', 'pan', 'sub_type', 'type'] as $leaf) {
                $flat = $group.'_'.$leaf;

                if (isset($transaction[$flat]) && ! isset($transaction[$group.'.'.$leaf])) {
                    $transaction[$group.'.'.$leaf] = $transaction[$flat];
                }
            }
        }

        if (isset($transaction['order'])) {
            $transaction['order.id'] = $transaction['order'];
            unset($transaction['order']);
        }

        return self::verify(self::nest($transaction), is_string($hmac) ? $hmac : null, $secret);
    }

    /**
     * Turn Paymob's flat dot keys ("data.message") into a nested array, the
     * shape verify() walks.
     *
     * @param  array<string, mixed>  $transaction
     * @return array<string, mixed>
     */
    private static function nest(array $transaction): array
    {
        $nested = [];

        foreach ($transaction as $key => $value) {
            $cursor = &$nested;

            foreach (explode('.', (string) $key) as $segment) {
                if (isset($cursor[$segment]) && ! is_array($cursor[$segment])) {
                    $cursor[$segment] = [];
                }

                $cursor = &$cursor[$segment];
            }

            $cursor = $value;
            unset($cursor);
        }

        return $nested;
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
