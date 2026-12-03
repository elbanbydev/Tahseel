<?php

declare(strict_types=1);

namespace Tahseel\Gateways\CheckoutCom;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Checkout.com's API: JSON with a Bearer secret key.
 * Sandbox: https://api.sandbox.checkout.com, live: https://api.checkout.com.
 *
 * @see https://www.checkout.com/docs/payments/accept-payments/accept-a-payment-on-a-hosted-page
 */
final readonly class CheckoutComClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /hosted-payments - create a Hosted Payments Page session.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createHostedPayment(array $payload): array
    {
        return $this->call('create hosted payment', 'hosted-payments', $payload);
    }

    /**
     * POST /payments/{id}/refunds - refund a payment, full or partial.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refundPayment(string $paymentId, array $payload): array
    {
        $response = $this->transport('checkoutcom', 'refund', fn (): Response => Http::withToken($this->secretKey)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('payments/'.rawurlencode($paymentId).'/refunds'), $payload));

        // A refund is accepted asynchronously: 202 is the success shape.
        if ($response->status() !== 202 && $response->failed()) {
            throw GatewayException::fromResponse('checkoutcom', 'refund', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('checkoutcom', 'refund');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $path, array $payload): array
    {
        $response = $this->transport('checkoutcom', $operation, fn (): Response => Http::withToken($this->secretKey)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('checkoutcom', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('checkoutcom', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
