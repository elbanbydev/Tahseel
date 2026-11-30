<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

/**
 * Reads one forwarded text. Returns null for anything that is not a clear
 * "money received" message: an unreadable text must never become a payment.
 */
interface TransferParser
{
    public function parse(string $text, ?string $method = null): ?IncomingTransfer;
}
