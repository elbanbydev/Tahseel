<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayU;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over PayU's REST API: the OAuth token endpoint, order
 * creation and refunds.
 *
 * The token is client-credentials against /pl/standard/user/oauth/authorize
 * as a form post, and it is fetched once per driver instance.
 *
 * Amounts are the lowest currency unit, sent as strings ("21000").
 *
 * @see https://developers.payu.com/europe/docs/payment-flows/auth-and-order/
 * @see https://developers.payu.com/europe/docs/payment-flows/refunds/
 */
final readonly class PayUClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $clientId,
        private string $clientSecret,
        private int $timeout = 30,
        private ?string $token = null,
    ) {}

    /**
     * POST /pl/standard/user/oauth/authorize - the OAuth2 token. PayU
     * documents the form content type explicitly: without it the call is a
     * 401.
     */
    public function token(): string
    {
        if (is_string($this->token) && $this->token !== '') {
            return $this->token;
        }

        $response = $this->transport('payu', 'token', fn (): Response => Http::asForm()
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($this->url('pl/standard/user/oauth/authorize'), [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ]));

        $body = $this->unwrap('token', $response);
        $token = $body['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw GatewayException::invalidResponse('payu', 'token');
        }

        return $token;
    }

    /**
     * POST /api/v2_1/orders - the order the buyer is sent to pay.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createOrder(array $payload): array
    {
        $response = $this->transport('payu', 'create order', fn (): Response => $this->request()->post($this->url('api/v2_1/orders'), $payload));

        return $this->unwrap('create order', $response);
    }

    /**
     * POST /api/v2_1/orders/{orderId}/refunds - an omitted amount is a full
     * refund, as PayU documents.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $orderId, array $payload): array
    {
        $response = $this->transport('payu', 'refund', fn (): Response => $this->request()->post($this->url('api/v2_1/orders/'.rawurlencode($orderId).'/refunds'), $payload));

        return $this->unwrap('refund', $response);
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
            throw GatewayException::fromResponse('payu', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('payu', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
