<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Kashier;

use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;

/**
 * Thin HTTP layer over Kashier's payment sessions API.
 */
final readonly class KashierClient
{
    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private string $paymentApiKey,
        private int $timeout = 30,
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
        $response = Http::withHeaders([
            'Authorization' => $this->secretKey,
            'api-key' => $this->paymentApiKey,
        ])
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('v3/payment/sessions'), $payload);

        if ($response->failed()) {
            throw GatewayException::fromResponse('kashier', 'create session', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('kashier', 'create session');
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
