<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\ManualPaymentAwaitingReview;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentPending;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Events\WebhookReceived;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\DuplicateTransferReferenceException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Models\ManualPayment;
use Throwable;

/**
 * The state machine behind the manual driver: opening a payment, taking the
 * customer's word for a transfer, and the human decision that settles it.
 *
 * The rules that matter live here and not in a controller: the amount and the
 * currency come from the row, never from the request; a decision needs a row
 * lock so two clicks cannot both settle; a settled payment cannot be settled
 * again, so the same event is never dispatched twice.
 */
final readonly class ManualPayments
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private Dispatcher $events,
        private array $config,
    ) {}

    public function open(PaymentRequest $request, ?string $method = null): ManualPayment
    {
        $method = $method ?? $this->defaultMethod();
        $definition = $this->methodDefinition($method);

        $account = $this->pickAccount($definition, $method);

        $this->assertWithinLimits($definition, $request->amount->minor, $method);

        $ttl = max(1, (int) ($this->config['expires_after_minutes'] ?? 1440));

        $payment = $this->insert([
            'reference' => $this->newReference(),
            'method' => $method,
            'method_label' => (string) ($definition['label'] ?? $method),
            'account' => $account,
            'merchant_reference' => $request->reference,
            'amount_minor' => $request->amount->minor,
            'currency' => $request->amount->currency,
            'customer_name' => trim($request->customer->firstName.' '.$request->customer->lastName),
            'customer_phone' => $request->customer->phone,
            'customer_email' => $request->customer->email,
            'expires_at' => CarbonImmutable::now()->addMinutes($ttl),
        ]);

        $this->audit($payment->reference, 'opened', 'system', ['method' => $method, 'amount_minor' => $payment->amount_minor]);

        return $payment;
    }

    /**
     * Append one line to the payment's trail. Never holds secrets.
     *
     * @param  array<string, mixed>|null  $detail
     */
    public function audit(string $reference, string $event, string $actor, ?array $detail = null): void
    {
        if (! (bool) ($this->config['audit']['enabled'] ?? false)) {
            return;
        }

        try {
            DB::table('tahseel_manual_events')->insert([
                'payment_reference' => $reference,
                'event' => $event,
                'actor' => mb_substr($actor, 0, 120),
                'detail' => $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR),
                'created_at' => CarbonImmutable::now(),
            ]);
        } catch (Throwable $exception) {
            // The trail is a record, not a gate: report it and carry on.
            report($exception);
        }
    }

    /**
     * Tell the application a payment now needs a human.
     */
    public function announceReview(ManualPayment $payment, string $via): void
    {
        $this->audit($payment->reference, 'proof_submitted', 'customer', [
            'transfer_reference' => $payment->transfer_reference,
            'has_proof' => $payment->proof_path !== null,
        ]);

        $this->events->dispatch(new ManualPaymentAwaitingReview($payment, $via));
    }

    /**
     * The customer says they transferred: a reference, a screenshot, or both.
     */
    public function submitProof(string $reference, ?string $transferReference = null, ?UploadedFile $proof = null): ManualPayment
    {
        $payment = $this->find($reference);

        // One transfer reference settles one payment. Compared in a normal form
        // (no padding, one space, upper case) so "ab 12" and "AB12 " are not two receipts.
        $transferReference = $transferReference !== null ? mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $transferReference))) : '';

        if ($transferReference !== '' && ManualPayment::query()
            ->where('transfer_reference', $transferReference)
            ->where('id', '!=', $payment->id)
            ->exists()) {
            throw DuplicateTransferReferenceException::forReceipt();
        }

        $path = null;

        if ($proof instanceof UploadedFile) {
            $stored = $proof->storeAs(
                'tahseel/proofs/'.$payment->reference,
                Str::uuid()->toString().'.'.($proof->guessExtension() ?: 'bin'),
                $this->disk(),
            );

            if (! is_string($stored) || $stored === '') {
                throw new ConfigurationException('Tahseel could not store the payment proof. Check the configured disk in tahseel.drivers.manual.proof.disk.');
            }

            $path = $stored;
        }

        $previousPath = null;

        try {
            $payment = DB::transaction(function () use ($reference, $transferReference, $path, &$previousPath): ManualPayment {
                // Lock the row: an expiry or a human decision that lands while the
                // screenshot was uploading must win, or a settled payment comes
                // back to life after the application was told it failed.
                $payment = ManualPayment::query()->where('reference', $reference)->lockForUpdate()->first();

                if (! $payment instanceof ManualPayment) {
                    throw ManualPaymentNotFoundException::forReference($reference);
                }

                if (! $payment->isDecidable()) {
                    throw $payment->hasExpired()
                        ? ManualPaymentClosedException::expired($reference)
                        : ManualPaymentClosedException::forStatus($reference, $payment->status);
                }

                if ($transferReference !== '' && ManualPayment::query()
                    ->where('transfer_reference', $transferReference)
                    ->where('id', '!=', $payment->id)
                    ->exists()) {
                    throw DuplicateTransferReferenceException::forReceipt();
                }

                $previousPath = $payment->proof_path;

                $payment->forceFill([
                    'status' => ManualPaymentStatus::AwaitingReview->value,
                    'transfer_reference' => $transferReference === '' ? $payment->transfer_reference : $transferReference,
                    'proof_path' => $path ?? $payment->proof_path,
                    'submitted_at' => CarbonImmutable::now(),
                ])->save();

                return $payment;
            });
        } catch (Throwable $exception) {
            // A refused proof leaves nothing behind: not on a duplicate
            // reference, not on a closed payment.
            if ($path !== null) {
                Storage::disk($this->disk())->delete($path);
            }

            // Two customers sent the same reference at the same moment: the unique index decides.
            if ($exception instanceof QueryException && $transferReference !== ''
                && ManualPayment::query()->where('transfer_reference', $transferReference)->where('reference', '!=', $reference)->exists()) {
                throw DuplicateTransferReferenceException::forReceipt();
            }

            throw $exception;
        }

        // A resubmitted screenshot replaces the old one; the old file goes.
        if ($path !== null && $previousPath !== null && $previousPath !== $path) {
            Storage::disk($this->disk())->delete($previousPath);
        }

        $payment->refresh();
        $this->announceReview($payment, 'customer');

        return $payment;
    }

    /**
     * A human confirmed the money arrived. The amount is whatever the row says.
     *
     * @return array{payment: ManualPayment, changed: bool}
     */
    public function approve(string $reference, string $by, ?string $note = null): array
    {
        return $this->decide($reference, ManualPaymentStatus::Approved, $by, $note);
    }

    /**
     * A human said the money did not arrive.
     *
     * @return array{payment: ManualPayment, changed: bool}
     */
    public function reject(string $reference, string $by, ?string $note = null): array
    {
        return $this->decide($reference, ManualPaymentStatus::Rejected, $by, $note);
    }

    /**
     * Give a rejected or expired payment back to a human: a mistyped transfer
     * reference, a receipt number a stranger attached first, a decision made
     * too fast. An approved payment can never come back this way: the money
     * was confirmed, and reversing that is a refund, which the manual driver
     * does not do.
     *
     * @return array{payment: ManualPayment, changed: bool}
     */
    public function reopen(string $reference, string $by, ?string $note = null): array
    {
        /** @var array{payment: ManualPayment, changed: bool} $result */
        $result = DB::transaction(function () use ($reference): array {
            $payment = ManualPayment::query()->where('reference', $reference)->lockForUpdate()->first();

            if (! $payment instanceof ManualPayment) {
                throw ManualPaymentNotFoundException::forReference($reference);
            }

            if ($payment->status->isOpen() || $payment->status === ManualPaymentStatus::Approved) {
                throw ManualPaymentClosedException::forStatus($reference, $payment->status);
            }

            $ttl = max(1, (int) ($this->config['expires_after_minutes'] ?? 1440));

            // Back to the state the row itself supports: a payment with proof
            // waits on a human again; one without starts a fresh window.
            $hasProof = $payment->submitted_at !== null
                || $payment->transfer_reference !== null
                || $payment->proof_path !== null;

            $payment->forceFill([
                'status' => ($hasProof ? ManualPaymentStatus::AwaitingReview : ManualPaymentStatus::Pending)->value,
                'expires_at' => CarbonImmutable::now()->addMinutes($ttl),
                'decided_at' => null,
                'decided_by' => null,
                'decision_note' => null,
            ])->save();

            return ['payment' => $payment, 'changed' => true];
        });

        if ($result['changed']) {
            // The application hears about the reopening first: it may have
            // marked the order failed and needs to un-fail it.
            $this->announceReopen($result['payment']);
            $this->audit($reference, 'reopened', $by, $note === null ? null : ['note' => mb_substr($note, 0, 500)]);
        }

        return $result;
    }

    /**
     * A reopened payment is pending again; the application hears it through
     * the same event a gateway's pending callback raises.
     */
    private function announceReopen(ManualPayment $payment): void
    {
        $event = new WebhookEvent(
            gateway: ManualGateway::NAME,
            status: PaymentStatus::Pending,
            transactionId: $payment->reference,
            orderId: $payment->reference,
            reference: $payment->merchant_reference,
            amount: new Money($payment->amount_minor, $payment->currency),
            success: false,
            pending: true,
            refunded: false,
            voided: false,
            createdAt: CarbonImmutable::now()->toIso8601String(),
            raw: [
                'reference' => $payment->reference,
                'method' => $payment->method,
                'merchant_reference' => $payment->merchant_reference,
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'reopened' => true,
            ],
        );

        $this->events->dispatch(new WebhookReceived($event));
        $this->events->dispatch(new PaymentPending($event));
    }

    /**
     * Close a payment nobody confirmed in time. The rest of the application
     * hears it as a failed payment.
     *
     * @return array{payment: ManualPayment, changed: bool}
     */
    public function expire(string $reference): array
    {
        return $this->decide($reference, ManualPaymentStatus::Expired, 'system', 'Expired before it was confirmed.');
    }

    /**
     * Close every open payment whose window has passed. Returns how many.
     */
    public function expireOverdue(): int
    {
        // A payment whose customer already sent proof is waiting for a human, not
        // abandoned: it is left alone unless `expire_awaiting_review` is on.
        $statuses = [ManualPaymentStatus::Pending->value];

        if ((bool) ($this->config['expire_awaiting_review'] ?? false)) {
            $statuses[] = ManualPaymentStatus::AwaitingReview->value;
        }

        $count = 0;

        ManualPayment::query()
            ->whereIn('status', $statuses)
            ->where('expires_at', '<', CarbonImmutable::now())
            ->orderBy('id')
            ->pluck('reference')
            ->each(function (string $reference) use (&$count): void {
                if ($this->expire($reference)['changed']) {
                    $count++;
                }
            });

        return $count;
    }

    public function find(string $reference): ManualPayment
    {
        $payment = ManualPayment::query()->where('reference', $reference)->first();

        if (! $payment instanceof ManualPayment) {
            throw ManualPaymentNotFoundException::forReference($reference);
        }

        return $payment;
    }

    public function disk(): string
    {
        $disk = $this->config['proof']['disk'] ?? null;

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    /**
     * @return array{payment: ManualPayment, changed: bool}
     */
    private function decide(string $reference, ManualPaymentStatus $decision, string $by, ?string $note): array
    {
        /** @var array{payment: ManualPayment, changed: bool} $result */
        $result = DB::transaction(function () use ($reference, $decision, $by, $note): array {
            $payment = ManualPayment::query()->where('reference', $reference)->lockForUpdate()->first();

            if (! $payment instanceof ManualPayment) {
                throw ManualPaymentNotFoundException::forReference($reference);
            }

            if ($payment->status === $decision) {
                return ['payment' => $payment, 'changed' => false];
            }

            if (! $payment->status->isOpen()) {
                throw ManualPaymentClosedException::forStatus($reference, $payment->status);
            }

            // A payment the customer has already answered (proof sent) is a human's to
            // decide, however late. Only one nobody has answered is refused after its window.
            if ($decision !== ManualPaymentStatus::Expired && $payment->status === ManualPaymentStatus::Pending && $payment->hasExpired()) {
                throw ManualPaymentClosedException::expired($reference);
            }

            $payment->forceFill([
                'status' => $decision->value,
                'decided_at' => CarbonImmutable::now(),
                'decided_by' => $by,
                'decision_note' => $note,
            ])->save();

            return ['payment' => $payment, 'changed' => true];
        });

        if ($result['changed']) {
            // The application hears about the decision first: a failing audit
            // write must never swallow a payment event.
            $this->announce($result['payment']);
            $this->audit($reference, $decision->value, $by, $note === null ? null : ['note' => mb_substr($note, 0, 500)]);
        }

        return $result;
    }

    /**
     * The rest of the application hears about a manual payment through the same
     * events as a gateway callback, so nothing downstream has to care which it was.
     */
    private function announce(ManualPayment $payment): void
    {
        $event = new WebhookEvent(
            gateway: ManualGateway::NAME,
            status: $payment->status === ManualPaymentStatus::Approved ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            transactionId: $payment->reference,
            orderId: $payment->reference,
            reference: $payment->merchant_reference,
            amount: new Money($payment->amount_minor, $payment->currency),
            success: $payment->status === ManualPaymentStatus::Approved,
            pending: false,
            refunded: false,
            voided: false,
            createdAt: $payment->decided_at?->toIso8601String(),
            raw: [
                'reference' => $payment->reference,
                'method' => $payment->method,
                'merchant_reference' => $payment->merchant_reference,
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'transfer_reference' => $payment->transfer_reference,
                'decided_by' => $payment->decided_by,
                'decided_at' => $payment->decided_at?->toIso8601String(),
            ],
        );

        $this->events->dispatch(new WebhookReceived($event));
        $this->events->dispatch($payment->status === ManualPaymentStatus::Approved
            ? new PaymentSucceeded($event)
            : new PaymentFailed($event));
    }

    /**
     * @return array<string, mixed>
     */
    private function methodDefinition(string $method): array
    {
        $methods = $this->config['methods'] ?? [];
        $definition = is_array($methods) ? ($methods[$method] ?? null) : null;

        if (! is_array($definition)) {
            $known = is_array($methods) ? implode(', ', array_keys($methods)) : '';

            throw new InvalidPaymentRequestException(sprintf(
                'The manual driver does not know the method [%s]. Configured methods: %s.',
                $method,
                $known === '' ? '(none)' : $known,
            ));
        }

        return $definition;
    }

    private function defaultMethod(): string
    {
        $configured = $this->config['default_method'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $methods = $this->config['methods'] ?? [];
        $first = is_array($methods) ? array_key_first($methods) : null;

        if (! is_string($first)) {
            throw new ConfigurationException('The manual driver has no methods configured. Add tahseel.drivers.manual.methods to your configuration.');
        }

        return $first;
    }

    /**
     * A method has one `account`, or several in `accounts`. With several, the
     * one with the fewest open payments takes the next, so no single wallet is
     * pushed over its own daily limit by the shop.
     *
     * @param  array<string, mixed>  $definition
     */
    private function pickAccount(array $definition, string $method): string
    {
        $accounts = is_array($definition['accounts'] ?? null) ? $definition['accounts'] : [];
        $accounts = array_values(array_filter(array_map(static fn ($a): string => trim((string) $a), $accounts), static fn (string $a): bool => $a !== ''));

        if ($accounts === []) {
            $single = trim((string) ($definition['account'] ?? ''));

            if ($single === '') {
                throw ConfigurationException::missing('manual', ['tahseel.drivers.manual.methods.'.$method.'.account']);
            }

            return $single;
        }

        $open = ManualPayment::query()
            ->where('method', $method)
            ->whereIn('account', $accounts)
            ->whereIn('status', [ManualPaymentStatus::Pending->value, ManualPaymentStatus::AwaitingReview->value])
            ->where('expires_at', '>', CarbonImmutable::now())
            ->selectRaw('account, COUNT(*) as total')
            ->groupBy('account')
            ->pluck('total', 'account');

        usort($accounts, static fn (string $a, string $b): int => (int) ($open[$a] ?? 0) <=> (int) ($open[$b] ?? 0));

        return $accounts[0];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function assertWithinLimits(array $definition, int $minor, string $method): void
    {
        $min = isset($definition['min_minor']) ? (int) $definition['min_minor'] : null;
        $max = isset($definition['max_minor']) ? (int) $definition['max_minor'] : null;

        if ($min !== null && $minor < $min) {
            throw new InvalidPaymentRequestException(sprintf('The [%s] method accepts at least %d minor units per payment.', $method, $min));
        }

        if ($max !== null && $minor > $max) {
            throw new InvalidPaymentRequestException(sprintf('The [%s] method accepts at most %d minor units per payment.', $method, $max));
        }
    }

    /**
     * A reference the customer reads out loud: short, uppercase, unambiguous.
     */
    private function newReference(): string
    {
        return 'MAN-'.Str::upper(Str::random(10));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function insert(array $attributes): ManualPayment
    {
        // The unique index is the real guarantee; a clash is vanishingly rare
        // and a retry costs nothing.
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return ManualPayment::open($attributes);
            } catch (QueryException $exception) {
                if ($attempt === 3 || ! str_contains($exception->getMessage(), 'reference')) {
                    throw $exception;
                }

                $attributes['reference'] = $this->newReference();
            }
        }

        throw new ConfigurationException('Tahseel could not open a manual payment.');
    }
}
