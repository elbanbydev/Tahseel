<?php

declare(strict_types=1);

namespace Tahseel\Console;

use Illuminate\Console\Command;
use Tahseel\TahseelManager;

/**
 * Tells a merchant, before the first payment, which driver is missing which key.
 *
 * A driver with no keys at all is reported as not configured and does not fail
 * the command; the default driver always has to be complete.
 */
final class CheckCommand extends Command
{
    protected $signature = 'tahseel:check';

    protected $description = 'Check that the configured Tahseel drivers have every key they need';

    /**
     * @var array<string, list<string>>
     */
    private const REQUIRED = [
        'paymob' => ['secret_key', 'public_key', 'integration_ids', 'hmac_secret'],
        'kashier' => ['merchant_id', 'secret_key', 'api_key'],
        'fawry' => ['merchant_code', 'secure_key'],
        'geidea' => ['public_key', 'api_password', 'callback_url'],
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const ENV = [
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
    ];

    public function handle(TahseelManager $tahseel): int
    {
        $default = $tahseel->getDefaultDriver();

        $this->line('Tahseel configuration');
        $this->line('  default gateway: '.$default);

        $webhooks = (bool) config('tahseel.webhooks.enabled', true);
        $path = (string) config('tahseel.webhooks.path', 'tahseel/webhooks/{gateway}');
        $this->line('  webhooks: '.($webhooks ? 'enabled at /'.ltrim($path, '/') : 'disabled'));
        $this->newLine();

        if (! isset(self::REQUIRED[$default])) {
            $this->error(sprintf('The default gateway [%s] is not one of the drivers Tahseel ships: %s.', $default, implode(', ', array_keys(self::REQUIRED))));

            return self::FAILURE;
        }

        $rows = [];
        $failures = 0;

        foreach (self::REQUIRED as $driver => $keys) {
            $config = $tahseel->configuration($driver);
            $set = array_values(array_filter($keys, static fn (string $key): bool => self::filled($config, $key)));

            if ($set === [] && $driver !== $default) {
                $rows[] = [$driver, 'not configured', ''];

                continue;
            }

            $missing = array_values(array_diff($keys, $set));

            if ($missing === []) {
                $rows[] = [$driver, 'ok', ''];

                continue;
            }

            $failures++;
            $rows[] = [$driver, 'missing', implode(', ', array_map(
                static fn (string $key): string => $key.' ('.(self::ENV[$driver][$key] ?? $key).')',
                $missing,
            ))];
        }

        $this->table(['driver', 'state', 'missing'], $rows);

        if ($failures > 0) {
            $this->error('Fix the missing keys above before taking a payment. The README lists what each driver needs.');

            return self::FAILURE;
        }

        $this->info('Every configured driver has the keys it needs.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function filled(array $config, string $key): bool
    {
        $value = $config[$key] ?? null;

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null;
    }
}
