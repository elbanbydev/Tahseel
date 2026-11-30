<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Models\ManualPayment;

/**
 * Matches a forwarded "you received money" text to one open manual payment.
 *
 * It never guesses. A text is matched only when exactly one open payment is
 * waiting for exactly that amount (and that method, when the text names one).
 * Zero, or more than one, is recorded and left to a human. A receipt number
 * settles one payment ever, and the same text is handled once.
 *
 * By default a match only moves the payment to "awaiting review" with the
 * receipt attached. Approving automatically is a switch the merchant turns on:
 * an SMS can be forged or replayed by anyone who learns the forwarding secret.
 */
final readonly class TransferMatcher
{
    public const MATCHED = 'matched';

    public const APPROVED = 'approved';

    public const DUPLICATE = 'duplicate';

    public const DUPLICATE_RECEIPT = 'duplicate_receipt';

    public const UNPARSED = 'unparsed';

    public const NO_MATCH = 'no_match';

    public const AMBIGUOUS = 'ambiguous';

    public function __construct(
        private TransferParser $parser,
        private ManualPayments $payments,
        private bool $autoApprove = false,
    ) {}

    /**
     * @param  string|null  $id  anything the forwarder knows that makes this text unique (its own message id, the time it arrived)
     * @return array{outcome: string, reference: string|null}
     */
    public function handle(string $text, ?string $method = null, ?string $id = null): array
    {
        $fingerprint = hash('sha256', PatternTransferParser::normalize($text)."\n".($id ?? ''));

        $seen = DB::table('tahseel_manual_incoming')->where('fingerprint', $fingerprint)->first();

        if ($seen !== null) {
            return ['outcome' => self::DUPLICATE, 'reference' => null];
        }

        $transfer = $this->parser->parse($text, $method);

        if (! $transfer instanceof IncomingTransfer) {
            $this->log($fingerprint, $method, null, self::UNPARSED, null);

            return ['outcome' => self::UNPARSED, 'reference' => null];
        }

        $method = $transfer->method ?? $method;

        if ($transfer->receiptNumber !== null && ManualPayment::query()->where('receipt_number', $transfer->receiptNumber)->exists()) {
            $this->log($fingerprint, $method, $transfer, self::DUPLICATE_RECEIPT, null);

            return ['outcome' => self::DUPLICATE_RECEIPT, 'reference' => null];
        }

        $candidates = ManualPayment::query()
            ->whereIn('status', [ManualPaymentStatus::Pending->value, ManualPaymentStatus::AwaitingReview->value])
            ->where('expires_at', '>', CarbonImmutable::now())
            ->whereRaw('COALESCE(payable_minor, amount_minor) = ?', [$transfer->amountMinor])
            ->when($method !== null, static fn ($query) => $query->where('method', $method))
            ->limit(2)
            ->get();

        if ($candidates->isEmpty()) {
            $this->log($fingerprint, $method, $transfer, self::NO_MATCH, null);

            return ['outcome' => self::NO_MATCH, 'reference' => null];
        }

        if ($candidates->count() > 1) {
            $this->log($fingerprint, $method, $transfer, self::AMBIGUOUS, null);

            return ['outcome' => self::AMBIGUOUS, 'reference' => null];
        }

        /** @var ManualPayment $payment */
        $payment = $candidates->first();

        try {
            $payment->forceFill([
                'status' => ManualPaymentStatus::AwaitingReview->value,
                'receipt_number' => $transfer->receiptNumber,
                'transfer_reference' => $payment->transfer_reference ?? $transfer->receiptNumber,
                'matched_at' => CarbonImmutable::now(),
                'matched_via' => 'sms',
                'submitted_at' => $payment->submitted_at ?? CarbonImmutable::now(),
            ])->save();
        } catch (QueryException) {
            // Another request attached this receipt a moment ago.
            $this->log($fingerprint, $method, $transfer, self::DUPLICATE_RECEIPT, null);

            return ['outcome' => self::DUPLICATE_RECEIPT, 'reference' => null];
        }

        $outcome = self::MATCHED;

        if ($this->autoApprove) {
            try {
                $this->payments->approve($payment->reference, 'sms-matcher', 'Matched by amount from a forwarded transfer text.');
                $outcome = self::APPROVED;
            } catch (ManualPaymentClosedException) {
                // Closed between the match and the approval: leave it as it is.
            }
        }

        $this->log($fingerprint, $method, $transfer, $outcome, $payment->reference);

        if ($outcome === self::MATCHED) {
            $this->payments->announceReview($payment->refresh(), 'sms');
        }

        return ['outcome' => $outcome, 'reference' => $payment->reference];
    }

    private function log(string $fingerprint, ?string $method, ?IncomingTransfer $transfer, string $outcome, ?string $reference): void
    {
        $now = CarbonImmutable::now();

        DB::table('tahseel_manual_incoming')->insertOrIgnore([
            'fingerprint' => $fingerprint,
            'method' => $method,
            'amount_minor' => $transfer?->amountMinor,
            'sender' => $transfer?->sender,
            'receipt_number' => $transfer?->receiptNumber,
            'outcome' => $outcome,
            'payment_reference' => $reference,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
