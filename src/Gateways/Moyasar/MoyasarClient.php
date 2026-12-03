<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Moyasar;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Moyasar's API: JSON bodies, HTTP Basic with the
 * secret key as the username and an empty password. There is one host,
 * api.moyasar.com; test and live are separated by the key itself
 * (sk_test_... / sk_live_...).
 *
 * @see https://docs.moyasar.com/api/payments/01-create-payment
 * @see https://docs.moyasar.com/api/payments/02-fetch-payment
 * @see https://docs.moyasar.com/api/payments/05-refund-payment
 */
final readonly class MoyasarClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v1/payments - create a payment. The documented `given_id` the
     * merchant generates becomes the payment id, which is Moyasar's
     * idempotency mechanism.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPayment(array $payload): array
    {
        $response = $this->transport('moyasar', 'create payment', fn (): Response => Http::withBasicAuth($this->secretKey, '')
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($this->url('v1/payments'), $payload));

        return $this->unwrap('create payment', $response);
    }

    /**
     * GET /v1/payments/{id} - the documented server-side status check.
     *
     * @return array<string, mixed>
     */
    public function fetchPayment(string $id): array
    {
        $response = $this->transport('moyasar', 'fetch payment', fn (): Response => Http::withBasicAuth($this->secretKey, '')
            ->acceptJson()
            ->timeout($this->timeout)
            ->get($this->url('v1/payments/'.rawurlencode($id))));

        return $this->unwrap('fetch payment', $response);
    }

    /**
     * POST /v1/payments/{id}/refund - synchronous: an omitted amount
     * refunds whatever was charged, an amount is a partial refund in the
     * smallest currency unit, and a successful response already carries
     * status `refunded`.
     *
     * @return array<string, mixed>
     */
    public function refund(string $id, ?int $amount = null): array
    {
        $payload = $amount === null ? [] : ['amount' => $amount];

        $response = $this->transport('moyasar', 'refund', fn (): Response => Http::withBasicAuth($this->secretKey, '')
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($this->url('v1/payments/'.rawurlencode($id).'/refund'), $payload));

        return $this->unwrap('refund', $response);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('moyasar', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('moyasar', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
