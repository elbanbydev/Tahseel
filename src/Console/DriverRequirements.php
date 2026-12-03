<?php

declare(strict_types=1);

namespace Tahseel\Console;

/**
 * The keys each shipped driver needs before it can take a payment, and the
 * environment variable that fills each one. Shared by tahseel:check and
 * tahseel:smoke so the two commands never disagree.
 */
final class DriverRequirements
{
    /**
     * @var array<string, list<string>>
     */
    public const KEYS = [
        'paymob' => ['secret_key', 'public_key', 'integration_ids', 'hmac_secret'],
        'kashier' => ['merchant_id', 'secret_key', 'api_key'],
        'fawry' => ['merchant_code', 'secure_key'],
        'geidea' => ['public_key', 'api_password', 'callback_url'],
        'myfatoorah' => ['api_key', 'webhook_secret'],
        'tap' => ['secret_key'],
        'hyperpay' => ['entity_id', 'access_token', 'webhook_secret'],
        'checkoutcom' => ['secret_key', 'webhook_secret'],
    ];

    /**
     * @var array<string, array<string, string>>
     */
    public const ENV = [
        'paymob' => [
            'secret_key' => 'PAYMOB_SECRET_KEY',
            'public_key' => 'PAYMOB_PUBLIC_KEY',
            'integration_ids' => 'PAYMOB_INTEGRATION_IDS',
            'hmac_secret' => 'PAYMOB_HMAC_SECRET',
        ],
        'kashier' => [
            'merchant_id' => 'KASHIER_MERCHANT_ID',
            'secret_key' => 'KASHIER_SECRET_KEY',
            'api_key' => 'KASHIER_PAYMENT_API_KEY',
        ],
        'fawry' => [
            'merchant_code' => 'FAWRY_MERCHANT_CODE',
            'secure_key' => 'FAWRY_SECURE_KEY',
        ],
        'geidea' => [
            'public_key' => 'GEIDEA_PUBLIC_KEY',
            'api_password' => 'GEIDEA_API_PASSWORD',
            'callback_url' => 'GEIDEA_CALLBACK_URL',
        ],
        'myfatoorah' => [
            'api_key' => 'MYFATOORAH_API_KEY',
            'webhook_secret' => 'MYFATOORAH_WEBHOOK_SECRET',
        ],
        'tap' => [
            'secret_key' => 'TAP_SECRET_KEY',
        ],
        'hyperpay' => [
            'entity_id' => 'HYPERPAY_ENTITY_ID',
            'access_token' => 'HYPERPAY_ACCESS_TOKEN',
            'webhook_secret' => 'HYPERPAY_WEBHOOK_SECRET',
        ],
        'checkoutcom' => [
            'secret_key' => 'CHECKOUTCOM_SECRET_KEY',
            'webhook_secret' => 'CHECKOUTCOM_WEBHOOK_SECRET',
        ],
    ];

    public static function knows(string $driver): bool
    {
        return isset(self::KEYS[$driver]);
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::KEYS);
    }

    /**
     * The keys this driver is missing, each labelled with its environment
     * variable: "secret_key (PAYMOB_SECRET_KEY)".
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function missing(string $driver, array $config): array
    {
        $labels = [];

        foreach (self::KEYS[$driver] ?? [] as $key) {
            if (self::filled($config[$key] ?? null)) {
                continue;
            }

            $env = self::ENV[$driver][$key] ?? $key;
            $labels[] = $key.' ('.$env.')';
        }

        return $labels;
    }

    public static function filled(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null;
    }
}
