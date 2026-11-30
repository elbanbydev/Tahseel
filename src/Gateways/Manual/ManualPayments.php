<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Events\PaymentFailed;
use Tahseel\Events\PaymentSucceeded;
use Tahseel\Events\WebhookReceived;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Models\ManualPayment;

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

        $account = trim((string) ($definition['account'] ?? ''));

        if ($account === '') {
            throw ConfigurationException::missing('manual', ['tahseel.drivers.manual.methods.'.$method.'.account']);
        }

        $ttl = max(1, (int) ($this->config['expires_after_minutes'] ?? 1440));

        return $this->insert([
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
    }

    /**
     * The customer says they transferred: a reference, a screenshot, or both.
     */
    public function submitProof(string $reference, ?string $transferReference = null, ?UploadedFile $proof = null): ManualPayment
    {
        $payment = $this->find($reference);

        if (! $payment->isDecidable()) {
            throw $payment->hasExpired()
                ? ManualPaymentClosedException::expired($reference)
                : ManualPaymentClosedException::forStatus($reference, $payment->status);
        }

        $path = $payment->proof_path;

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

        $transferReference = $transferReference !== null ? trim($transferReference) : '';

        $payment->forceFill([
            'status' => ManualPaymentStatus::AwaitingReview->value,
            'transfer_reference' => $transferReference === '' ? $payment->transfer_reference : $transferReference,
            'proof_path' => $path,
            'submitted_at' => CarbonImmutable::now(),
        ])->save();

        return $payment->refresh();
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

            if ($payment->hasExpired()) {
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
            $this->announce($result['payment']);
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
