<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Fawry;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over FawryPay's charge API.
 */
final readonly class FawryClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private int $timeout = 30,
    ) {}

    /**
     * POST /ECommerceWeb/Fawry/payments/charge - create a charge.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function charge(array $payload): array
    {
        $response = $this->transport('fawry', 'charge', fn (): Response => Http::acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('ECommerceWeb/Fawry/payments/charge'), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('fawry', 'charge', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('fawry', 'charge');
        }

        return $data;
    }

    /**
     * POST /ECommerceWeb/Fawry/payments/refund - refund a paid order.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function refund(array $payload): array
    {
        return $this->send('ECommerceWeb/Fawry/payments/refund', 'refund', $payload);
    }

    /**
     * POST /ECommerceWeb/api/orders/cancel-unpaid-order - cancel an unpaid order.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function cancel(array $payload): array
    {
        return $this->send('ECommerceWeb/api/orders/cancel-unpaid-order', 'cancel', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    private function send(string $path, string $operation, array $payload): array
    {
        $response = $this->transport('fawry', $operation, fn (): Response => Http::acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('fawry', $operation, $response->status(), $response->json());
        }

        // A successful cancel answers 200 with an empty body.
        if (trim($response->body()) === '') {
            return ['statusCode' => 200];
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('fawry', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
