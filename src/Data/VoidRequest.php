<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * One void: cancelling a payment before it settles.
 *
 * A void is not a refund. Card networks allow it the same day, before the
 * payment settles; after that the gateway wants a refund instead.
 */
final readonly class VoidRequest
{
    public function __construct(
        public ?string $transactionId = null,
        public ?string $orderId = null,
        public ?Money $amount = null,
        public ?string $reason = null,
    ) {
        if (($transactionId === null || trim($transactionId) === '') && ($orderId === null || trim($orderId) === '')) {
            throw new InvalidPaymentRequestException('A void needs the transaction id or the order id the gateway returned.');
        }

        if ($amount !== null && $amount->minor <= 0) {
            throw new InvalidPaymentRequestException('A void amount must be greater than zero.');
        }
    }

    public static function forTransaction(string $transactionId, ?string $reason = null): self
    {
        return new self(transactionId: $transactionId, reason: $reason);
    }

    public static function forOrder(string $orderId, ?Money $amount = null, ?string $reason = null): self
    {
        return new self(orderId: $orderId, amount: $amount, reason: $reason);
    }
}
