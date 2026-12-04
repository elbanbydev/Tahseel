<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tamara;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Tamara's payments API.
 *
 * Every call carries the merchant's API token as a bearer token. Sandbox is
 * https://api-sandbox.tamara.co, production https://api.tamara.co.
 *
 * Amounts here are MAJOR units in an {amount, currency} object, not minor
 * units.
 *
 * @see https://docs.tamara.co/docs/direct-quick-start-guide
 */
final readonly class TamaraClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $apiToken,
        private int $timeout = 30,
    ) {}

    /**
     * POST /checkout - creates the checkout session and returns its url.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCheckout(array $payload): array
    {
        return $this->unwrap('create checkout', $this->request()->post($this->url('checkout'), $payload));
    }

    /**
     * GET /merchants/orders/{orderId} - the order's current state.
     *
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array
    {
        return $this->unwrap('get order', $this->request()->get($this->url('merchants/orders/'.rawurlencode($orderId))));
    }

    /**
     * POST /orders/{orderId}/authorise - confirms an approved order.
     *
     * @return array<string, mixed>
     */
    public function authorise(string $orderId): array
    {
        return $this->unwrap('authorise', $this->request()->post($this->url('orders/'.rawurlencode($orderId).'/authorise')));
    }

    /**
     * POST /payments/simplified-refund/{orderId} - a full or partial refund.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $orderId, array $payload): array
    {
        return $this->unwrap('refund', $this->request()->post($this->url('payments/simplified-refund/'.rawurlencode($orderId)), $payload));
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->apiToken)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('tamara', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('tamara', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
