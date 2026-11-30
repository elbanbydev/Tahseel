<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Geidea;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Geidea's create session API.
 */
final readonly class GeideaClient
{
    use HandlesTransportFailures;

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
        return $this->send('payment-intent/api/v2/direct/session', 'create session', $payload);
    }

    /**
     * POST /pgw/api/v2/direct/refund - refund an order, fully or in part.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function refund(array $payload): array
    {
        return $this->send('pgw/api/v2/direct/refund', 'refund', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    private function send(string $path, string $operation, array $payload): array
    {
        $response = $this->transport('geidea', $operation, fn (): Response => Http::acceptJson()
            ->asJson()
            ->withHeaders([
                'Authorization' => 'Basic '.base64_encode($this->publicKey.':'.$this->apiPassword),
            ])
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('geidea', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('geidea', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
