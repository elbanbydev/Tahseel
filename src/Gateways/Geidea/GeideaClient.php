<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Geidea;

use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;

/**
 * Thin HTTP layer over Geidea's create session API.
 */
final readonly class GeideaClient
{
    public function __construct(
        private string $baseUrl,
        private string $publicKey,
        private string $apiPassword,
        private int $timeout = 30,
    ) {}

    /**
     * POST /payment-intent/api/v2/direct/session - create a checkout session.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function createSession(array $payload): array
    {
        $response = Http::acceptJson()
            ->asJson()
            ->withHeaders([
                'Authorization' => 'Basic '.base64_encode($this->publicKey.':'.$this->apiPassword),
            ])
            ->timeout($this->timeout)
            ->post($this->url('payment-intent/api/v2/direct/session'), $payload);

        if ($response->failed()) {
            throw GatewayException::fromResponse('geidea', 'create session', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('geidea', 'create session');
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
