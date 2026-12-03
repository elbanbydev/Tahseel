<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tap;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Tap's v2 REST API: Bearer-token POSTs, one host for
 * both test and live (the key decides the mode).
 *
 * @see https://developers.tap.company/reference/create-a-charge
 */
final readonly class TapClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v2/charges - create a charge; with source src_all the response
     * carries a hosted-page URL in transaction.url.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCharge(array $payload): array
    {
        return $this->call('create charge', 'post', 'v2/charges', $payload);
    }

    /**
     * GET /v2/charges/{id} - the authoritative status of a charge.
     *
     * @return array<string, mixed>
     */
    public function getCharge(string $chargeId): array
    {
        $response = $this->transport('tap', 'get charge', fn (): Response => Http::withToken($this->secretKey)
            ->acceptJson()
            ->timeout($this->timeout)
            ->get($this->url('v2/charges/'.rawurlencode($chargeId))));

        if ($response->failed()) {
            throw GatewayException::fromResponse('tap', 'get charge', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('tap', 'get charge');
        }

        return $data;
    }

    /**
     * POST /v2/refunds - refund a charge, full or partial.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createRefund(array $payload): array
    {
        return $this->call('create refund', 'post', 'v2/refunds', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $method, string $path, array $payload): array
    {
        $response = $this->transport('tap', $operation, fn (): Response => Http::withToken($this->secretKey)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->{$method}($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('tap', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('tap', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
