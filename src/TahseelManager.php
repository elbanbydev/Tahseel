<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Support\Manager;
use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Gateways\Fawry\FawryGateway;
use Tahseel\Gateways\Geidea\GeideaGateway;
use Tahseel\Gateways\Kashier\KashierGateway;
use Tahseel\Gateways\Paymob\PaymobGateway;
use Tahseel\Idempotency\CacheIdempotencyStore;
use Tahseel\Idempotency\NullIdempotencyStore;

/**
 * Resolves configured gateways. Laravel's Manager gives us `extend()` so an
 * application can register its own driver without touching this package.
 */
class TahseelManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('tahseel.default', PaymobGateway::NAME);
    }

    public function gateway(?string $name = null): Gateway
    {
        return $this->driver($name);
    }

    public function createPayment(PaymentRequest $request, ?string $name = null): PaymentSession
    {
        return $this->gateway($name)->createPayment($request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = [], ?string $name = null): WebhookEvent
    {
        return $this->gateway($name)->verifyAndParseWebhook($payload, $query, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    public function configuration(string $name): array
    {
        $config = $this->config->get('tahseel.drivers.'.$name, []);

        return is_array($config) ? $config : [];
    }

    protected function createPaymobDriver(): Gateway
    {
        return new PaymobGateway($this->configuration(PaymobGateway::NAME), $this->idempotencyStore());
    }

    protected function createFawryDriver(): Gateway
    {
        return new FawryGateway($this->configuration(FawryGateway::NAME), $this->idempotencyStore());
    }

    protected function createKashierDriver(): Gateway
    {
        return new KashierGateway($this->configuration(KashierGateway::NAME), $this->idempotencyStore());
    }

    protected function createGeideaDriver(): Gateway
    {
        return new GeideaGateway($this->configuration(GeideaGateway::NAME), $this->idempotencyStore());
    }

    private function idempotencyStore(): IdempotencyStore
    {
        if (! (bool) $this->config->get('tahseel.idempotency.enabled', true)) {
            return new NullIdempotencyStore;
        }

        $store = $this->config->get('tahseel.idempotency.store');

        $cache = is_string($store) && $store !== ''
            ? $this->container->make('cache')->store($store)
            : $this->container->make('cache')->store();

        return new CacheIdempotencyStore($cache);
    }
}
