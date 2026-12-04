<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Square;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Square's APIs: the Checkout API (payment links),
 * the Payments API (reads) and the Refunds API.
 *
 * Every call is a Bearer token and a pinned `Square-Version` header: Square
 * answers in the shape of whichever version you name, so the version is
 * configuration rather than a constant that drifts under the driver.
 *
 * Amounts are MINOR units (12500 is $125.00).
 *
 * @see https://developer.squareup.com/reference/square/checkout-api/create-payment-link
 * @see https://developer.squareup.com/reference/square/payments-api/get-payment
 * @see https://developer.squareup.com/reference/square/refunds-api/refund-payment
 */
final readonly class SquareClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $accessToken,
        private string $version,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v2/online-checkout/payment-links - the Square-hosted page.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPaymentLink(array $payload): array
    {
        $response = $this->transport('square', 'create payment link', fn (): Response => $this->request()->post($this->url('v2/online-checkout/payment-links'), $payload));

        return $this->unwrap('create payment link', $response);
    }

    /**
     * GET /v2/payments/{id} - the documented read, and the truth behind
     * every payment notification.
     *
     * @return array<string, mixed>
     */
    public function getPayment(string $paymentId): array
    {
        $response = $this->transport('square', 'get payment', fn (): Response => $this->request()->get($this->url('v2/payments/'.rawurlencode($paymentId))));

        return $this->unwrap('get payment', $response);
    }

    /**
     * POST /v2/refunds - refunds are their own resource, keyed by the
     * payment id, and always carry an explicit amount.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(array $payload): array
    {
        $response = $this->transport('square', 'refund', fn (): Response => $this->request()->post($this->url('v2/refunds'), $payload));

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->accessToken)
            ->withHeader('Square-Version', $this->version)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('square', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('square', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
