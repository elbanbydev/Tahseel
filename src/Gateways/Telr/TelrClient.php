<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Telr;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Telr's hosted payment page API.
 *
 * One endpoint does everything: POST /gateway/order.json with a `method`
 * of `create` for a payment page and `check` for a transaction status. The
 * store id and auth key travel in the body, not in a header.
 *
 * Amounts are MAJOR units as a decimal string ("9.50", never 950).
 *
 * @see https://telr-api.readme.io/reference/payment-page
 * @see https://telr-api.readme.io/reference/check-status-1
 */
final readonly class TelrClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private int $store,
        private string $authKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /gateway/order.json {method: create} - the hosted page url.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createOrder(array $payload): array
    {
        $response = $this->transport('telr', 'create order', fn (): Response => $this->request()->post($this->url(), $payload));

        return $this->unwrap('create order', $response);
    }

    /**
     * POST /gateway/order.json {method: check} - the documented status read.
     *
     * @return array<string, mixed>
     */
    public function checkOrder(string $orderRef): array
    {
        $payload = [
            'method' => 'check',
            'store' => $this->store,
            'authkey' => $this->authKey,
            'order' => ['ref' => $orderRef],
        ];

        $response = $this->transport('telr', 'check order', fn (): Response => $this->request()->post($this->url(), $payload));

        return $this->unwrap('check order', $response);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('telr', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('telr', $operation);
        }

        return $body;
    }

    private function url(): string
    {
        return rtrim($this->baseUrl, '/').'/order.json';
    }
}
