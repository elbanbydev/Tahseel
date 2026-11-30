<?php

declare(strict_types=1);

namespace Tahseel\Contracts;

use Tahseel\Data\PaymentSession;

/**
 * Remembers the session produced for an idempotency key so a retried request
 * does not create a second intention.
 */
interface IdempotencyStore
{
    public function get(string $key): ?PaymentSession;

    public function put(string $key, PaymentSession $session, int $ttlSeconds): void;
}
