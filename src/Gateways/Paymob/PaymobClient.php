<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paymob;

use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;

/**
 * Thin HTTP layer over the Paymob Intention API.
 */
final readonly class PaymobClient
{
    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v1/intention/ - create a payment intention.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function createIntention(array $payload): array
    {
        $response = Http::withToken($this->secretKey, 'Token')
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('v1/intention/'), $payload);

        if ($response->failed()) {
            throw GatewayException::fromResponse('paymob', 'create intention', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('paymob', 'create intention');
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
