<?php

declare(strict_types=1);

namespace Tahseel\Idempotency;

use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\PaymentSession;

final class NullIdempotencyStore implements IdempotencyStore
{
    public function get(string $key): ?PaymentSession
    {
        return null;
    }

    public function put(string $key, PaymentSession $session, int $ttlSeconds): void
    {
        // Deliberately does nothing.
    }

    public function claim(string $key, int $ttlSeconds): bool
    {
        // Nothing is shared here, so nothing can collide.
        return true;
    }

    public function forget(string $key): void
    {
        // Deliberately does nothing.
    }
}
