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

        if ($failures > 0) {
            $this->error('Fix the missing keys above before taking a payment. The README lists what each driver needs.');

            return self::FAILURE;
        }

        $this->info('Every configured driver has the keys it needs.');

        return self::SUCCESS;
    }
}
