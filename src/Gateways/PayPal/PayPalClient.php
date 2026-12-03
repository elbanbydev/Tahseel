<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayPal;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over PayPal's REST API. Every call carries a short-lived
 * OAuth2 access token fetched with the client credentials grant; the token
 * is cached until a minute before its documented expiry.
 *
 * Live: https://api-m.paypal.com. Sandbox: https://api-m.sandbox.paypal.com.
 *
 * @see https://developer.paypal.com/api/rest/authentication/
 * @see https://developer.paypal.com/docs/api/orders/v2/
 * @see https://developer.paypal.com/docs/api/payments/v2/
 * @see https://developer.paypal.com/docs/api/webhooks/v1/
 */
final class PayPalClient
{
    use HandlesTransportFailures;

    private ?string $accessToken = null;

    private int $tokenExpiresAt = 0;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly int $timeout = 30,
    ) {}

    /**
     * POST /v2/checkout/orders - create an order (intent CAPTURE).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createOrder(array $payload): array
    {
        return $this->call('create order', 'v2/checkout/orders', $payload);
    }

    /**
     * POST /v2/checkout/orders/{id}/capture - capture an approved order. The
     * documented body is empty: PayPal captures the full approved amount.
     *
     * @return array<string, mixed>
     */
    public function captureOrder(string $orderId): array
    {
        return $this->call('capture order', 'v2/checkout/orders/'.rawurlencode($orderId).'/capture', []);
    }

    /**
     * POST /v2/payments/captures/{id}/refund - refund a capture. An empty
     * body refunds whatever is left; an amount object is a partial refund.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refundCapture(string $captureId, array $payload): array
    {
        return $this->call('refund', 'v2/payments/captures/'.rawurlencode($captureId).'/refund', $payload);
    }

    /**
     * POST /v1/notifications/verify-webhook-signature - PayPal re-checks the
     * transmission signature for us and answers SUCCESS or FAILURE.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function verifyWebhookSignature(array $payload): array
    {
        return $this->call('verify webhook signature', 'v1/notifications/verify-webhook-signature', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $path, array $payload): array
    {
        $token = $this->token();

        $response = $this->transport('paypal', $operation, fn (): Response => Http::withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        if ($response->failed()) {
            throw GatewayException::fromResponse('paypal', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('paypal', $operation);
        }

        return $data;
    }

    /**
     * POST /v1/oauth2/token with Basic auth, form body
     * grant_type=client_credentials. Cached until a minute before expiry.
     */
    private function token(): string
    {
        if ($this->accessToken !== null && time() < $this->tokenExpiresAt) {
            return $this->accessToken;
        }

        $response = $this->transport('paypal', 'oauth token', fn (): Response => Http::asForm()
            ->withBasicAuth($this->clientId, $this->clientSecret)
            ->acceptJson()
            ->timeout($this->timeout)
            ->post($this->url('v1/oauth2/token'), ['grant_type' => 'client_credentials']));

        if ($response->failed()) {
            throw GatewayException::fromResponse('paypal', 'oauth token', $response->status(), $response->json());
        }

        $data = $response->json();
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            throw GatewayException::invalidResponse('paypal', 'oauth token');
        }

        /** @var array<string, mixed> $data */
        $expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 0;

        $this->accessToken = $token;
        $this->tokenExpiresAt = time() + max(0, $expiresIn - 60);

        return $token;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
