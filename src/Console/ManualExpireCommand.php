<?php

declare(strict_types=1);

namespace Tahseel\Console;

use Illuminate\Console\Command;
use Tahseel\Gateways\Manual\ManualPayments;

/**
 * Closes manual payments nobody confirmed in time. Schedule it, for example
 * `$schedule->command('tahseel:manual:expire')->everyFiveMinutes();`.
 */
final class ManualExpireCommand extends Command
{
    protected $signature = 'tahseel:manual:expire';

    protected $description = 'Close manual payments whose window has passed';

    public function handle(ManualPayments $payments): int
    {
        $count = $payments->expireOverdue();

        $this->line(sprintf('Expired %d manual payment%s.', $count, $count === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
