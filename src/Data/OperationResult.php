<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Enums\PaymentStatus;

/**
 * The normalised result of a refund or a void.
 */
final readonly class OperationResult
{
    /**
     * @param  array<string, mixed>  $raw  The gateway's own response, untouched.
     */
    public function __construct(
        public string $gateway,
        public string $operation,
        public PaymentStatus $status,
        public ?string $transactionId = null,
        public ?string $orderId = null,
        public ?Money $amount = null,
        public array $raw = [],
    ) {}

    public function succeeded(): bool
    {
        return $this->status === PaymentStatus::Succeeded;
    }

    public function pending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gateway' => $this->gateway,
            'operation' => $this->operation,
            'status' => $this->status->value,
            'transaction_id' => $this->transactionId,
            'order_id' => $this->orderId,
            'amount' => $this->amount?->toMinor(),
            'currency' => $this->amount?->currency,
            'raw' => $this->raw,
        ];
    }
}
