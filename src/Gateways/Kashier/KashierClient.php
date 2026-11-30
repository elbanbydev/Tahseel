<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Kashier;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Kashier's payment sessions API.
 */
final readonly class KashierClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private string $paymentApiKey,
        private int $timeout = 30,
        private ?string $operationBaseUrl = null,
    ) {}

    /**
     * POST /v3/payment/sessions - create a hosted payment session.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function createSession(array $payload): array
    {
        $response = $this->transport('kashier', 'create session', fn (): Response => Http::withHeaders([
            'Authorization' => $this->secretKey,
            'api-key' => $this->paymentApiKey,
        ])
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('v3/payment/sessions'), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('kashier', 'create session', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('kashier', 'create session');
        }

        return $data;
    }

    /**
     * PUT /v3/orders/{orderId} - refund, void or capture an order.
     *
     * Kashier serves order operations from its FEP host, not the payment
     * sessions host, so the operation base URL is separate.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function operate(string $orderId, array $payload): array
    {
        $response = $this->transport('kashier', 'order operation', fn (): Response => Http::withHeaders(['Authorization' => $this->secretKey])
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->put($this->operationUrl($orderId), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('kashier', 'order operation', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('kashier', 'order operation');
        }

        return $data;
    }

    public function operationUrl(string $orderId): string
    {
        $base = $this->operationBaseUrl ?? $this->baseUrl;

        return rtrim($base, '/').'/v3/orders/'.rawurlencode($orderId);
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
