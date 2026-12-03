<?php

declare(strict_types=1);

namespace Tahseel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Models\ManualPayment;

/**
 * Deletes stored customer receipts of decided payments older than a given
 * age. A receipt is personal data (a name, a wallet number, sometimes a
 * national ID in the photo); keeping it after the decision serves no one and
 * widens the damage of a leak. Only approved and rejected payments are
 * pruned: anything still open may still need its receipt.
 *
 * Schedule it, for example
 * `$schedule->command('tahseel:manual:prune-proofs --days=30')->daily();`.
 */
final class ManualPruneProofsCommand extends Command
{
    private ManualPayments $payments;

    protected $signature = 'tahseel:manual:prune-proofs {--days=30 : Delete receipts of payments decided at least this many days ago}';

    protected $description = 'Delete stored receipts of decided manual payments older than a given age';

    public function handle(ManualPayments $payments): int
    {
        $this->payments = $payments;

        $daysOption = $this->option('days');
        $days = is_numeric($daysOption) ? (int) $daysOption : 0;

        if ($days < 1) {
            $this->error('The --days option must be a positive number of days.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $pruned = 0;

        ManualPayment::query()
            ->whereIn('status', [ManualPaymentStatus::Approved->value, ManualPaymentStatus::Rejected->value])
            ->whereNotNull('proof_path')
            ->where('decided_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($payments) use (&$pruned): void {
                $disk = Storage::disk($this->payments->disk());

                foreach ($payments as $payment) {
                    /** @var ManualPayment $payment */
                    $path = $payment->proof_path;

                    if (is_string($path) && $path !== '') {
                        $disk->delete($path);
                    }

                    $payment->forceFill(['proof_path' => null])->save();
                    $pruned++;
                }
            });

        $this->line(sprintf('Pruned %d receipt%s of payments decided before %s.', $pruned, $pruned === 1 ? '' : 's', $cutoff->toDateTimeString()));

        return self::SUCCESS;
    }
}
