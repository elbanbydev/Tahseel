<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Viva;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Viva.com's payments APIs: the OAuth2 token endpoint
 * and the Smart Checkout order endpoint.
 *
 * The token is client-credentials: the client id and secret go Basic, the
 * body carries grant_type=client_credentials. It is fetched once per driver
 * instance and reused.
 *
 * Amounts are MINOR units (100 is 1.00 EUR).
 *
 * @see https://developer.viva.com/integration-reference/oauth2-authentication/
 * @see https://developer.viva.com/tutorials/payments/create-a-payment-order/
 */
final readonly class VivaClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $accountsUrl,
        private string $clientId,
        private string $clientSecret,
        private int $timeout = 30,
        private ?string $token = null,
    ) {}

    /**
     * POST /connect/token - the OAuth2 client-credentials token.
     */
    public function token(): string
    {
        if (is_string($this->token) && $this->token !== '') {
            return $this->token;
        }

        $response = $this->transport('viva', 'token', fn (): Response => Http::withBasicAuth($this->clientId, $this->clientSecret)
            ->asForm()
            ->acceptJson()
            ->timeout($this->timeout)
            ->post(rtrim($this->accountsUrl, '/').'/connect/token', ['grant_type' => 'client_credentials']));

        $body = $this->unwrap('token', $response);
        $token = $body['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw GatewayException::invalidResponse('viva', 'token');
        }

        return $token;
    }

    /**
     * POST /checkout/v2/orders - the payment order the customer's checkout
     * page is opened for. Returns a 16-digit order code.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createOrder(array $payload): array
    {
        $response = $this->transport('viva', 'create order', fn (): Response => $this->request()->post($this->url('checkout/v2/orders'), $payload));

        return $this->unwrap('create order', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->token())
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('viva', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('viva', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
