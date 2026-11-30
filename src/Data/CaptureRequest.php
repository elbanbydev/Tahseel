<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * One capture: turning an authorization into money.
 *
 * A capture only exists after an authorization, so it is addressed by the
 * transaction id of the auth transaction, not by the order.
 */
final readonly class CaptureRequest
{
    public function __construct(
        public string $transactionId,
        public ?Money $amount = null,
    ) {
        if (trim($this->transactionId) === '') {
            throw new InvalidPaymentRequestException('A capture needs the transaction id of the authorization it captures.');
        }

        if ($amount !== null && $amount->minor <= 0) {
            throw new InvalidPaymentRequestException('A capture amount must be greater than zero.');
        }
    }

    public static function forTransaction(string $transactionId, ?Money $amount = null): self
    {
        return new self(transactionId: $transactionId, amount: $amount);
    }

    /**
     * A capture without an amount takes the whole authorized amount.
     */
    public function isFull(): bool
    {
        return $this->amount === null;
    }
}
