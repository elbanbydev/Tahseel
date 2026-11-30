<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Fawry;

use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;

/**
 * Thin HTTP layer over FawryPay's charge API.
 */
final readonly class FawryClient
{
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
        $response = Http::acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('ECommerceWeb/Fawry/payments/charge'), $payload);

        if ($response->failed()) {
            throw GatewayException::fromResponse('fawry', 'charge', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('fawry', 'charge');
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
