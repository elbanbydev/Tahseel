<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tabby;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Tabby's payments API.
 *
 * Every call is authorised with the merchant's secret key as a bearer token,
 * and every call has to go to the base URL of the merchant's own region:
 * Tabby's docs say a cross-region call can answer 404 or 403.
 *
 * Amounts here are DECIMAL strings ("340.00"), not minor units.
 *
 * @see https://docs.tabby.ai/api-reference/overview
 */
final readonly class TabbyClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /api/v2/checkout - creates the session and the payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createSession(array $payload): array
    {
        return $this->unwrap('create session', $this->request()->post($this->url('api/v2/checkout'), $payload));
    }

    /**
     * GET /api/v2/payments/{id} - the payment's current state.
     *
     * @return array<string, mixed>
     */
    public function retrievePayment(string $paymentId): array
    {
        return $this->unwrap('retrieve payment', $this->request()->get($this->url('api/v2/payments/'.rawurlencode($paymentId))));
    }

    /**
     * POST /api/v2/payments/{id}/captures - captures an authorised payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function capture(string $paymentId, array $payload): array
    {
        return $this->unwrap('capture', $this->request()->post($this->url('api/v2/payments/'.rawurlencode($paymentId).'/captures'), $payload));
    }

    /**
     * POST /api/v2/payments/{id}/refunds - refunds a closed payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $paymentId, array $payload): array
    {
        return $this->unwrap('refund', $this->request()->post($this->url('api/v2/payments/'.rawurlencode($paymentId).'/refunds'), $payload));
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->secretKey)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('tabby', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('tabby', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
