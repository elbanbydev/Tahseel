<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * One line of the order. Paymob requires a name and an amount on every item.
 */
final readonly class LineItem
{
    public function __construct(
        public string $name,
        public Money $amount,
        public int $quantity = 1,
        public ?string $description = null,
        public ?string $id = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidPaymentRequestException('A line item needs a name.');
        }

        if ($quantity < 1) {
            throw new InvalidPaymentRequestException('A line item needs a quantity of at least 1.');
        }
    }

    /**
     * @return array{name: string, amount: int, quantity: int, description?: string}
     */
    public function toArray(): array
    {
        $item = [
            'name' => $this->name,
            'amount' => $this->amount->minor,
            'quantity' => $this->quantity,
        ];

        if ($this->description !== null) {
            $item['description'] = $this->description;
        }

        return $item;
    }
}
