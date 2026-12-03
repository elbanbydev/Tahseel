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

    public function handle(TahseelManager $tahseel): int
    {
        $default = $tahseel->getDefaultDriver();

        $this->line('Tahseel configuration');
        $this->line('  default gateway: '.$default);

        $webhooks = (bool) config('tahseel.webhooks.enabled', true);
        $path = (string) config('tahseel.webhooks.path', 'tahseel/webhooks/{gateway}');
        $this->line('  webhooks: '.($webhooks ? 'enabled at /'.ltrim($path, '/') : 'disabled'));
        $this->newLine();

        if (! DriverRequirements::knows($default)) {
            $this->error(sprintf('The default gateway [%s] is not one of the drivers Tahseel ships: %s.', $default, implode(', ', DriverRequirements::names())));

            return self::FAILURE;
        }

        $rows = [];
        $failures = 0;

        foreach (DriverRequirements::KEYS as $driver => $keys) {
            $config = $tahseel->configuration($driver);
            $missing = DriverRequirements::missing($driver, $config);

            if ($missing === []) {
                $rows[] = [$driver, 'ok', ''];

                continue;
            }

            $set = array_filter($keys, static fn (string $key): bool => DriverRequirements::filled($config[$key] ?? null));

            if ($set === [] && $driver !== $default) {
                $rows[] = [$driver, 'not configured', ''];

                continue;
            }

            $failures++;
            $rows[] = [$driver, 'missing', implode(', ', $missing)];
        }

        $this->table(['driver', 'state', 'missing'], $rows);

        foreach ($this->warnings($tahseel) as $warning) {
            $this->warn($warning);
        }

        if ($failures > 0) {
            $this->error('Fix the missing keys above before taking a payment. The README lists what each driver needs.');

            return self::FAILURE;
        }

        $this->info('Every configured driver has the keys it needs.');

        return self::SUCCESS;
    }

    /**
     * Things that are not missing keys but would still bite in production.
     * Warnings never fail the command; only missing keys do.
     *
     * @return list<string>
     */
    private function warnings(TahseelManager $tahseel): array
    {
        $warnings = [];

        // A plain-HTTP base URL means card data and callbacks travel in clear.
        foreach (DriverRequirements::names() as $driver) {
            $config = $tahseel->configuration($driver);

            foreach (['base_url', 'operation_base_url', 'callback_url'] as $key) {
                $url = $config[$key] ?? null;

                if (is_string($url) && $url !== '' && ! str_starts_with($url, 'https://')) {
                    $warnings[] = sprintf('[%s] %s is not HTTPS (%s): traffic to or from the gateway would travel unencrypted.', $driver, $key, $url);
                }
            }
        }

        // Webhooks over plain HTTP can be read and replayed by anyone on the path.
        if ((bool) config('tahseel.webhooks.enabled', true) && $this->laravel->environment('production')) {
            $appUrl = config('app.url');

            if (is_string($appUrl) && $appUrl !== '' && ! str_starts_with($appUrl, 'https://')) {
                $warnings[] = sprintf('APP_URL is not HTTPS (%s) while the app is in production: gateway callbacks would arrive unencrypted.', $appUrl);
            }
        }

        // A volatile cache store forgets idempotency keys between requests, so
        // a retried checkout would open a second payment at the gateway.
        if ((bool) config('tahseel.idempotency.enabled', true)) {
            $store = config('tahseel.idempotency.store');
            $store = is_string($store) && $store !== '' ? $store : (string) config('cache.default');
            $driver = config('cache.stores.'.$store.'.driver');

            if (in_array($driver, ['array', 'null'], true)) {
                $warnings[] = sprintf('Idempotency uses the [%s] cache store, which forgets keys between requests: a retried request could open a second payment. Point tahseel.idempotency.store at a persistent store.', $store);
            }
        }

        // Receipts on the public disk are downloadable by anyone who guesses the path.
        $manual = (array) config('tahseel.drivers.manual', []);
        if ((bool) ($manual['enabled'] ?? true)) {
            $disk = is_array($manual['proof'] ?? null) ? ($manual['proof']['disk'] ?? 'local') : 'local';

            if ($disk === 'public') {
                $warnings[] = 'Manual payment receipts are stored on the [public] disk: customer receipts would be downloadable by URL. Use a private disk.';
            }
        }

        return $warnings;
    }
}
