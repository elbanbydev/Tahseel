<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * Everything a gateway needs to start one payment attempt.
 */
final readonly class PaymentRequest
{
    /**
     * @param  list<LineItem>  $items
     * @param  array<string, mixed>  $extras  Merchant data echoed back on the callback.
     * @param  string|null  $method  Which payment method to use when the gateway offers several
     *                               ("pay_at_fawry", "card", "wallet"). Gateways that take their
     *                               methods from configuration ignore it.
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public Customer $customer,
        public array $items = [],
        public array $extras = [],
        public ?string $description = null,
        public ?string $notificationUrl = null,
        public ?string $redirectionUrl = null,
        public ?int $expirationSeconds = null,
        public ?string $idempotencyKey = null,
        public ?string $method = null,
    ) {
        if (trim($reference) === '') {
            throw new InvalidPaymentRequestException('A payment needs a reference so callbacks can be matched to your order.');
        }

        if (mb_strlen($reference) > 100) {
            throw new InvalidPaymentRequestException('A payment reference cannot be longer than 100 characters.');
        }

        if ($amount->minor <= 0) {
            throw new InvalidPaymentRequestException('A payment amount must be greater than zero.');
        }

        if ($expirationSeconds !== null && $expirationSeconds < 1) {
            throw new InvalidPaymentRequestException('An intention expiration must be at least one second.');
        }
    }

    public static function make(string $reference, Money $amount, Customer $customer): self
    {
        return new self($reference, $amount, $customer);
    }

    /**
     * Ask for a specific payment method where the gateway offers several.
     */
    public function withMethod(?string $method): self
    {
        return new self(
            $this->reference,
            $this->amount,
            $this->customer,
            $this->items,
            $this->extras,
            $this->description,
            $this->notificationUrl,
            $this->redirectionUrl,
            $this->expirationSeconds,
            $this->idempotencyKey,
            $method,
        );
    }

    public function withIdempotencyKey(?string $key): self
    {
        return new self(
            $this->reference,
            $this->amount,
            $this->customer,
            $this->items,
            $this->extras,
            $this->description,
            $this->notificationUrl,
            $this->redirectionUrl,
            $this->expirationSeconds,
            $key,
            $this->method,
        );
    }
}
