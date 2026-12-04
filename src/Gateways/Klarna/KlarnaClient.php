<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Klarna;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Klarna's APIs: the Payments API (sessions and
 * order placement), the Hosted Payment Page API, and the Order Management
 * API (captures and refunds). Every call is HTTP Basic with the merchant's
 * API username and password.
 *
 * Two hosts exist: api.klarna.com for live and api.playground.klarna.com
 * for the test environment; the order management API lives on its own
 * host, which is configuration too.
 *
 * Amounts are MINOR units (9500 is 95.00 SEK).
 *
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-hpp/api-documentation/create-session/
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-hpp/api-documentation/status-callbacks/
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-hpp/api-documentation/read-session/
 */
final readonly class KlarnaClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $orderManagementUrl,
        private string $username,
        private string $password,
        private int $timeout = 30,
    ) {}

    /**
     * POST /payments/v1/sessions - the purchase session the hosted page is
     * built from. Returns session_id and a client_token.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPaymentSession(array $payload): array
    {
        $response = $this->transport('klarna', 'create payment session', fn (): Response => $this->request()->post($this->url($this->baseUrl, 'payments/v1/sessions'), $payload));

        return $this->unwrap('create payment session', $response);
    }

    /**
     * POST /hpp/v1/sessions - the hosted page. The documented response
     * carries redirect_url, the public page the customer is sent to.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createHppSession(array $payload): array
    {
        $response = $this->transport('klarna', 'create hosted page', fn (): Response => $this->request()->post($this->url($this->baseUrl, 'hpp/v1/sessions'), $payload));

        return $this->unwrap('create hosted page', $response);
    }

    /**
     * GET /hpp/v1/sessions/{id} - the documented read, and the truth
     * behind every status callback.
     *
     * @return array<string, mixed>
     */
    public function readHppSession(string $sessionId): array
    {
        $response = $this->transport('klarna', 'read hosted page', fn (): Response => $this->request()->get($this->url($this->baseUrl, 'hpp/v1/sessions/'.rawurlencode($sessionId))));

        return $this->unwrap('read hosted page', $response);
    }

    /**
     * POST /payments/v1/authorizations/{token}/order - takes the money on
     * an authorization. Nothing is captured before this call.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function placeOrder(string $authorizationToken, array $payload): array
    {
        $response = $this->transport('klarna', 'place order', fn (): Response => $this->request()->post($this->url($this->baseUrl, 'payments/v1/authorizations/'.rawurlencode($authorizationToken).'/order'), $payload));

        return $this->unwrap('place order', $response);
    }

    /**
     * POST /ordermanagement/v1/orders/{order_id}/refunds - refunds live on
     * the Order Management API, keyed by Klarna's order id.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $orderId, array $payload, string $idempotencyKey): array
    {
        $response = $this->transport('klarna', 'refund', fn (): Response => $this->request()
            ->withHeader('Klarna-Idempotency-Key', $idempotencyKey)
            ->post($this->url($this->orderManagementUrl, 'ordermanagement/v1/orders/'.rawurlencode($orderId).'/refunds'), $payload));

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth($this->username, $this->password)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('klarna', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('klarna', $operation);
        }

        return $body;
    }

    private function url(string $base, string $path): string
    {
        return rtrim($base, '/').'/'.ltrim($path, '/');
    }
}
