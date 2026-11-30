<?php

declare(strict_types=1);

namespace Tahseel\Webhooks;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Tahseel\Data\WebhookEvent;
use Throwable;

/**
 * Decides what to do with a verified callback before anything is dispatched.
 *
 * Two things go wrong in production and neither is the merchant's fault: the
 * same callback arrives twice, and callbacks arrive out of order (a retried
 * older status landing after a newer one).
 */
final readonly class WebhookGuard
{
    public function __construct(private CacheFactory $cache) {}

    public function isDuplicate(WebhookEvent $event): bool
    {
        $config = $this->config();

        if (! (bool) ($config['deduplicate'] ?? true)) {
            return false;
        }

        return ! $this->store($config)->add('tahseel:webhook:'.$this->key($event), true, $this->ttl($config));
    }

    /**
     * An event older than one already handled for the same order is dropped.
     * A callback with no readable timestamp is never treated as stale.
     */
    public function isStale(WebhookEvent $event): bool
    {
        $config = $this->config();

        if (! (bool) ($config['ordering'] ?? true)) {
            return false;
        }

        $occurredAt = $this->occurredAt($event);
        $reference = $event->reference ?? $event->orderId;

        if ($occurredAt === null || $reference === null || trim($reference) === '') {
            return false;
        }

        $store = $this->store($config);
        $key = 'tahseel:webhook:last:'.$event->gateway.':'.$reference;
        $ttl = $this->ttl($config);

        $decide = function () use ($store, $key, $occurredAt, $ttl): bool {
            $last = $store->get($key);

            if (is_numeric($last) && $occurredAt < (int) $last) {
                return true;
            }

            if (! is_numeric($last) || $occurredAt > (int) $last) {
                $store->put($key, $occurredAt, $ttl);
            }

            return false;
        };

        // Read-then-write is a race, so where the cache store can lock, the
        // pair runs under a short lock. Stores that cannot lock keep the
        // best-effort behaviour, which the audit documents.
        $backend = $store instanceof \Illuminate\Cache\Repository ? $store->getStore() : null;

        if ($backend instanceof LockProvider) {
            try {
                /** @var bool $stale */
                $stale = $backend->lock($key.':lock', 5)->block(3, $decide);

                return $stale;
            } catch (LockTimeoutException) {
                return $decide();
            }
        }

        return $decide();
    }

    private function occurredAt(WebhookEvent $event): ?int
    {
        if ($event->createdAt === null || trim($event->createdAt) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($event->createdAt)->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    private function key(WebhookEvent $event): string
    {
        $transaction = trim($event->transactionId);

        if ($transaction !== '') {
            return $event->gateway.':tx:'.$transaction;
        }

        return $event->gateway.':payload:'.sha1((string) json_encode($event->raw));
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $config = config('tahseel.webhooks');

        return is_array($config) ? $config : [];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function store(array $config): Repository
    {
        $store = $config['store'] ?? null;

        return is_string($store) && $store !== '' ? $this->cache->store($store) : $this->cache->store();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function ttl(array $config): int
    {
        return (int) ($config['dedupe_ttl'] ?? 172800);
    }
}
