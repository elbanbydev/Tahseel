<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Enums\PaymentStatus;

/**
 * A verified gateway callback, normalised.
 */
final readonly class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $raw  The gateway's own payload, untouched.
     */
    public function __construct(
        public string $gateway,
        public PaymentStatus $status,
        public string $transactionId,
        public ?string $orderId,
        public ?string $reference,
        public Money $amount,
        public bool $success,
        public bool $pending,
        public bool $refunded,
        public bool $voided,
        public ?string $pan = null,
        public ?string $createdAt = null,
        public array $raw = [],
    ) {}

    public function isSuccessful(): bool
    {
        return $this->status === PaymentStatus::Succeeded;
    }

    /**
     * Does the callback's amount match what this order was for?
     *
     * The package cannot answer that on its own: it does not store orders. The
     * application does, so this exists to make the check one line and hard to
     * forget. Compare before fulfilling anything.
     */
    public function matchesAmount(Money $expected): bool
    {
        return $this->amount->equals($expected);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gateway' => $this->gateway,
            'status' => $this->status->value,
            'transaction_id' => $this->transactionId,
            'order_id' => $this->orderId,
            'reference' => $this->reference,
            'amount' => $this->amount->toMinor(),
            'currency' => $this->amount->currency,
            'success' => $this->success,
            'pending' => $this->pending,
            'refunded' => $this->refunded,
            'voided' => $this->voided,
            'pan' => $this->pan,
            'created_at' => $this->createdAt,
        ];
    }
}
