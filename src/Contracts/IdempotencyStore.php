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

    /**
     * Take exclusive ownership of a key for one attempt.
     *
     * Returns true to the one caller that may talk to the gateway, and false to
     * every concurrent caller, so two requests cannot both create a payment.
     * The claim must expire on its own, because a crashed request never
     * releases it.
     */
    public function claim(string $key, int $ttlSeconds): bool;

    /**
     * Drop a claim so a retry can take it after a failed attempt.
     */
    public function forget(string $key): void;
}
