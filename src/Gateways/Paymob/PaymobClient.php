<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paymob;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over the Paymob Intention API.
 */
final readonly class PaymobClient
{
    use HandlesTransportFailures;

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
        $response = $this->transport('paymob', 'create intention', fn (): Response => Http::withToken($this->secretKey, 'Token')
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('v1/intention/'), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('paymob', 'create intention', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('paymob', 'create intention');
        }

        return $data;
    }

    /**
     * POST /api/auth/tokens - exchange the API key for a short-lived token.
     *
     * @throws GatewayException
     */
    public function authToken(string $apiKey): string
    {
        $response = $this->transport('paymob', 'authenticate', fn (): Response => Http::acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('api/auth/tokens'), ['api_key' => $apiKey]));

        if ($response->failed()) {
            throw GatewayException::fromResponse('paymob', 'authenticate', $response->status(), $response->json());
        }

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            throw GatewayException::invalidResponse('paymob', 'authenticate');
        }

        return $token;
    }

    /**
     * POST /api/acceptance/void_refund/refund - refund a transaction, fully or in part.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function refund(int $transactionId, ?int $amountCents = null, ?string $authToken = null): array
    {
        $payload = ['transaction_id' => $transactionId];

        if ($amountCents !== null) {
            $payload['amount_cents'] = $amountCents;
        }

        if ($authToken !== null) {
            $payload['auth_token'] = $authToken;
        }

        return $this->operation('api/acceptance/void_refund/refund', 'refund', $payload);
    }

    /**
     * POST /api/acceptance/capture - take the money for an authorized transaction.
     *
     * Only a card authorization can be captured: the integration has to be an
     * Auth integration, the capture has to happen before the authorization
     * expires, and a partial capture cannot exceed the authorized amount.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function capture(int $transactionId, ?int $amountCents = null, ?string $authToken = null): array
    {
        $payload = ['transaction_id' => $transactionId];

        if ($amountCents !== null) {
            $payload['amount_cents'] = $amountCents;
        }

        if ($authToken !== null) {
            $payload['auth_token'] = $authToken;
        }

        return $this->operation('api/acceptance/capture', 'capture', $payload);
    }

    /**
     * POST /api/acceptance/void_refund/void - void a transaction before it settles.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    public function void(int $transactionId, ?string $authToken = null): array
    {
        $payload = ['transaction_id' => $transactionId];

        if ($authToken !== null) {
            $payload['auth_token'] = $authToken;
        }

        return $this->operation('api/acceptance/void_refund/void', 'void', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws GatewayException
     */
    private function operation(string $path, string $name, array $payload): array
    {
        $response = $this->transport('paymob', $name, fn (): Response => Http::withToken($this->secretKey, 'Token')
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('paymob', $name, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('paymob', $name);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
