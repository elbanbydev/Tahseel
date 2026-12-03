<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Stripe;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Stripe's API: form-encoded bodies, HTTP Basic with
 * the secret key as the username. There is one host, api.stripe.com; test
 * and live are separated by the key itself (sk_test_... / sk_live_...).
 *
 * @see https://docs.stripe.com/api/checkout/sessions/create
 * @see https://docs.stripe.com/api/refunds/create
 */
final readonly class StripeClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v1/checkout/sessions - create a Checkout Session (mode payment).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCheckoutSession(array $payload): array
    {
        return $this->call('create checkout session', 'v1/checkout/sessions', $payload);
    }

    /**
     * POST /v1/refunds - refund a payment intent or charge. An omitted
     * amount refunds whatever is left; an amount is a partial refund.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createRefund(array $payload): array
    {
        return $this->call('refund', 'v1/refunds', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $path, array $payload): array
    {
        $response = $this->transport('stripe', $operation, fn (): Response => Http::withBasicAuth($this->secretKey, '')
            ->asForm()
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('stripe', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('stripe', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
