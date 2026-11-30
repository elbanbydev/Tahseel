<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

/**
 * What was read out of one forwarded "you received money" text.
 */
final readonly class IncomingTransfer
{
    public function __construct(
        public int $amountMinor,
        public ?string $receiptNumber = null,
        public ?string $sender = null,
        public ?string $method = null,
    ) {}
}
