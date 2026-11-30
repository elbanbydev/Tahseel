<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * One refund, full or partial.
 *
 * Gateways identify a payment differently, so the request carries both ids and
 * each driver uses the one its API takes: Paymob refunds by transaction id,
 * Kashier and Geidea by order id, Fawry by its reference number.
 */
final readonly class RefundRequest
{
    public function __construct(
        public ?string $transactionId = null,
        public ?string $orderId = null,
        public ?Money $amount = null,
        public ?string $reason = null,
    ) {
        if (($transactionId === null || trim($transactionId) === '') && ($orderId === null || trim($orderId) === '')) {
            throw new InvalidPaymentRequestException('A refund needs the transaction id or the order id the gateway returned.');
        }

        if ($amount !== null && $amount->minor <= 0) {
            throw new InvalidPaymentRequestException('A refund amount must be greater than zero.');
        }
    }

    public static function forTransaction(string $transactionId, ?Money $amount = null, ?string $reason = null): self
    {
        return new self(transactionId: $transactionId, amount: $amount, reason: $reason);
    }

    public static function forOrder(string $orderId, ?Money $amount = null, ?string $reason = null): self
    {
        return new self(orderId: $orderId, amount: $amount, reason: $reason);
    }

    /**
     * A refund without an amount returns the whole payment.
     */
    public function isFull(): bool
    {
        return $this->amount === null;
    }
}
