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

        if (preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new InvalidPaymentRequestException('A payment reference cannot contain control characters.');
        }

        self::assertUrl($notificationUrl, 'notification URL');
        self::assertUrl($redirectionUrl, 'redirection URL');
    }

    /**
     * A callback or redirect URL is handed to the gateway and then to the
     * customer's browser, so only absolute http and https URLs are accepted.
     * A javascript: or file: URL here is a way to send a customer somewhere
     * hostile with the gateway's own name on the redirect.
     */
    private static function assertUrl(?string $url, string $label): void
    {
        if ($url === null) {
            return;
        }

        $scheme = parse_url(trim($url), PHP_URL_SCHEME);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new InvalidPaymentRequestException(sprintf(
                'A %s must be an absolute http or https URL; [%s] is not.',
                $label,
                mb_substr($url, 0, 200),
            ));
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
