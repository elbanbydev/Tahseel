<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Support\Manager;
use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsCapture;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Contracts\SupportsVoids;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Exceptions\UnsupportedOperationException;
use Tahseel\Gateways\Fawry\FawryGateway;
use Tahseel\Gateways\Geidea\GeideaGateway;
use Tahseel\Gateways\Kashier\KashierGateway;
use Tahseel\Gateways\Manual\ManualGateway;
use Tahseel\Gateways\Manual\ManualPayments;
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
     * Refund a payment through the gateway that took it.
     */
    public function refund(RefundRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsRefunds) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'refunds');
        }

        return $gateway->refund($request);
    }

    /**
     * Capture an authorized payment through the gateway that authorized it.
     */
    public function capture(CaptureRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsCapture) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'captures');
        }

        return $gateway->capture($request);
    }

    /**
     * Void a payment through the gateway that took it.
     */
    public function void(VoidRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsVoids) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'voids');
        }

        return $gateway->void($request);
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

    protected function createManualDriver(): Gateway
    {
        return new ManualGateway($this->container->make(ManualPayments::class));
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
