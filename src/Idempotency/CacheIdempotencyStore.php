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

    private function key(string $key): string
    {
        return 'tahseel:idempotency:'.sha1($key);
    }
}
