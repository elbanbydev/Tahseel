<?php

declare(strict_types=1);

namespace Tahseel\Data;

use JsonSerializable;
use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * An amount held in the currency's smallest unit (piastres for EGP), the way
 * every Egyptian gateway expects it.
 */
final readonly class Money implements JsonSerializable
{
    public function __construct(
        public int $minor,
        public string $currency = 'EGP',
    ) {
        if ($minor < 0) {
            throw new InvalidPaymentRequestException('An amount cannot be negative.');
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidPaymentRequestException(sprintf('Currency [%s] must be a 3-letter ISO 4217 code.', $currency));
        }
    }

    public static function minor(int $minor, string $currency = 'EGP'): self
    {
        return new self($minor, $currency);
    }

    /**
     * Build an amount from major units, e.g. Money::of('250.50', 'EGP').
     */
    public static function of(int|float|string $amount, string $currency = 'EGP'): self
    {
        $value = trim(is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount);

        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            throw new InvalidPaymentRequestException(sprintf('Cannot read [%s] as a major-unit amount.', $value));
        }

        // Twelve digits of major units is 999,999,999,999.99, far past any
        // real Egyptian payment and still inside a 64-bit integer in minor
        // units. Anything longer is rejected instead of silently overflowing.
        if (strlen($matches[1]) > 12) {
            throw new InvalidPaymentRequestException(sprintf('Cannot read [%s] as a major-unit amount: it is too large.', $value));
        }

        $minor = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return new self($minor, $currency);
    }

    public function toMinor(): int
    {
        return $this->minor;
    }

    public function toMajor(): float
    {
        return $this->minor / 100;
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    /**
     * The amount in major units as a plain decimal string, e.g. "250.00".
     * Gateways that take decimals get this instead of a float.
     */
    public function toDecimalString(): string
    {
        return sprintf('%d.%02d', intdiv($this->minor, 100), $this->minor % 100);
    }

    public function format(): string
    {
        return number_format($this->toMajor(), 2, '.', ',').' '.$this->currency;
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->minor, 'currency' => $this->currency];
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
