<?php

declare(strict_types=1);

namespace Tahseel\Data;

/**
 * The result of starting a payment: where to send the payer and what to store
 * so the callback can be matched later.
 */
final readonly class PaymentSession
{
    /**
     * @param  array<string, mixed>  $raw  The gateway's own response, untouched.
     */
    public function __construct(
        public string $gateway,
        public string $reference,
        public string $intentionId,
        public ?string $orderId,
        public string $checkoutUrl,
        public ?string $clientSecret = null,
        public array $raw = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gateway' => $this->gateway,
            'reference' => $this->reference,
            'intention_id' => $this->intentionId,
            'order_id' => $this->orderId,
            'client_secret' => $this->clientSecret,
            'checkout_url' => $this->checkoutUrl,
            'raw' => $this->raw,
        ];
    }
}
