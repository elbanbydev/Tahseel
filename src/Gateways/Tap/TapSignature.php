<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tap;

/**
 * Verifies the `hashstring` header on Tap webhook deliveries.
 *
 * Tap's recipe: concatenate the documented fields as `x_<name><value>` pairs
 * in the documented order (a missing value keeps its label with an empty
 * string), HMAC-SHA-256 the result with the secret API key and compare the
 * lowercase hex digest with the header. The amount is the trap: it must be
 * decimal-formatted to the currency's ISO 4217 scale before hashing, three
 * decimals for KWD/BHD/OMR/JOD and two for the rest.
 *
 * @see https://developers.tap.company/docs/webhook
 */
final class TapSignature
{
    /** @var array<string, int> ISO 4217 exponent for the currencies Tap lists. */
    private const DECIMALS = [
        'KWD' => 3,
        'BHD' => 3,
        'OMR' => 3,
        'JOD' => 3,
    ];

    /**
     * The signed string of a charge, authorize or refund delivery.
     *
     * @param  array<string, mixed>  $data  the posted object
     */
    public static function signedString(array $data): string
    {
        $reference = is_array($data['reference'] ?? null) ? $data['reference'] : [];
        $transaction = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];

        $currency = is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : '';

        // A charge carries its creation time under transaction.created, a
        // refund at the top level; both sign as x_created.
        $created = $transaction['created'] ?? $data['created'] ?? null;

        return 'x_id'.self::scalar($data['id'] ?? null)
            .'x_amount'.self::amount($data['amount'] ?? null, $currency)
            .'x_currency'.$currency
            .'x_gateway_reference'.self::scalar($reference['gateway'] ?? null)
            .'x_payment_reference'.self::scalar($reference['payment'] ?? null)
            .'x_status'.self::scalar($data['status'] ?? null)
            .'x_created'.self::scalar($created);
    }

    /**
     * @param  array<string, mixed>  $data  the posted object
     */
    public static function verify(array $data, ?string $headerSignature, string $secret): bool
    {
        if ($headerSignature === null || trim($headerSignature) === '') {
            return false;
        }

        $expected = hash_hmac('sha256', self::signedString($data), $secret);

        return hash_equals($expected, strtolower(trim($headerSignature)));
    }

    /**
     * The amount, decimal-formatted to the currency's scale exactly as the
     * docs demand: "2.00" for SAR, "2.000" for KWD.
     */
    public static function amount(mixed $value, string $currency): string
    {
        if (! is_numeric($value)) {
            return '';
        }

        return number_format((float) $value, self::DECIMALS[$currency] ?? 2, '.', '');
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
