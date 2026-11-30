<?php

declare(strict_types=1);

namespace Tahseel\Console;

use Illuminate\Console\Command;
use Tahseel\Gateways\Manual\KnownPatterns;

/**
 * Lists the optional transfer-text presets with their source and confidence.
 */
final class ManualPatternsCommand extends Command
{
    protected $signature = 'tahseel:manual:patterns';

    protected $description = 'List the optional transfer-text patterns, where each came from and how far to trust it';

    public function handle(): int
    {
        foreach (KnownPatterns::all() as $name => $preset) {
            $this->line(sprintf('%s  [%s]  method: %s', $name, $preset['confidence'], $preset['method']));
            $this->line('  source: '.$preset['source']);
            $this->line('  note:   '.$preset['note']);
        }

        $this->line('');
        $this->line('Off until named in tahseel.drivers.manual.incoming.presets. Never checked against a text on a real phone by Tahseel.');

        return self::SUCCESS;
    }
}
