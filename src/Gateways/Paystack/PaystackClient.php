<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paystack;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Paystack's API: JSON with a Bearer secret key. One
 * host, api.paystack.co; test and live are separated by the key itself.
 *
 * @see https://paystack.com/docs/api/transaction/
 * @see https://paystack.com/docs/api/refund/
 */
final readonly class PaystackClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /transaction/initialize - create a transaction and its hosted
     * checkout authorization url.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initializeTransaction(array $payload): array
    {
        return $this->call('initialize transaction', 'post', 'transaction/initialize', $payload);
    }

    /**
     * GET /transaction/verify/{reference} - the documented server-side
     * status check after the customer returns.
     *
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $reference): array
    {
        return $this->call('verify transaction', 'get', 'transaction/verify/'.rawurlencode($reference));
    }

    /**
     * POST /refund - queue a refund. Completion arrives as a refund.* webhook.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createRefund(array $payload): array
    {
        return $this->call('refund', 'post', 'refund', $payload);
    }

    /**
     * Paystack wraps every response in {status, message, data}; a false
     * status on a 2xx is still a failure.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $method, string $path, array $payload = []): array
    {
        $response = $this->transport('paystack', $operation, function () use ($method, $path, $payload): Response {
            $request = Http::withToken($this->secretKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout);

            return $method === 'get'
                ? $request->get($this->url($path))
                : $request->post($this->url($path), $payload);
        });

        if ($response->failed()) {
            throw GatewayException::fromResponse('paystack', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data) || ($data['status'] ?? false) !== true || ! is_array($data['data'] ?? null)) {
            throw GatewayException::invalidResponse('paystack', $operation);
        }

        /** @var array<string, mixed> */
        return $data['data'];
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
