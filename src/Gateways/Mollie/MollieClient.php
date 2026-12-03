<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Mollie;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Mollie's v2 API: JSON bodies, Bearer API key.
 * There is one host, api.mollie.com; the key prefix (test_... /
 * live_...) decides which side you are on.
 *
 * Amounts are MAJOR units carried as a 2-decimal string
 * ({currency: "EUR", value: "1000.00"}).
 *
 * @see https://docs.mollie.com/reference/create-payment
 * @see https://docs.mollie.com/reference/get-payment
 * @see https://docs.mollie.com/reference/create-refund
 */
final readonly class MollieClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v2/payments - create a payment. The documented response
     * carries _links.checkout.href, the hosted page to redirect the
     * customer to.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPayment(array $payload): array
    {
        $response = $this->transport('mollie', 'create payment', fn (): Response => $this->request()
            ->post($this->url('payments'), $payload));

        return $this->unwrap('create payment', $response);
    }

    /**
     * GET /v2/payments/{id} - the documented source of truth after a
     * webhook signal or a browser return.
     *
     * @return array<string, mixed>
     */
    public function fetchPayment(string $id): array
    {
        $response = $this->transport('mollie', 'fetch payment', fn (): Response => $this->request()
            ->get($this->url('payments/'.rawurlencode($id))));

        return $this->unwrap('fetch payment', $response);
    }

    /**
     * POST /v2/payments/{id}/refunds - the amount object is required on
     * every refund, full or partial, in MAJOR units as a string.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $id, array $payload): array
    {
        $response = $this->transport('mollie', 'refund', fn (): Response => $this->request()
            ->post($this->url('payments/'.rawurlencode($id).'/refunds'), $payload));

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->apiKey)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('mollie', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('mollie', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
