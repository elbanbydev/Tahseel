<?php

declare(strict_types=1);

namespace Tahseel\Idempotency;

use Illuminate\Contracts\Cache\Repository;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\PaymentSession;

final readonly class CacheIdempotencyStore implements IdempotencyStore
{
    public function __construct(private Repository $cache) {}

    public function get(string $key): ?PaymentSession
    {
        $session = $this->cache->get($this->key($key));

        return $session instanceof PaymentSession ? $session : null;
    }

    public function put(string $key, PaymentSession $session, int $ttlSeconds): void
    {
        $this->cache->put($this->key($key), $session, $ttlSeconds);
    }

    public function claim(string $key, int $ttlSeconds): bool
    {
        // add() is atomic on every cache driver Laravel ships, which is what
        // makes this a lock and not a race.
        return $this->cache->add($this->key($key).':claim', 1, max(1, $ttlSeconds));
    }

    public function forget(string $key): void
    {
        $this->cache->forget($this->key($key).':claim');
    }

    private function key(string $key): string
    {
        return 'tahseel:idempotency:'.sha1($key);
    }
}
